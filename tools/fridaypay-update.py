#!/usr/bin/env python3
"""Install stable GitHub Releases as the WHMCS file owner, without payment credentials."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import urllib.request
from urllib.parse import urlsplit
from zipfile import ZipFile

RELEASES = "https://github.com/fridaydizital/whmcs-fridaypay-gateway/releases"
FILES = ("fpmerchant/Account.php", "fpmerchant/api.php", "callback/fpmerchant.php",
         "callback/fridaypay-merchant.php", "callback/fridaypay.php", "fridaypay/start.php",
         "fridaypay.php", "fridaypay/VERSION")
PREFIX = "modules/gateways/"
LIMIT = 4_000_000


class GitHubRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        dest = urlsplit(newurl)
        if dest.scheme != "https" or dest.netloc not in ("github.com", "release-assets.githubusercontent.com"):
            raise ValueError("Unexpected release host")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def get(path, limit):
    opener = urllib.request.build_opener(GitHubRedirect())
    opener.addheaders = [("User-Agent", "FridayPay-WHMCS-Updater")]
    with opener.open(RELEASES + path, timeout=30) as response:
        data = response.read(limit + 1)
        if response.status != 200 or not data or len(data) > limit:
            raise ValueError("Unexpected release response")
        return data


def version(value):
    if not isinstance(value, str) or not re.fullmatch(r"[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}", value):
        raise ValueError("Invalid release version")
    return tuple(map(int, value.split(".")))


def replace(source, target):
    with tempfile.NamedTemporaryFile(dir=target.parent, delete=False) as tmp:
        staged = Path(tmp.name)
    try:
        shutil.copyfile(source, staged)
        os.chmod(staged, target.stat().st_mode & 0o777)
        os.replace(staged, target)
    finally:
        if staged.exists():
            staged.unlink()


def paths(root):
    for f in FILES:
        path = root / PREFIX / f
        if path.resolve() != path or not path.is_file():
            raise ValueError("Missing or unsafe module file: " + f)
        yield f, path


def snapshot(root):
    return {f: hashlib.sha256(p.read_bytes()).hexdigest() for f, p in paths(root)}


def install(archive, digest, release, root, work, php, check=False):
    if hashlib.sha256(archive.read_bytes()).hexdigest() != digest:
        raise ValueError("Release checksum mismatch")
    before = snapshot(root)
    changed = []
    with ZipFile(archive) as package:
        names = package.namelist()
        allowed = {PREFIX + f for f in FILES} | {"tools/fridaypay-update.py"}
        if len(names) != len(allowed) or set(names) != allowed:
            raise ValueError("Unexpected package contents")
        if sum(entry.file_size for entry in package.infolist()) > LIMIT:
            raise ValueError("Unexpected extracted size")
        for f, target in paths(root):
            name = PREFIX + f
            path = work / "next" / name
            path.parent.mkdir(parents=True, exist_ok=True)
            content = package.read(name)
            path.write_bytes(content)
            if f.endswith(".php"):
                subprocess.run([php, "-n", "-l", str(path)], check=True, timeout=20, stdout=subprocess.DEVNULL)
                if f == "fridaypay.php" and not re.search(
                        r"(?m)^\s*\*\s*@version\s+" + re.escape(release) + r"\s*$", content.decode()):
                    raise ValueError("Module version mismatch")
            elif content.decode().strip() != release:
                raise ValueError("Version mismatch")
            if before[f] != hashlib.sha256(content).hexdigest():
                changed.append(f)
    if check:
        return changed
    if snapshot(root) != before:
        raise ValueError("Module changed during validation")
    previous = Path(tempfile.mkdtemp(prefix="backup-", dir=work.parent))
    for f, target in paths(root):
        backup = previous / PREFIX / f
        backup.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(target, backup)
    if snapshot(previous) != before:
        raise ValueError("Backup verification failed")
    print("Backup:", previous)
    applied = []
    try:
        for f in changed:  # VERSION is always last.
            replace(work / "next" / PREFIX / f, root / PREFIX / f)
            applied.append(f)
        if snapshot(root) != snapshot(work / "next"):
            raise ValueError("Installed file mismatch")
    except BaseException:
        for f in reversed(applied):
            replace(previous / PREFIX / f, root / PREFIX / f)
        raise
    return changed


def update(root, state, php, check=False):
    current = (root / PREFIX / "fridaypay/VERSION").read_text().strip()
    metadata = json.loads(get("/latest/download/update.json", 8192))
    tag = metadata["version"]
    digest = metadata["sha256"]
    if not isinstance(digest, str) or not re.fullmatch("[a-f0-9]{64}", digest):
        raise ValueError("Invalid release digest")
    if version(tag) <= version(current):
        print("No upgrade needed. Installed:", current, "GitHub:", tag)
        return
    with tempfile.TemporaryDirectory(dir=state) as tmp:
        work = Path(tmp)
        archive = work / "release.zip"
        archive.write_bytes(get("/download/v" + tag + "/FridayPay-WHMCS.zip", LIMIT))
        changed = install(archive, digest, tag, root, work, php, check)
        print("Verified" if check else "Installed", tag, "changed:", ", ".join(changed))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--root", type=Path, required=True)
    parser.add_argument("--php", default="php")
    parser.add_argument("--check", action="store_true", help="Validate any newer package without installing")
    args = parser.parse_args()
    os.umask(0o077)
    root = args.root.resolve(strict=True)
    private = Path(__file__).resolve().parent
    if root == private or root in private.parents or not (root / "init.php").is_file():
        parser.error("Use a WHMCS root and put the updater outside the web root")
    if os.geteuid() == 0 or any(path.stat().st_uid != os.geteuid() for _, path in paths(root)):
        parser.error("Run as the non-root gateway file owner")
    state = private / ("state-" + hashlib.sha256(str(root).encode()).hexdigest()[:20])
    state.mkdir(mode=0o700, exist_ok=True)
    if state.resolve() != state or state.stat().st_uid != os.geteuid() or state.stat().st_mode & 0o077:
        parser.error("Unsafe updater state directory")
    with (state / "update.lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        update(root, state, args.php, args.check)


if __name__ == "__main__":
    main()

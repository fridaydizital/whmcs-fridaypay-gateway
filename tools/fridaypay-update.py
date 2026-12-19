#!/usr/bin/env python3
"""Run from CLI or cron under the WHMCS file owner, with an external API-key file."""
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
from zipfile import ZipFile

API = "https://fridaydizital.com/api/fridaypay/v1/releases/whmcs"
FILES = ["fpmerchant/Account.php", "fpmerchant/api.php", "callback/fpmerchant.php",
         "callback/fridaypay-merchant.php", "callback/fridaypay.php", "fridaypay/start.php",
         "fridaypay.php", "fridaypay/VERSION"]
PREFIX = "modules/gateways/"

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None

def version(value):
    if not re.fullmatch(r"\d+\.\d+\.\d+", value):
        raise ValueError("Invalid release version")
    return tuple(map(int, value.split(".")))

def replace(source, target):
    with tempfile.NamedTemporaryFile(dir=target.parent, delete=False) as tmp:
        staged = Path(tmp.name)
    try:
        shutil.copy2(source, staged)
        if target.exists():
            info = target.stat()
            if os.geteuid() == 0:
                os.chown(staged, info.st_uid, info.st_gid)
            os.chmod(staged, info.st_mode & 0o777)
        else:
            info = target.parent.stat()
            if os.geteuid() == 0:
                os.chown(staged, info.st_uid, info.st_gid)
            os.chmod(staged, 0o644)
        os.replace(staged, target)
    finally:
        if staged.exists():
            staged.unlink()

def install(archive, digest, release, root, work, php):
    if hashlib.sha256(archive.read_bytes()).hexdigest() != digest:
        raise ValueError("Release checksum mismatch")
    before = {}
    with ZipFile(archive) as package:
        names = package.namelist()
        allowed = {PREFIX + f for f in FILES} | {"tools/fridaypay-update.py"}
        if len(names) != len(allowed) or set(names) != allowed:
            raise ValueError("Unexpected package contents")
        for f in FILES:
            name = PREFIX + f
            target = root / name
            if target.resolve() != target or (target.exists() and not target.is_file()):
                raise ValueError("Invalid installation path")
            if package.getinfo(name).file_size > 2_000_000:
                raise ValueError("Unexpected file size")
            path = work / "next" / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(package.read(name))
            if f.endswith(".php"):
                subprocess.run([php, "-n", "-l", str(path)], check=True, stdout=subprocess.DEVNULL)
            elif path.read_text().strip() != release:
                raise ValueError("Version mismatch")
            before[target] = None
            if target.exists():
                backup = work / "previous" / name
                backup.parent.mkdir(parents=True, exist_ok=True)
                shutil.copy2(target, backup)
                before[target] = backup
    applied = []
    try:
        for f in FILES:
            target = root / PREFIX / f
            target.parent.mkdir(parents=True, exist_ok=True)
            replace(work / "next" / PREFIX / f, target)
            applied.append(target)
    except Exception:
        for target in reversed(applied):
            if before[target] is None:
                target.unlink()
            else:
                replace(before[target], target)
        raise

def main():
    parser = argparse.ArgumentParser()
    for name in ["root", "key-file"]:
        parser.add_argument("--" + name, type=Path, required=True)
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    root = args.root.resolve(strict=True)
    key = args.key_file.resolve(strict=True)
    if root in key.parents or key.stat().st_mode & 0o077 or not (root / "init.php").is_file():
        raise ValueError("Check WHMCS root and private key-file permissions")
    opener = urllib.request.build_opener(NoRedirect())
    opener.addheaders = [("User-Agent", "FridayPay-Updater/2.0")]
    with (key.parent / (".fridaypay-" + hashlib.sha256(str(root).encode()).hexdigest() + ".lock")).open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        request = urllib.request.Request(API, data=b"", headers={"Accept":"application/json",
                                         "X-FRIDAYPAY-API-KEY":key.read_text().strip()})
        with opener.open(request, timeout=20) as response:
            release = json.load(response)
        tag = release["version"]
        current = root / PREFIX / "fridaypay/VERSION"
        if version(tag) <= version(current.read_text().strip() if current.exists() else "0.0.0"):
            return
        digest = release["sha256"]
        url = release["package"]
        if not re.fullmatch("[a-f0-9]{64}", digest) or not url.startswith(API + "/" + digest + "?"):
            raise ValueError("Invalid package location")
        with tempfile.TemporaryDirectory(dir=key.parent) as tmp:
            work = Path(tmp)
            archive = work / "release.zip"
            with opener.open(url, timeout=30) as response:
                data = response.read(4_000_001)
                if len(data) > 4_000_000:
                    raise ValueError("Unexpected archive size")
                archive.write_bytes(data)
            install(archive, digest, tag, root, work, args.php)
            print("Installed FridayPay", tag)

if __name__ == "__main__":
    main()

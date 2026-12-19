import hashlib
import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
from unittest import mock
from zipfile import ZipFile

BASE = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("updater", BASE / "tools/fridaypay-update.py")
up = importlib.util.module_from_spec(spec)
spec.loader.exec_module(up)


class TestUpdater(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.state = Path(temp.name)
        self.root = self.state / "site"
        shutil.copytree(BASE / "modules", self.root / "modules")
        self.gateway = self.root / up.PREFIX
        self.tag = (self.gateway / "fridaypay/VERSION").read_text().strip()
        (self.gateway / "fridaypay/VERSION").write_text("0.0.1\n")
        (self.gateway / "fridaypay.php").write_text("<?php // old module\n")
        self.custom = self.gateway / "fridaypay/order-confirmation.tpl"
        self.custom.write_text("custom")
        self.original = up.snapshot(self.root)
        self.zip = self.state / "release.zip"
        self.build()

    def build(self, extra=None, invalid=False):
        with ZipFile(self.zip, "w") as z:
            for f in up.FILES:
                name = up.PREFIX + f
                if invalid and f == "fridaypay.php":
                    z.writestr(name, "<?php {")
                else:
                    z.write(BASE / name, name)
            z.write(BASE / "tools/fridaypay-update.py", "tools/fridaypay-update.py")
            if extra:
                z.writestr(extra, "not allowed")
        self.digest = hashlib.sha256(self.zip.read_bytes()).hexdigest()

    def apply(self, check=False, tag=None):
        with tempfile.TemporaryDirectory(dir=self.state) as tmp:
            return up.install(self.zip, self.digest, tag or self.tag, self.root, Path(tmp), "php", check)

    def test_upgrade_and_backup(self):
        self.assertEqual(self.apply(True), ["fridaypay.php", "fridaypay/VERSION"])
        self.assertEqual(up.snapshot(self.root), self.original)
        self.assertFalse(list(self.state.glob("backup-*")))
        self.apply()
        self.assertEqual(up.snapshot(self.root), up.snapshot(BASE))
        self.assertEqual(up.snapshot(next(self.state.glob("backup-*"))), self.original)
        self.assertEqual(self.custom.read_text(), "custom")

    def test_rollback(self):
        original = up.replace
        def fail(source, target):
            if target.name == "VERSION":
                raise OSError("simulated write error")
            return original(source, target)
        with mock.patch.object(up, "replace", fail), self.assertRaises(OSError):
            self.apply()
        self.assertEqual(up.snapshot(self.root), self.original)

    def test_reject_bad_release(self):
        with self.assertRaises(ValueError):
            self.apply(tag="9.8.7")
        self.digest = "0" * 64
        with self.assertRaises(ValueError):
            self.apply()
        self.build(extra="../configuration.php")
        with self.assertRaises(ValueError):
            self.apply()
        self.build(invalid=True)
        with self.assertRaises(subprocess.CalledProcessError):
            self.apply()
        self.assertEqual(up.snapshot(self.root), self.original)

    def test_redirect(self):
        with self.assertRaises(ValueError):
            up.GitHubRedirect().redirect_request(None, None, 302, "", {}, "https://example.org/archive")

    def test_no_downgrade_or_reinstall(self):
        for tag in ["0.0.0", "0.0.1"]:
            with mock.patch.object(up, "get", return_value=json.dumps({"version":tag, "sha256":self.digest})) as fetch:
                up.update(self.root, self.state, "php")
                fetch.assert_called_once_with("/latest/download/update.json", 8192)
        self.assertEqual(up.snapshot(self.root), self.original)

    def test_symlink(self):
        target = self.gateway / "fridaypay/start.php"
        target.unlink()
        target.symlink_to(self.custom)
        with self.assertRaises(ValueError):
            self.apply()
        self.assertEqual(self.custom.read_text(), "custom")


if __name__ == "__main__":
    unittest.main()

# FridayPay gateway for WHMCS

FridayPay hosted checkout for company and merchant accounts.

## Installation

Back up WHMCS. Download **FridayPay-WHMCS.zip** from [Releases](https://github.com/fridaydizital/whmcs-fridaypay-gateway/releases/latest). Copy the contents of modules/gateways into the matching directory in your WHMCS installation, preserving its subfolders and other modules. Do not place tools in the web root.

Configure Friday Pay in WHMCS payment gateways. Use https://fridaydizital.com as the base URL. Enter the payment key only in WHMCS. Check checkout and callbacks on a test invoice.

## Direct GitHub auto-updates

For existing v2.0.4 installations, only the external updater needs to be installed to start. Replace any previous updater cron job. Run as the non-root file owner on Linux with Python 3.9+ and the same PHP CLI version used by WHMCS. Save tools/fridaypay-update.py in a private directory outside all web roots. Use absolute paths throughout.

```sh
chmod 700 "$HOME/.fridaypay"
python3 "$HOME/.fridaypay/fridaypay-update.py" --root "$HOME/whmcs" --php /usr/bin/php --check
```

Remove --check to install. Schedule a separate job per WHMCS installation in the file owner's crontab, for example:

```cron
17 3,15 * * * /usr/bin/python3 /home/shop/.fridaypay/fridaypay-update.py --root /home/shop/whmcs --php /usr/bin/php
```

The updater fetches update.json and the versioned ZIP directly from public GitHub Releases. It never reads WHMCS credentials or needs an API key. It only writes the eight listed gateway files. Keep local customizations outside those paths. The updater itself is maintained separately and is never installed into the WHMCS directory.

Only newer stable releases are installed. Checks include HTTPS, allowed redirect hosts, SHA-256, exact archive contents, version and PHP syntax. Backups are kept under state-*/backup-* beside the script. Review and prune old backups periodically. Failed writes trigger rollback. To disable updates, remove the cron entry. For manual rollback, stop the cron job first and copy the corresponding backup's modules directory back into the WHMCS root as the site owner.

## Publishing

Change both modules/gateways/fridaypay/VERSION and the @version header in modules/gateways/fridaypay.php. Run python3 tests/test_updater.py on Linux, push main, then push the matching stable vX.Y.Z tag separately. GitHub Actions runs the tests, packages the allowlisted files and publishes the release. Only trusted maintainers should be able to publish tags and releases.

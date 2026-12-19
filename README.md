# FridayPay gateway for WHMCS

FridayPay hosted checkout for company and merchant accounts.

Download **FridayPay-WHMCS.zip** from [Releases](https://github.com/fridaydizital/whmcs-fridaypay-gateway/releases). Back up your installation. Copy the contents of modules/gateways into the corresponding directory under your WHMCS root, preserving the subfolders and other modules. Keep tools outside the web root.

Configure Friday Pay in the WHMCS payment gateway settings. Use https://fridaydizital.com as the base URL. Configure your key in WHMCS only. Verify checkout and callback delivery on a test invoice before accepting payments.

This repository tracks the distributed WHMCS module. The bundled optional CLI updater uses the existing FridayPay WHMCS release service. Publishing to GitHub does not update installed WHMCS sites. No WHMCS core, templates, store configuration or API credentials are included.

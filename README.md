# WhiteLabelServices · WISECP 1.0.1

Sell WLS products through WISECP, track provisioning and give your customers server management under your own brand.

[Download the latest stable release](https://github.com/whitelabelservices/wisecp-reseller/releases/latest) · [All releases](https://github.com/whitelabelservices/wisecp-reseller/releases)

The heading shows the version in the source code. Check the Releases page for the published version. The signed files of the 1.0.0 package are also kept in the releases/v1.0.0 folder.

## Before you install

- WISECP 5.1 and PHP 8.2 with cURL, mbstring, BCMath, PDO MySQL, OpenSSL, ZipArchive and tokenizer are required. Enable the same PHP extensions for both the web server and cron.
- Back up the module files and the database. Run the first installation on a test store.
- From the Assets list of the release, download the installation ZIP, .zip.sig, .zip.sha256 and WLS-WISECP-public.pem into the same folder. The updater uses manifest.json and manifest.json.sig automatically. The signature belongs to the installation ZIP. The source code archive that GitHub generates automatically has different contents.

## Verify the signature

The SHA-256 fingerprint of the public key in DER format is shown below. On first installation, also confirm this value through a distribution channel you trust.

~~~text
73366d95376feb80914beb625d056224906a56223a4b59b6ea06071d4fffb37b
~~~

Use the file name of the release you downloaded in the commands below.

~~~sh
openssl pkey -pubin -in WLS-WISECP-public.pem -outform DER | sha256sum
zip=WhiteLabelServices-WISECP-1.0.1.zip
sha256sum -c "$zip.sha256"
openssl dgst -sha256 -verify WLS-WISECP-public.pem -signature "$zip.sig" "$zip"
~~~

Stop the installation if the fingerprint or the checksum does not match, or if the signature check does not print **Verified OK**.

## First installation

1. Extract the ZIP to a temporary folder. Copy the **coremio/modules/Servers/WhiteLabelServices/** directory to the same location in your WISECP installation. The files must be owned by the site account. Permissions of 0755 for directories and 0644 for files are sufficient.
2. Add a WhiteLabelServices server under **Products → Hosting & Servers → Server Settings**. Enter the UserAPI hostname of your WLS account without a protocol or path. Save the username and password in the WISECP server fields. Run the connection test.
3. On the **WhiteLabelServices → System** page, check the account and the time of the last task run. The module runs on WISECP's per-minute system task. No extra cron entry is needed.
4. On the **Products & pricing** screen, select a category and location. Import a product as a draft. Check the billing cycles, prices and setup options, and click **Publish** when you are ready. The setup fee is shown only for paid billing cycles.
5. Review the automatic provisioning and renewal settings. Validate the first order with a limited test account.

## Credit usage and limits

**WLS may use your credit balance at the time of an order.** Even if you turn off the module's automatic credit payments, WLS may deduct the available balance when an order is placed.

- **Initial order quote limit** checks the tax-inclusive amount in the account currency. Zero turns this check off. With a positive limit, an order is held for review if the amount cannot be verified or exceeds the limit. If you change the limit while a quote is being taken, a new quote is required.
- **Credit limit per invoice** caps the credit payments the module makes later. Zero turns off automatic credit payments. Set the initial order quote limit separately.

## Daily operations

- Under **Services**, you can preview an existing service and link it to a WISECP client. Importing does not create a new supplier order.
- **Cloud Flex** is a resource pool. Customers create their own virtual machines from the portal within their pool quota.
- When automatic forwarding is enabled under **Support**, the subject of an eligible ticket, the WLS service number and the customer's first public message are sent to the selected WLS department. Attachments and private notes are not forwarded. Provider replies are saved as staff notes. The filter detects some passwords and keys. It cannot catch every piece of personal or sensitive information. Forward only content you are authorized to share. Keep automatic forwarding off if every ticket needs your review.
- Track billing periods awaiting review on the **Renewals & cancellations** page. Before repeating an operation whose result is unconfirmed, check the service and the supplier invoice.
- **Brand studio** controls the visibility of client tools. The availability of console, backup and network tools depends on product, account and provider permissions.

## Updates and rollback

For **1.0.0 and earlier**, perform the first upgrade with a local package. Place the ZIP, .zip.sig and .zip.sha256 files in the **.wisecp-releases/** folder one level above the web root. The folder must belong to the site account with 0700 permissions, and the files must use 0600. Verify and install the package on the Updates screen.

For **1.0.1 and later**, save **Updates → Update source → GitHub**. Existing local preferences are kept. New installations default to GitHub with notify-only updates. Use the local source on servers that cannot reach GitHub.

Use **Check for updates** to look for the latest stable release. The new release's signed manifest, checksum and ZIP signature are verified. After taking a backup, click **Install verified update**. Automatic checks run every 12 hours. Automatic installation of patch or minor releases is optional. Major version upgrades are always installed manually.

After installation, check the version, tasks and review queue again on the **System** page. If needed, choose a verified restore point. Rolling back files does not undo operations already sent to the supplier or records in the database.

When disk space runs low, make sure no download or installation is in progress. You can review and remove the **damaged-** folders that hold corrupted downloads in the private package directory, as well as old **github-** release folders that are no longer used. Keep the installed release, any release waiting to be installed, manually added packages and **backup-** restore points.

When reporting an issue, do not share keys, passwords, session data, customer data or raw server responses.

# FOSSBilling SSL · 0.1.0

A DNS-01 certificate product for the **FOSSBilling 0.8.9 release** and **Namingo FOSSBilling-DNS 1.2.8**. Use a staging installation first. The ZIP contains source, installation instructions and offline checks. Composer installs the private dependencies.

## What the customer does

1. Sign in, order the SSL product and select an active DNS Hosting zone. Tick the wildcard box to include both `example.org` and `*.example.org`. The basic option covers just `example.org`. A separately hosted subdomain can be selected as its own zone.
2. After activation, open **Services → Manage** for this SSL order. Choose **Generate in this browser** or **Upload my CSR**. This step happens after checkout to keep CSRs out of order data and invoices.
3. For generation, save the unencrypted RSA-3072 private key securely and confirm you saved it. The optional CSR download can be reused if the request fails. The key exists in the browser until the page closes or reloads. The server cannot recover it.
4. For upload, supply a signed PKCS#10 PEM file with standard CERTIFICATE REQUEST markers, up to 16 KiB. Use RSA 2048/3072/4096 or EC P-256/P-384. The DNS SANs must match the order exactly, in ASCII/Punycode. If a common name is present it must match an ordered name. Never upload a key.
5. Click **Request certificate**. The page refreshes while waiting. Download the full chain, or the leaf certificate and CA chain separately. Install the certificate with the matching private key on your own server.

The customer must request replacements before expiry and install them. Renewing a billing period does not issue, install or revoke a certificate. A successful replacement updates the downloads. Previously issued certificates remain valid until expiration or revocation. Keep backups. This release offers no automatic renewal or revocation UI.

## 1. Prerequisites

- Use the published [FOSSBilling 0.8.9 release](https://github.com/FOSSBilling/FOSSBilling/releases/tag/0.8.9). Untagged build placeholders such as 0.0.1 will fail the explicit version check.
- Install and activate [FOSSBilling-DNS](https://github.com/getnamingo/fossbilling-dns) first. Use 1.2.8 with its dependencies and run its documented migration if upgrading. Confirm the customer can already add and delete a TXT record. The original service needs a private provisioned snapshot, correct provider credentials, an active unexpired DNS order, and public authoritative delegation. Verify your DNS provisioning process assigns zones only to eligible customers.
- Use HTTPS, the standard FOSSBilling 0.8.9 frontend assets, CSRF protection, file uploads, MySQL/MariaDB with InnoDB and JSON functions, and PHP 8.3+ with OpenSSL. Turn debugging, request-body logging and database query logging off on production systems. Keep third-party scripts off pages where keys are generated.
- The private worker requires Composer 2, PHP CLI, OpenSSL, cURL, PDO MySQL, PDO SQLite, current system CA certificates and a working `dig` command (Debian/Ubuntu package `dnsutils`). Allow outbound DNS and HTTPS, plus the existing DNS provider endpoints. The worker uses the standard FOSSBilling database configuration. Deploy on the same host with a local database or an appropriately protected connection. Custom database bootstraps and remote TLS options need adaptation.
- Use one worker host per installation. The examples below use Linux, /var/www/fossbilling for FOSSBilling, and a dedicated system user named fbssl. Adjust paths and permissions to your installation.

## 2. Split the deployment

Extract the ZIP **outside the web root**. Never upload the entire archive to the public modules directory. Only the Servicessl folder belongs there. Back up the database before installing.

From the extracted directory, as administrator, with an existing PHP/FOSSBilling installation:

```sh
FB=/var/www/fossbilling
cp -R Servicessl "$FB/modules/"
# Create once if the service user does not already exist.
useradd --system --create-home --home-dir /var/lib/fossbilling-ssl --shell /usr/sbin/nologin fbssl
install -d -o fbssl -g fbssl -m 0700 /var/lib/fossbilling-ssl
install -d -o root -g fbssl -m 0750 /opt/fossbilling-ssl
```

As your normal deployment user in the extracted ZIP, build dependencies. Keep the resulting composer.lock for subsequent deployments. The manifest pins the inspected Cardo and CoyoteCert revisions. Review Composer output and audit results before deployment.

```sh
cd private
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-plugins --no-scripts
composer check-platform-reqs --no-dev
composer audit
cd ..
```

As administrator, copy the built private directory:

```sh
cp -R private/. /opt/fossbilling-ssl/
cd /opt/fossbilling-ssl
cp config.example.php config.php
chown -R root:fbssl /opt/fossbilling-ssl
chmod -R u=rwX,g=rX,o= /opt/fossbilling-ssl
```

Keep /opt/fossbilling-ssl and /var/lib/fossbilling-ssl outside **all** web roots, aliases and symlinks. The HTTP account does not need access to either directory. The worker user must be able to traverse the FOSSBilling path and read its config.php and library/FOSSBilling/Version.php. Grant only the required read/traverse access, for example with local ACLs. The worker executes those two trusted PHP files. Keep them protected from writes by the web and worker users. If config.php reads environment variables, give cron the same database environment through your service manager. Avoid credentials on command lines.

Edit **/opt/fossbilling-ssl/config.php**. Set the actual FOSSBilling path and a monitored operator email. Review the [Let’s Encrypt subscriber agreement](https://letsencrypt.org/repository/) and set `accept_terms` to true only if authorized. Leave `staging` true initially. The private state path must be writable only by fbssl (0700). It holds ACME account keys and DNS cleanup journals. Back it up securely.

**No DNS .env or extra API credentials are required.** The worker loads the included private/cardo-acme.php as a PHP DNS handler in the same process. It passes the selected service snapshot in memory. Do not copy the earlier standalone CLI over this file. No public webhook or separate Cardo HTTP service is required. Composer installs CoyoteCert, Cardo DNS (package namingo/plexdns) and phpseclib into the private vendor directory.

## 3. Enable and run

1. In FOSSBilling, go to **Extensions → Overview** and activate **SSL Certificates**. Activation checks the release, active DNS module and DNS manifest version. It creates service_ssl. Clear the FOSSBilling template cache if necessary.
2. Under **Products → Products & Services → New product**, choose **Ssl**, name it “SSL Certificate” and select the desired pricing. For a simple included service use free pricing, automatic activation and quantity one. Keep it restricted to staging testers initially. No hosting plan or provider configuration is needed.
3. Run this non-issuing configuration check as the worker user:

```sh
sudo -u fbssl /usr/bin/php /opt/fossbilling-ssl/worker.php --check
```

4. Add the following entry to **fbssl’s own crontab** using `sudo crontab -u fbssl -e`. Monitor output and non-zero exits. An exclusive file lock prevents concurrent runs. Each run processes at most five requests.

```cron
* * * * * /usr/bin/timeout 45m /usr/bin/php /opt/fossbilling-ssl/worker.php
```

For manual staging runs, omit the --check flag. A request can take several minutes. Server execution waits for DNS without holding open the customer's HTTP request. The five-minute submission cooldown is per DNS service. Provider and CA limits also apply.

## 4. Staging acceptance checklist

- Confirm signed-out visitors are prompted to sign in and a customer without DNS sees the DNS Hosting order prompt. A second account must not see the first account's zones or downloads.
- Use an expendable delegated test zone. Confirm the original DNS service is active, has the correct private snapshot, and that CAA permits Let's Encrypt. Use an ordinary TXT owner without CNAME or NS delegation at _acme-challenge.
- Issue using browser generation. Check the TEST label and expiry, download the full chain and compare the public keys below. Test the CSR upload path independently.
- For a wildcard test, create an unrelated TXT value at _acme-challenge on the test zone first. Check that the temporary values coexist and that only the original remains after cleanup. Repeat on each provider you intend to offer. Avoid simultaneous DNS edits during a challenge, especially with providers that replace RRsets.
- Submit a mismatching CSR. The job should fail before contacting the CA or DNS. Suspend the test DNS order and confirm issuance is rejected. Test worker interruption and check for leftover challenges.
- When satisfied, drain the staging queue, stop cron, switch `staging` to false, run --check again and restart cron. Request a fresh production certificate. Staging certificates stay labelled and do not become trusted automatically. Keep staging and production services separate wherever possible.

Example upload and verification on the customer's machine, using OpenSSL 3:

```sh
umask 077
openssl req -new -newkey rsa:3072 -noenc -keyout example.org.key -out example.org.csr \
  -subj '/CN=example.org' -addext 'subjectAltName=DNS:example.org'
# For wildcard coverage, use 'subjectAltName=DNS:example.org,DNS:*.example.org'.
openssl req -in example.org.csr -noout -verify
openssl pkey -in example.org.key -pubout | openssl sha256
openssl x509 -in example.org-fullchain.pem -pubkey -noout | openssl sha256
```

The two hashes must match.

## Operations and boundaries

- The order is bound to the customer's exact DNS service ID. A new service for the same name does not silently take over an SSL order. The worker rechecks order and customer state before issuance, before submission and before publishing the result. Certificates already issued by the CA cannot be recalled by canceling an order.
- The CSR is submitted as a multipart upload, removed from PHP temporary storage and held in the service queue until the worker claims it. The worker clears the database field on claim. Interrupted jobs fail on the next run. Queued requests older than 24 hours are cleared by the running worker. If cron is stopped or dependencies are disabled, queued data can remain until processing resumes. Backups and database logs may retain historical copies. Customer private keys never need to be sent to this module.
- Each DNS service/customer pair has a private ACME account directory. Temporary challenge values go directly to the configured Cardo provider. They may not appear in the FOSSBilling DNS record cache. The handler also verifies a fresh TXT value when the CA reuses an authorization. For cached responses, slow providers or long TTLs, allow existing records to expire before retrying.
- The hook attempts cleanup in a finally block. After an interrupted operation it retries journaled cleanup on the next issuance for that DNS service. A crash between a provider change and the local journal write, a lost API response, a changed provider account or a failed cleanup can require manual reconciliation. Inspect the provider and private dns-* directory, remove only the matching stale challenge, then archive the corresponding journal file outside that directory. Never delete an entire TXT set or the accounts directory as a troubleshooting shortcut.
- The worker prints the service ID, processing stage, exception class and numeric code. Check delegation, provider access, DNS propagation, CA limits and worker permissions. Do not expose debug output to customers. The worker uses the existing DNS snapshot, so credential rotations must update the DNS service itself.
- To disable, stop the worker and disable the SSL product before disabling DNS Hosting. Uninstall preserves service rows and issued certificates for existing orders. Remove the table and private state only after resolving existing orders, retention and revocation obligations.
- This is a source release for staging evaluation. It has not been tested end to end on a deployed FOSSBilling/MySQL server, a live DNS provider or a real CA. No live credentials or prebuilt vendor directory are included.

## Optional offline checks

Run from the extracted directory after Composer installation. Node 22+, OpenSSL 3, PHP CLI and SQLite are required for these checks. Use disposable fixtures only.

```sh
set -eu
fixtures=$(mktemp -d)
trap 'rm -rf "$fixtures"' EXIT
TEST_OUTPUT="$fixtures" node tests/browser.mjs
openssl req -new -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -noenc \
  -keyout "$fixtures/ec.key" -out "$fixtures/ec.csr" -subj '/CN=example.org' -addext 'subjectAltName=DNS:example.org'
openssl x509 -req -in "$fixtures/single.csr" -signkey "$fixtures/single.key" -days 1 \
  -copy_extensions copy -out "$fixtures/single.pem"
php tests/csr.php "$fixtures"
php tests/access.php "$fixtures/single.csr"
php tests/dns.php
```

The access checks use an isolated SQLite schema with test doubles for FOSSBilling. The DNS checks use mock providers. These tests do not issue a public certificate.

## Integration references

- [FOSSBilling 0.8.9](https://github.com/FOSSBilling/FOSSBilling/tree/0.8.9/src/modules/Order)
- [Namingo DNS Hosting](https://github.com/getnamingo/fossbilling-dns/tree/d7859f34279f53a389141eb9a12e021a2bb0e953/Servicedns)
- [Cardo DNS](https://github.com/getnamingo/cardo-dns/tree/1d488910721fb87353082f5533713e8651868b6d)
- [CoyoteCert](https://github.com/blendbyte/coyotecert/tree/04e96b35bb81d5029f189833c3be129d6aa27d5e)
- [Let's Encrypt integration guide](https://letsencrypt.org/docs/integration-guide/)

Module license: Apache-2.0. Dependencies retain their own licenses.

# PWG Customer Portal

Customer sign-in: `https://pwgquantum.com/portal/`

Staff sign-in: `https://pwgquantum.com/portal/?page=admin`

Staff use the existing Cable Admin password or existing authenticated admin
session. No new staff password or account is created during deployment.

## Customer workflow

1. A customer selects **Request access**, supplies their name, institution,
   email, and password, then signs in to an approval notice.
2. Staff verify the customer and approve them in **Customers**.
3. Staff add the customer's order in **Orders**, assign existing serial numbers
   in **Cable assignments**, and upload PDFs in **Documents**.
4. The customer signs in to view their orders, assigned cable records, available
   reports and measurement data, documents, and support conversations.
   Assigned cables are visible immediately on **Overview** and **Cables &
   measurements**, even if they are not linked to an order.
   In **Cables & measurements → Register a Cable**, customers may submit the serial
   printed on their cable. The request does not expose cable data. Staff can
   verify the serial and the requester's access in **Cable assignments → Cable
   requests to review**, then **Approve and assign** or **Decline**. No email
   is sent. Creating a catalog record in **Cable Admin** does not grant access;
   use its **Assign to customer** shortcut to share it with an approved account.
5. Staff review and reply to requests in **Support**. Customer replies reopen
   resolved requests. Account suspension immediately revokes active access.

Records are assigned to individual customer accounts. Colleagues at the same
institution must each register and be approved; they do not automatically share
orders or documents. Cable assignments may be explicitly shared with more than
one approved account. Order and PDF ownership are fixed per account.

## Deployment

Deploy the repository through its existing Hostinger Git connection. The new
application uses the existing `pwg-db-config.php` one directory above the public
document root, with its existing `host`, `database`, `username`, `password`, and
`admin_password_hash` entries. Do not move that file into the repository or
public website.

PHP 8.1+ with PDO MySQL and PHP sessions is required. The first portal request
creates the additive `pwg_portal_*` tables and indexes using the configured
database account. It does not alter or overwrite `pwg_cables`, `pwg_batches`,
existing report files, or measurement records. Subsequent requests check the
schema version rather than rebuilding indexes. The v2 upgrade adds only the cable-request table. The account needs CREATE and
INDEX privileges on its own database for initialization.

Customer PDFs are stored in `pwg-portal-storage` next to `pwg-db-config.php`,
outside `public_html`, with randomized filenames and restrictive permissions.
The PHP process must be able to create that directory. An optional absolute
`portal_storage` configuration value can select another private directory;
storage inside the public document root is rejected. PHP's `upload_max_filesize`
must be at least 10M and `post_max_size` at least 12M for maximum-size PDFs.

Use HTTPS. The portal requires HTTPS in production, marks session cookies
Secure/HttpOnly/SameSite, disables caching, and sets a content security policy.
The environment override `PWG_PORTAL_CONFIG` and `portal_test_dsn` are used only
by isolated development tests. Test HTTP behavior is restricted to PHP's
development server and is never enabled by the production configuration.

## Password recovery and communication

Customers use **Orders → Request a quote** to configure and send several
cables in one request. The public catalog anchor opens the same configurator
without requiring a portal account. For an approved customer, contact name, organization and email
come only from that account. The request also appears in Orders and in their
Support conversation. **Orders → Your quote requests → View all quote requests**
keeps an account-scoped history. For an issued quote, staff open the associated
conversation in **Support**, enter an optional quote number and a **Valid through**
date, then select **Save quote validity**. Until then the customer sees
**Awaiting quote**; after the last valid day (Pacific Time) it shows **Expired**
without deleting the request. No expiration is assigned automatically.
Guests must verify via a single-use
link before PWG receives their list. Sending a quote request never places an
order and does not create a guest account.

Verified requests are stored in **Quote requests** in the staff portal. The
server also sends one email containing the complete item list. If email
handoff fails, the request remains visible to staff with that status.
The server uses PHP mail and defaults to `info@pwgquantum.com` for both From
and the internal RFQ inbox. Optional `rfq_from` and `rfq_recipient` entries
in private configuration override these. Confirm that the selected sender is
enabled on Hostinger, and verify real inbox delivery before relying on email.
Unconfirmed requests expire after one hour; expired pending rows are removed
on the next submission. There are no automated approval or support emails.

Customers can change their own password in **Account**. For a forgotten
password, staff first verify the requester, then select **Create reset link**.
Share the link privately with the registered customer. It is displayed once,
expires in one hour, and becomes invalid after use or after another link is
created. Only its SHA-256 hash is stored in the database. Changing or resetting
a password revokes other customer sessions.

## Cable test PDFs

From **Cables & measurements**, select assigned cables and choose
**Download Selected (PDF)**, or choose **Download All (PDF)**. The portal
generates one private PDF with published test conditions, TDR and reflection
charts, sample values, and embedded full-resolution numeric CSV files (where
measurements are available). A cable without measurements is marked as such.
The PDF never includes internal calibration files, Google Drive identifiers,
QR tokens, or other customers' data. Nothing is sent to an AI service.

## Existing cable QR access

Printed `/c/<token>` cable QR links keep their existing capability-based access
policy: anyone holding that QR link can view that cable's public record and
customer report. The portal lists only cables staff assigned to the signed-in
account. The portal does not expose an unassigned cable's token through search.
Its uploaded order/account PDFs always require the approved owner or staff.

The existing local QR dependency in `assets/vendor/qrcode.js` and its MIT
license are preserved. No QR tokens are sent to third-party image services.

## Verification

Run:

```sh
python3 tests/customer-portal-http.py
php tests/cable-access.php
php tests/measurements.php
php tests/measurement-bulk.php
php -n tests/measurement-drive.php
node tests/duplicate-cable.js
```

The HTTP suite starts a temporary PHP development server with separate cookies,
session files, database, uploads, and generated test credentials. It exercises
registration, approval, sharing, ownership checks, PDF downloads, CSRF, support,
suspension, password recovery, password changes, and sign-in rate limits.
It uses SQLite by default and can use a fresh, disposable MySQL/MariaDB database
through `PWG_TEST_MYSQL_DSN`, `PWG_TEST_MYSQL_USER`, and
`PWG_TEST_MYSQL_PASSWORD`. Never point tests at the production database.
The GitHub workflow runs the suite against both SQLite and MariaDB.

After deployment, verify the public sign-in and registration screens and HTTPS
response headers. A staff member can then approve a test customer and assign
the first real records. Empty customer lists and dashboards are intentional
until real customers and records are added; deployment does not seed fake
customer data or change ownership of existing cables.

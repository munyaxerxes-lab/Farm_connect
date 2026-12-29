# FarmConnect — Connected Marketplace System

FarmConnect is a PHP/MySQL direct-to-consumer agricultural marketplace built around the supplied FarmConnect SRS v1.1. The pages are connected through one central router (`public/index.php`); navigation, forms, redirects and role checks all use the detected `/public` application path.

## Requirements
- XAMPP with PHP 8.1+ and MySQL/MariaDB
- Composer
- PHP extensions: `pdo_mysql`, `openssl`, `mbstring`, `fileinfo`
- Gmail account with 2-Step Verification and a Google App Password

## Install on XAMPP
1. Extract the `FarmConnect` folder to `C:\xampp\htdocs\FarmConnect`.
2. Start Apache and MySQL in XAMPP.
3. Open phpMyAdmin and import `database/schema.sql`. It creates `farmconnect_v2`, its tables and starter categories. If you already have the earlier FarmConnect database, import the updated schema again so the added columns and supporting tables are created.
4. In the project folder, copy `.env.example` to `.env`.
5. Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` to match your XAMPP MySQL settings.
6. Configure Gmail SMTP as described below.
7. Open a terminal in `C:\xampp\htdocs\FarmConnect` and run `composer install`.
8. Visit `http://localhost/FarmConnect/public/`.

The application detects the actual `/public` URL path automatically. If you rename the folder, keep `public/assets` in place and reload with Ctrl+F5.

## Gmail SMTP for OTP
1. Enable 2-Step Verification on your Google Account.
2. Create an App Password for FarmConnect from Google Account → Security → App passwords.
3. Put the 16-character App Password (without spaces) in `.env` as `MAIL_PASSWORD`.
4. Set `MAIL_USERNAME` and `MAIL_FROM_ADDRESS` to your Gmail address.
5. Keep `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, and `MAIL_ENCRYPTION=tls`.
6. Never use your regular Gmail password or share the `.env` file.

Registration verification and password reset use six-digit email OTPs. Verification codes are hashed in the database and expire after five minutes. Reset codes are single-use, short-lived and attempt-limited.

## Create the first administrator
1. Register a normal account and verify its email.
2. In phpMyAdmin, run this once, replacing the email:
   `UPDATE users SET role='admin', status='active' WHERE email='you@example.com';`
3. Log out and log back in. The Admin link will appear.

Do not expose public admin registration.

## Connected pages and workflows
- **Visitor:** marketplace home, product details, search/filter, farmer contact and account registration.
- **Authentication:** registration, Gmail OTP verification, login by email or phone, password reset, logout and failed-login lockout.
- **Consumer:** profile, browse/filter, product detail, direct WhatsApp/call contact, structured order request, order status tracking and notifications.
- **Farmer:** dashboard, farm profile/location, add/edit/archive listings, upload up to four product photos, inventory updates, buyer inquiries, order management and verification submission.
- **Administrator:** account moderation, farmer verification review, product moderation, category creation, report queue and basic analytics.
- **System:** role checks on protected pages, CSRF tokens on forms, parameterized database queries, password hashing, hashed OTPs, audit events, in-app notifications and upload type/size checks.

Payment processing, escrow and automated logistics are intentionally excluded by the SRS. Buyers and farmers arrange payment and fulfillment directly. Reviews are not activated because the SRS leaves the review policy subject to stakeholder approval.

## Project structure
- `public/index.php` — connected page router and request handlers
- `public/assets/` — responsive CSS and JavaScript
- `public/uploads/products/` — validated public product photos
- `private/verification/` — private farmer verification evidence
- `app/` — bootstrap, authentication, mail and shared helpers
- `database/schema.sql` — schema and starter categories

## Important
This is a complete academic/MVP implementation of the main connected SRS workflows, not a production security certification. Before public deployment, configure HTTPS and secure session cookies, add malware scanning for uploads, protect and encrypt backups, define audit retention and account-deletion procedures, configure monitoring and test recovery. Do not place the `private` evidence folder under the public web root. On Apache, deny direct web access to `private/` and the `.env` file.

## Additional completed SRS workflows
- **Location directory:** administrators can create and activate/deactivate region, city and quarter/village entries. The product search remains flexible text search so users can still search places before the directory is fully populated.
- **Search analytics:** marketplace searches are counted with query, category, region, city, result count and optional signed-in user reference.
- **Contact analytics:** WhatsApp and call clicks are recorded as inquiries only; they do not create orders or reserve stock.
- **CSV reports:** administrators can download users, products, orders, inquiries and search-event reports from the Admin page. Exports are role-protected and audited.
- **Listing freshness:** stale listings whose harvest date is more than 30 days old and have not had a later stock update are automatically flagged when the application is accessed. Farmers can refresh inventory to update the stock timestamp.
- **Image optimization:** uploaded images are validated and size-limited; when PHP GD is enabled they are resized to a maximum 1600px edge and JPEG-compressed. If GD is unavailable, validated source images are retained.
- **Product sharing:** product pages provide native share support or a copy-link fallback.

## Final local acceptance test
1. Register a farmer and consumer separately; verify both through Gmail OTP.
2. Promote one verified account to admin using the SQL command above.
3. Log in as farmer, complete farm profile, submit verification, create a listing with photos and update stock.
4. Log in as admin, approve/reject a verification, moderate a listing, add a category and manage location entries.
5. Log in as consumer, search for the listing, open the public product URL, test WhatsApp/call tracking and submit an order request.
6. Log in as farmer and update the order to accepted; as consumer confirm it; as farmer complete it. Confirm notifications are generated.
7. As admin, download each CSV report and confirm the rows match the test activity.
8. Test that a consumer cannot open farmer/admin pages, a farmer cannot edit another farmer's listing, and non-admin users cannot download reports.

## Stakeholder decisions still required
The SRS explicitly leaves review policy, stock reservation duration, verification evidence retention, backup RPO/RTO, audit retention, account deletion and operational uptime ownership for stakeholder approval. Reviews are therefore not enabled by default, and no payment, escrow or automated delivery workflow is included. These decisions cannot responsibly be guessed in code. This is an academic/MVP build; complete the acceptance test above in your own XAMPP environment before submission or deployment.

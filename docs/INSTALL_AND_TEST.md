# Install and verify the Tavulani hardening package

## Important
This is a first hardening increment, not a production-certified release. The uploaded archive did not include the SQL schema or a database dump, so schema migrations, foreign keys, indexes, and booking lifecycle changes have not been applied.

## Safe local test
1. Back up your current `C:\xampp\htdocs\hotel-booking` folder and export the `hotel_booking` database.
2. Extract this ZIP into a separate test folder first. Do not overwrite your working project until you have tested it.
3. Preserve the folder name `hotel-booking` for now. `APP_URL` and links still assume `http://localhost/hotel-booking/public`.
4. Confirm Apache and MySQL are running.
5. Open the app and test login, registration, property search, property details, booking submission, owner/staff pages, Super Admin pages, image upload, notifications and reports.
6. For the booking form, submit a normal booking, then try submitting without `csrf_token`; the latter should be rejected with HTTP 419.
7. Review Apache/PHP logs after each test.

## Configuration
- Local development retains `localhost`, database `hotel_booking`, username `root`, and blank password if environment variables are not set.
- For production, set `APP_ENV=production`, `APP_URL`, `DB_HOST`, `DB_NAME`, `DB_USER`, and a non-empty `DB_PASSWORD` in the server environment.
- `.env.example` is documentation only; PHP does not automatically read it. Do not upload real credentials to Git or place secrets in a public directory.
- Production must use HTTPS. The session cookie is marked Secure when PHP detects HTTPS.

## Removed from public web root
Older duplicate copies and diagnostic scripts are moved to `dev_archive/`, outside `public/`. They are kept only for reference. Do not copy `dev_archive/` into a production document root.

## Current limits
- The local folder and URL still use `hotel-booking` to avoid breaking XAMPP links.
- The database name remains `hotel_booking`; renaming it is not necessary for a brand change.
- Online payment processing is not integrated in the uploaded code. Do not treat a payment record as proof that a real card payment was taken.
- Channel-manager/OTA synchronisation is not implemented or verified.
- Full load testing, penetration testing, schema review and end-to-end testing are still required.


## Feature pack v2: database migration
1. Back up the `hotel_booking` database and confirm the backup can be restored.
2. Review `database/migrations/002_platform_features.sql` alongside the actual schema. This migration deliberately does not add foreign keys to existing tables until those column types and constraints are checked.
3. Import the migration in phpMyAdmin or the MySQL CLI. The feature pages show a warning until the required tables exist.
4. Test customer ticket creation and reply; confirm a customer cannot view another customer's ticket by changing the ticket ID.
5. Test Super Admin ticket replies, status and priority updates; verify CSRF rejection when the token is missing or invalid.
6. Test task access with owner, manager, reception and read-only staff accounts. Ensure users cannot switch `property_id` to a property they are not assigned to.
7. Submit a property verification request and review it as Super Admin. The request status is a review record and does not automatically publish the accommodation.
8. Check Platform Health and Feature Flags. Keep experimental feature flags disabled until the actual feature is implemented and tested.
9. Run `php -l` against all PHP files and perform end-to-end tests with a non-production database.

Do not treat a passing PHP syntax check as proof of security or production readiness. Full authorization, concurrency, load, payment, backup-restore and deployment testing is still required.

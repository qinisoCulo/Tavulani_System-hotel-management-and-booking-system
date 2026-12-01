# Tavulani platform: initial code audit

Audit date: 2026-11-29
Scope: static inspection of the uploaded `hotel-booking.zip`; no database dump/schema was included, and no live database or production environment was available.

## What was checked
- Listed project files and identified duplicate/diagnostic files under the public web root.
- Ran `php -l` across the PHP files in the uploaded archive using PHP 8.4.24. All PHP files passed syntax checks in that runtime.
- Inspected application bootstrap/configuration, customer booking flow, customer shared helpers, accommodation permission helpers, image upload handling, and Super Admin shared helpers.
- Performed a preliminary public-web search of accommodation marketplaces and hospitality software.

## Positive findings
- PDO is used with exception mode, associative fetches, and emulated prepares disabled.
- Many database operations use prepared statements.
- Customer registration uses password hashing, and login uses password verification.
- The booking flow validates key form values and dates, uses a database transaction, and locks inventory rows with `FOR UPDATE`.
- Accommodation access helpers distinguish owners from assigned staff and define permissions for manager/reception/read-only staff.
- Image upload code includes file-type checks; it should still be reviewed end-to-end against the production storage model.

## High-priority findings
1. **Booking CSRF protection was missing in the inspected customer booking POST handler.** This package adds a session-bound CSRF token to the property booking form and validates it in `public/customer/booking.php`. This is a focused fix, not a complete security audit.
2. **Database credentials were hardcoded for local XAMPP use.** The package now reads `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` from environment variables, retaining the old root/blank defaults only for development. In production mode, DB_HOST, DB_NAME, DB_USER and a non-empty DB_PASSWORD must be configured.
3. **Session configuration was limited.** The package enables strict session mode, cookie-only sessions, HttpOnly, SameSite=Lax, and Secure cookies when HTTPS is active. Login/logout/session lifecycle still needs a full review.
4. **Old duplicate code and diagnostic scripts were under `public/`.** The `accomodation/tempo/` copy, `customer_pages_bundle/`, its ZIP, `bootstrap-test.php`, and `db-test.php` were moved into `dev_archive/` outside the web root to reduce accidental exposure and confusion.
5. **The uploaded project did not include its database schema/migration files.** Database constraints, indexes, foreign keys, status enums, and the complete booking/payment lifecycle cannot be verified without the actual schema.
6. **Payment gateway is not yet integrated.** The customer support page explicitly says online payments have not been integrated. Do not advertise or launch card payment as operational until a real provider integration, signed webhooks, reconciliation, refunds, and failure tests exist.
7. **Customer support tickets are not persisted.** The customer support page says the current schema has no support-ticket table. Add a real ticket/case workflow before promising in-app support.
8. **Booking inventory holds need expiry/release rules.** The booking flow increments `room_inventory.booked_rooms` while bookings await payment/approval. The lifecycle must reliably release inventory on failed/expired/cancelled bookings and protect concurrent requests. This requires schema-aware implementation and integration tests.
9. **Production reliability has not been demonstrated.** There are no included automated test suites, load-test scripts, deployment manifests, or observability setup in the uploaded archive. A clean PHP lint is not proof that workflows work or that the platform can handle a target number of users.
10. **PHP runtime compatibility needs attention.** The user's reported XAMPP runtime was PHP 8.0.x. The original active source included `never` return types (PHP 8.1+); this package changes those active declarations to `void` to avoid that syntax incompatibility. Still, upgrade to a currently supported PHP 8.x runtime when feasible and test the full application on the exact deployment version before launch.

## Brand note
The code has been rebranded to **Tavulani** as a working candidate. A web search did not establish that the name is legally available. Before public launch, check the CIPC company-name process, CIPC trademark register, relevant international trademark databases, domain names, app stores, and social handles. Similarity—not only exact matches—matters. Do not pay for branding/domain assets until clearance is complete.

## Important limitation
This was a static, first-pass audit of the uploaded files. It did not include penetration testing, a live database, a production deployment, dependency scanning, real payment provider testing, or load testing. Do not treat this package as production-certified.

# Tavulani feature pack v2

This package adds database-backed foundations for:

- Customer support tickets and replies, with a Super Admin support desk.
- Accommodation housekeeping/operations tasks with property-scoped authorization.
- Property verification requests and review decisions.
- Basic platform health diagnostics.
- Feature-flag administration.
- Customer saved-stay UI and save/remove actions on accommodation search cards.

## Database dependency

Run `database/migrations/002_platform_features.sql` only after backing up the database and reviewing the actual schema. Existing schema was not included in the ZIP supplied for this update, so the migration intentionally avoids foreign keys to existing tables and the new pages check whether their tables exist.

## Important limitations

- Feature flags only control features that explicitly check the flag in code. They do not implement the feature by themselves.
- Property verification records a decision but does not automatically alter the accommodation's public listing status.
- No secure identity-document upload is implemented.
- No payment gateway, OTA/channel manager, AI provider, rewards ledger, or automated WhatsApp/email queue is implemented in this feature pack.
- The health dashboard is a basic diagnostic and is not a replacement for APM, alerting, log aggregation, load tests or restore drills.
- Saved stays require the migration and are not available until the `saved_accommodations` table exists.

## Quick verification

From the project root, run:

```bash
find public -name '*.php' -print0 | xargs -0 -n1 php -l
```

Then perform the manual checks in `INSTALL_AND_TEST.md` using a development database, never the production database.

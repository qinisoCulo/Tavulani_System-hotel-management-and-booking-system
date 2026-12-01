# Tavulani AI and Voice Assistant — Setup

## Included in this package

- Shared floating assistant widget for customer, accommodation owner/staff, and Super Admin portals.
- Browser speech-to-text microphone control where supported, plus typed chat. Speech recognition generally requires HTTPS (localhost is usually treated as a secure development origin) and user microphone permission.
- Role-aware server gateway with session authentication, CSRF protection, a per-session request limit, schema-aware read-only context retrieval, and no model-generated SQL execution.
- Customer accommodation listing lookup from the real database when the recognized public listing status column exists. The assistant does not claim date-specific availability or create bookings; customers continue through the existing booking workflow.
- Accommodation owner/staff context limited to properties assigned to that account. Super Admin receives basic counts from supported platform tables.
- Optional OpenAI-compatible chat-completions provider configuration. Without a key, the assistant operates in a limited database-aware mode.

## Configure the AI provider (optional)

Set server environment variables (do not put secrets in JavaScript or commit them to Git):

- `AI_API_KEY` — provider API key.
- `AI_API_BASE_URL` — defaults to `https://api.openai.com/v1`.
- `AI_MODEL` — defaults to `gpt-4o-mini`; select a model available to your provider account.

PHP cURL must be enabled for provider requests. If the provider is not configured or is unavailable, the gateway uses a limited local response. Never expose provider keys in browser code.

## Database and privacy

The assistant reads the existing schema dynamically and uses a fixed set of read-only query templates. It does not store raw chat prompts by default. `database/migrations/003_ai_assistant.sql` is an optional telemetry table definition for a future integration; it is not required by the current assistant and is not automatically applied. Back up and review any migration before running it.

## Important limitations — do not treat as production-complete

- Customer search is not yet a full inventory-aware availability engine. It does not independently reserve rooms, quote a guaranteed total, charge a payment method, cancel bookings, issue refunds, or modify user/property records. Those operations must use the existing validated business workflows.
- The accommodation assistant currently retrieves the user's assigned properties and, when compatible schema is present, a small recent-booking context. It is not a replacement for the existing permission checks on every action.
- Super Admin analytics currently provide basic table counts, not a verified financial ledger, fraud detector, observability stack, or load-testing system.
- Browser speech recognition availability, language quality (including isiZulu), microphone behavior, and AI responses must be tested in target browsers. Some speech APIs process audio using the browser vendor's service.
- Add a production-grade distributed rate limiter, provider budget controls, monitoring, and human approval workflows before exposing this publicly at scale.

## Smoke test

1. Set `APP_URL` to the application's public URL (for local XAMPP, normally `http://localhost/hotel-booking/public`).
2. Sign in separately as customer, accommodation owner/staff, and Super Admin.
3. Confirm the **Talk to Tavulani** button appears in each portal.
4. Type a harmless question and confirm the correct role-specific response.
5. Grant microphone permission on a supported browser and test speech capture; verify you must press Send before the request is submitted.
6. As a customer, ask for accommodation in a destination. Check that results are only from listings marked approved/active/published/verified/live in the recognized status column. Confirm the assistant does not promise date-specific availability.
7. As an owner/staff member, confirm only assigned properties appear. As Super Admin, check the basic record-count response.
8. Test no AI key, an invalid key, provider timeout, expired session, invalid CSRF token, and more than 12 requests in one minute.
9. Run PHP lint across `public/` and test against a backup/development database before deploying.

# Tavulani feature pack v3 — platform features + AI/voice assistant

## Carried forward from v2

- Customer saved stays and paginated accommodation search.
- Customer support tickets and the Super Admin support desk.
- Property operations tasks for housekeeping, maintenance, inspections, guest requests and lost-and-found.
- Property verification request and review workflow.
- Basic platform health diagnostics and feature-flag administration.
- Existing customer, accommodation and Super Admin pages remain the main workflows.

Apply `database/migrations/002_platform_features.sql` only after reviewing the SQL and backing up your existing database.

## Added in v3: AI + voice

- Floating **Talk to Tavulani** assistant added to customer, accommodation owner/staff and Super Admin layouts, plus public accommodation browse/detail, login and registration screens.
- Typed chat and browser microphone speech-to-text, with English (South Africa) and an isiZulu option for browser/provider testing. Speech support depends on browser support and permissions; HTTPS is required in production.
- Role-aware assistant context retrieval. Customers/guests see only public listings whose recognized status field is approved/active/published/verified/live. Owners and staff receive context limited to their assigned properties. Super Admin receives basic counts from available platform tables.
- Customer availability lookup when the message contains two recognized dates and the expected `room_types` and `room_inventory` schema is present. It checks each night's configured inventory and room capacity; the assistant links to the existing property booking page and pre-fills dates/guest count. The existing booking handler rechecks and locks inventory before creating a booking.
- Optional OpenAI-compatible provider integration through server-side environment variables. If no provider key is set, a limited database-aware fallback works without external AI.
- Session authentication, CSRF token validation, message length limits, per-session rate limit and read-only database queries. No model-generated SQL is executed.
- Setup, smoke-test and limitation documentation in `docs/AI_ASSISTANT_SETUP.md`.

## Required configuration

Set `AI_API_KEY`, `AI_API_BASE_URL` and `AI_MODEL` in the server environment to enable advanced conversational answers. PHP cURL is required for provider calls. Do not place secrets in JavaScript, commit keys to Git, or assume the `.env.example` file is automatically loaded.

## Known limitations / not production complete

- The actual database schema was not supplied with this ZIP. The assistant uses schema introspection and conservative fallbacks, but must be integration-tested against your real schema before deployment.
- Natural date recognition is intentionally limited. If it cannot safely parse dates, it will not claim date-specific availability. Final availability, total price and room stock are rechecked by the existing booking flow.
- The assistant does not create or confirm a booking, charge a payment, issue refunds, modify room rates, suspend users, or perform destructive Super Admin actions. It guides users into the existing authorized workflows.
- The owner/staff assistant currently has property-scoped property and recent-booking context; it is not yet a complete natural-language reporting, pricing-optimization, messaging or operations command system.
- Super Admin AI analytics currently provide basic row counts; fraud detection, financial analytics, automatic remediation and system observability are not implemented by the assistant.
- Voice speech recognition and isiZulu quality vary by browser and may be processed by the browser vendor. Test privacy disclosures and supported browsers before public launch.
- The AI telemetry migration `003_ai_assistant.sql` is optional and not used by the current code. No raw prompts are stored by the current gateway.
- The project has not been database-integration-tested, load-tested, penetration-tested, or certified for production. PHP syntax checks are not a substitute for those tests.

## Next engineering phase

1. Integrate against the actual database schema and test all roles/tenants.
2. Complete automated inventory availability and booking concurrency tests.
3. Add provider spend controls, distributed rate limiting, monitoring and explicit privacy/consent UI.
4. Build approved server-side actions for booking assistance, property operations and Super Admin workflows with confirmation and audit logging.
5. Complete pricing breakdown, guest messaging, channel integrations, subscription entitlements, disputes/refunds, backup restore drills and realistic load tests.

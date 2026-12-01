# Tavulani product and engineering roadmap

## Product positioning
Start as a South Africa-first marketplace for hotels, B&Bs, guesthouses, lodges, serviced apartments, and self-catering properties, paired with useful owner operations software. Compete on verified trust, transparent prices, owner-friendly tools, local support, and reliable booking fulfilment—not on feature count alone.

## Competitor landscape reviewed
The following is a representative scan, not an exhaustive review of every product worldwide:
- Consumer marketplaces: Booking.com, Airbnb, Expedia/Hotels.com, Agoda.
- South African marketplaces: LekkeSlaap, TravelGround, SafariNow, Afristay, SA-Venues, RoomsForAfrica.
- Property operations/distribution software: Cloudbeds, SiteMinder, NightsBridge, Expedia Partner Central.

See `COMPETITOR_RESEARCH.md` for source links and capability notes.

## Customer-side differentiators
### Trust and clarity
- Verified property identity and proof-of-control checks, clearly describing exactly what has been verified.
- Full price breakdown before checkout: nightly prices, taxes, fees, deposit, cancellation rules, and payment timing.
- Verified-stay reviews only, anti-review-abuse controls, review responses, and moderation appeals.
- Clear booking timeline: request, property confirmation, payment status, check-in instructions, cancellation and refund progress.
- Accessible, mobile-first search with filters for budget, property type, accessibility, family suitability, pet policy, Wi-Fi, parking, backup power, and location.
- Saved stays, compare list, shareable itineraries, recently viewed stays, and price/availability alerts.
- Localized support channels and multilingual content; WhatsApp support only with appropriate opt-in and business messaging compliance.
- Loyalty/rewards and referral programme only after unit economics and fraud controls are defined.
- Guest self-service changes/cancellations only when allowed by the property policy and payment rules.
- Post-booking extras: airport transfer, breakfast, late checkout, activities, and special requests, with clear pricing and availability.
- AI trip assistant as an optional helper that uses live platform data, explains recommendations, avoids fabricated availability/prices, and hands off to a human when needed.

## Accommodation-side differentiators
- Fast guided onboarding and property verification status with actionable missing-document checklist.
- Multi-property dashboard and unified calendar with bulk price/availability edits.
- Strong booking lifecycle, holds with expiry, cancellation/no-show policy controls, and inventory conflict protection.
- Housekeeping, maintenance, lost-and-found, and guest-request tasks assigned to staff with due times and audit trail.
- Guest messaging templates and automated pre-arrival/check-in/checkout/review requests with consent controls.
- Direct-booking mini-site/widget for the owner's own website, tracking direct conversion.
- Performance insights: occupancy, ADR, RevPAR, cancellation rate, lead time, channel mix, net revenue and repeat guests.
- Transparent payouts, fees, invoice statements, refund/dispute history and reconciliation.
- Role templates plus custom permissions per property, with least privilege and auditable access.
- Low-bandwidth responsive workflows and PWA support as a later phase.
- Channel manager/OTA sync through official partner APIs or a certified integration partner. Do not claim channel sync until a real two-way integration is built and certified.

## Super Admin differentiators
- Global health dashboard: error rate, latency, database health, queue depth, failed notifications, storage and payment webhook health.
- Property verification/moderation queue with evidence, decisions, reasons, appeals and audit history.
- User-risk/fraud queue for suspicious signups, booking velocity, chargeback patterns and review abuse.
- Booking and payment support console with provider references, webhook events, refund workflow, settlement and reconciliation.
- Subscription plan builder with feature entitlements, usage limits, trial/grace-period rules, invoices, failed payment handling and cancellation history.
- Support ticket/case management with SLA timers, priority, assignments, internal notes and customer-visible status.
- Feature flags, controlled rollouts, maintenance mode, incident announcements and version tracking.
- Strong audit log for all sensitive admin actions; privileged access with MFA, re-authentication for dangerous actions, and carefully audited support impersonation (prefer read-only support access).
- Data export/deletion requests, retention policies, consent records, and POPIA-aligned privacy workflows.
- Backup verification, restore drills, incident response runbooks, and status-page integration.

## Architecture and reliability priorities
1. Preserve the existing modular PHP application while centralizing shared security helpers and business rules.
2. Add schema migrations and versioned database changes; establish constraints and indexes based on actual query plans.
3. Make booking creation, inventory reservation, payment state, and cancellation idempotent and transactional.
4. Add expiring holds and a reliable background worker/queue for notifications, webhooks, cleanup, and report generation.
5. Add structured logs, correlation IDs, error monitoring, latency metrics, slow-query logging, and actionable alerts.
6. Add automated tests: unit tests for price/rules, integration tests for DB flows, authorization tests for every role, and end-to-end booking tests.
7. Load-test browse/search, booking concurrency, login, owner dashboard and reports using realistic data. Set explicit SLOs and capacity targets before selecting infrastructure.
8. Use production HTTPS, least-privilege DB credentials, secrets management, backups, restore testing, rate limiting, WAF/CDN where appropriate, and dependency/security scanning.
9. Keep images and generated reports in managed storage outside executable web paths; serve them with strict MIME/type controls and size limits.
10. Add caching only after measuring; never cache private customer/payment data across tenants.

## Delivery gates
- Gate A: schema + security review and backup/restore plan.
- Gate B: booking/inventory correctness and payment lifecycle.
- Gate C: role/tenant isolation tests and admin hardening.
- Gate D: customer/owner features and accessibility/usability review.
- Gate E: load, recovery, and deployment tests.
- Gate F: controlled pilot with selected properties, monitoring, support and rollback plan.

## Do not promise yet
- No "never crashes" guarantee.
- No capacity claim without load-test results.
- No live card-payment claim until provider integration and webhook verification are implemented.
- No OTA/channel-manager claim until tested partner connectivity exists.
- No "verified" or "secure" badge unless the underlying verification/control is documented and audited.


## Implemented in feature-pack v2 (requires migration)
- Customer support tickets with customer-visible replies and a Super Admin support queue.
- Property operations task board for housekeeping, maintenance, inspections, guest requests and lost-and-found.
- Property verification request submission and Super Admin review queue (review decision is not automatically a listing approval).
- Platform health page with basic DB probe, PHP version, table inventory and feature-table readiness.
- Feature flag storage and Super Admin controls; toggles do not activate features unless application code explicitly reads them.
- Customer saved-stay page and save/remove actions on search cards (requires migration).

These modules are database-backed only after `database/migrations/002_platform_features.sql` is applied. Existing schema and role access must be reviewed before production rollout. The platform health page is a basic diagnostic, not full observability. Payment gateway checkout/webhook integration, OTA/channel-manager sync, rewards ledger, MFA, secure document uploads, automated messaging, full data rights workflows, distributed rate limiting, complete analytics, and load-testing remain planned/incomplete unless separately integrated and verified. The new AI voice/text assistant gateway is included in feature-pack v3; its provider must be configured and its schema-dependent data retrieval tested before production use.

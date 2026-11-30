# ARK SaaS App Builder — Foundation 0.1.0

This is the WordPress onboarding plugin for the ARK multi-tenant native-app platform.

## Current scope
- Polished WordPress admin onboarding screen (App Studio).
- Per-site app identity: display name, Android package ID, HTTPS WooCommerce URL and Media Library icon.
- WordPress capability and nonce protection for saving settings.
- Local site instance UUID to prepare tenant binding.
- No GitHub token is collected or stored in WordPress.
- No build is dispatched yet. The UI clearly reports that the SaaS account is not connected.

## Intended production architecture
1. Each customer WordPress site gets a distinct tenant record in the central ARK SaaS control plane.
2. The plugin connects through a one-time pairing flow. The central service issues a revocable site credential; it is stored server-side and never exposed to browser JavaScript.
3. The PHP SaaS control plane owns users, tenants, plans, subscriptions, feature entitlements, licences, purchase codes, build queue and audit logs.
4. A GitHub App or tightly scoped server-side installation credential dispatches builds. Customer sites never receive GitHub PATs, repository write access, signing keys or workflow secrets.
5. Build jobs receive a tenant-scoped configuration. Package ID, app assets, WooCommerce endpoint and signing profile are isolated per tenant.
6. The Flutter app fetches signed tenant configuration and entitlement snapshots. Critical paid actions are enforced server-side; client-side feature hiding is UX only.
7. Subscription expiry changes server-side entitlements and blocks new builds / paid cloud services. Existing installed apps should fail safely with a clear renewal state rather than crash.

## Security boundaries
- WordPress admin actions require the manage_options capability and a WordPress nonce.
- Inputs are sanitized and validated; package IDs use reverse-domain syntax; store URLs must be HTTPS.
- No secrets are printed into the admin page.
- Never call this system “hack-proof”. Use layered controls, signed requests, replay protection, rate limits, per-tenant authorization, short-lived build credentials, audit trails, backups and independent security review.

## Next milestones
- 0.2: central SaaS pairing API contract and tenant connection screen.
- 0.3: central PHP control plane (tenant isolation, users, plans, feature matrix, licences, purchase-code redemption).
- 0.4: GitHub App build orchestration and tenant-specific build queue.
- 0.5: Flutter tenant bootstrap, signed config cache and remote entitlement enforcement.
- 0.6: integration tests, abuse tests, release signing and operational runbooks.

The existing ARK Native App Builder plugin is intentionally left untouched while this new SaaS foundation is developed.

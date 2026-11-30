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


## Secure GitHub Build Center (0.2.0 work in progress)

Open **ARK App Studio → Build Center**.

### GitHub connection
- Create a GitHub fine-grained personal access token for the single repository that contains the Flutter source.
- Select only that repository under Repository access.
- Grant **Actions: Read and write** and **Contents: Read**. Do not grant administration, account, organization, secrets, or workflow-management permissions.
- Enter owner, repository, workflow file and branch/ref in the Build Center.
- The token must use the fine-grained `github_pat_` format.
- The plugin verifies repository and workflow read access before saving the connection.
- Token is encrypted at rest with AES-256-GCM using WordPress secret salts. It is never returned to JavaScript, HTML, AJAX responses or build records.
- Disconnect removes the locally stored encrypted credential. Also revoke the token in GitHub when no longer needed.

### Build monitoring and artifact download
- A build request dispatches the selected GitHub Actions workflow.
- The Build Center discovers the resulting workflow run, polls run/job/step status and shows live progress.
- A successful workflow's artifact is downloaded through an authenticated WordPress admin action. The GitHub artifact URL/token is not exposed to the browser.
- Build rows are associated with the WordPress user who started them. Download/status actions verify the same owner and administrator capability.
- GitHub artifacts expire according to the workflow retention policy; the current GlowHit workflow retains artifacts for 14 days.
- Download is an artifact ZIP containing APK output(s); extract the ZIP to install the APK.

### Current limitations — do not mistake these for completed SaaS functionality
- The current Flutter workflow builds the existing GlowHit app with its existing package identity. It does not yet inject unique tenant branding/package IDs or generate a separate app runtime per customer.
- The current GitHub connection is an initial single-site administrator integration using a repository-scoped fine-grained PAT. It is not yet the final central GitHub App control plane.
- A WordPress site administrator and hosting operator can access that site's database/files. Protect WordPress admin accounts, hosting panel, backups and `wp-config.php`; no plugin can protect secrets from a fully compromised hosting account.
- Before enabling shared multi-user SaaS on one WordPress installation, replace this local admin boundary with central tenant-scoped authorization and per-tenant GitHub App installations/credentials.
- Configure the repository as private if source-code confidentiality is required. A public repository can be read by anyone even when the token itself is restricted.

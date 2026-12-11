# ARK SaaS App Builder — Implementation Plan

## Baseline inspected (2026-12-11)

Repositories:
- `arshadzen023-byte/pluginstore-wordpress` (GitHub metadata currently reports **Public**)
- `arshadzen023-byte/ark-native-commerce-platform` (GitHub metadata currently reports **Public**)

The uploaded `ark-ecosystem-suite-product-designer-1.0.29.zip` contains the ARK Ecosystem Suite with:
- `includes/designer/designer.php` and existing Designer catalog/UI assets
- `includes/bridge/bridge.php`
- `includes/studio/studio.php`
- many existing regression tests for tenant identity, build isolation, media origin, publish response, slider/navigation and recovery.

The repository's actual main branch contains separate plugins:
- `wp-content/plugins/ark-app-designer/` (designer PHP/assets/tests)
- `wp-content/plugins/ark-native-api-bridge/`
- `wp-content/plugins/ark-native-app-builder/`

## Confirmed integration gaps

1. Current `ark-native-app-builder/includes/class-ark-nab.php` is an older single-admin build form:
   - Admin menu requires `manage_options`.
   - It posts `version_name`, `version_code`, and a timestamp `build_id`.
   - It does not supply mandatory `tenant_id` and `designer_id`.
   - It dispatches the configured workflow from the hard-coded `main` ref.
   - Its build artifact endpoint uses one global option/file pointer and is not tenant-scoped.
   - It stores only one latest artifact, not per-user/per-tenant build history.

2. Current Flutter workflow `.github/workflows/flutter-release.yml` requires:
   - HTTPS `store_url`
   - `app_name`, reverse-domain `package_name`
   - UUID `tenant_id`, UUID `designer_id`
   - UUID-compatible unique `build_id`
   - optional icon and Firebase configuration URLs which must be on the same verified store host.
   It runs Java 21, Flutter analyze, tests and split-per-ABI APK release build, then uploads an Actions artifact.

3. Designer API on main currently exposes public `GET /ark-designer/v1/config` and public SQL slider reads, but studio draft/publish, component catalog, media and source operations are protected by `current_user_can('manage_options')`. Native Bridge JWT authorization restores the current WordPress user but Designer `can_design()` is capability-based, so customer-role Studio access needs a dedicated owner/admin authorization contract and must not be widened to all authenticated users.

4. Existing published Designer config and SQL slider tables are scoped by the WordPress installation database. The Flutter tenant architecture document says the actual isolation boundary is each separate WordPress store URL, immutable build tenant UUID and per-owner Designer UUID. That contract must remain authoritative.

5. The uploaded ZIP includes Studio and tenant regression suites that must be preserved and run. Do not rebuild Components/Properties catalog from scratch; use the current allow-listed Designer component catalog and renderer contracts.

## Build sequence

### Phase A — Public Plugin / Private Build Broker
- Public WordPress plugin is onboarding/control UI and may contain no private GitHub credentials.
- GitHub App or a narrow server-side build broker owns private source dispatch credentials. Do not ship a PAT in the public plugin or browser.
- Validate store ownership by a WordPress-authenticated account and server-side enrollment proof.
- Issue immutable tenant_id and designer_id UUIDs per store installation.
- Create per-build UUID, persist state by (tenant_id, build_id, initiating_user_id), and pass exact required workflow inputs.
- Poll workflow/artifact server-side; downloads require authenticated owner authorization.
- No global latest-build URL, public Actions artifact URL, or shared storage path.

### Phase B — Designer Companion App
- Authenticate against the store's WordPress Native Bridge, not a shared account service.
- Tenant + owner identity accompanies every draft/publish/media/product/content operation.
- Commerce management uses WordPress/WooCommerce role capabilities and dedicated admin endpoints; customer sessions must not receive manage_options privileges.
- Existing order/product/category/user/coupon/payment/shipping/sales functionality must be mapped to WooCommerce REST/Store APIs or protected management endpoints and checked against the current role.
- Media and published config remain sourced from the selected tenant's WordPress store.

### Phase C — Server-driven Customer App
- Keep the existing Flutter runtime and renderer allow-list.
- Designer JSON controls existing native components, their properties, ordering, page layout and links without app reinstall.
- A plugin can register its own renderer extension through a versioned manifest and supported component schema. Unknown/incompatible components must fail closed to a safe fallback.
- New native code, permissions, SDKs, hardware access or a renderer absent from installed APK cannot be delivered as executable JSON. It requires a new signed APK. Remote code execution / downloading arbitrary Dart is not an acceptable implementation.
- Add tenant-scoped plugin manifest discovery and schema version compatibility after the base isolation and ownership checks are covered.

## Required test gates

1. Existing Designer / Bridge / Studio tests and package ZIP.
2. Builder unit/contract tests: UUID identity, package validation, dispatch payload names, unique run per build, tenant-owned build history, secure artifact authorization, concurrent users and replay attempts.
3. Flutter: analyze, all existing unit/widget tests, release APK.
4. Two real staging WordPress stores:
   - account A cannot read/write account B's draft, published JSON, media, build history or artifacts;
   - same app binary with tenant A cannot use tenant B's Designer config;
   - distinct package IDs and build IDs;
   - each customer obtains only their own APK.
5. Verify Actions run and artifact file names before claiming the build is ready.

## Security stop conditions

- Never put private repository PATs, signing keys, Firebase private credentials, or tenant secrets into a public plugin package, browser JavaScript, Flutter source, or public workflow output.
- The two repositories currently report Public visibility. Repository privacy must be changed separately in GitHub settings if private source confidentiality is required.
- Do not merge or deploy this foundation until all CI checks pass and the two-tenant staging tests are recorded.

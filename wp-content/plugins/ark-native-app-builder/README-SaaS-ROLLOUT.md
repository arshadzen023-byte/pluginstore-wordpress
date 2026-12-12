# ARK Native App Builder — SaaS rollout notes

This is the existing WordPress-side Flutter APK dispatch form. It is not yet the final public multi-tenant SaaS App Builder.

## Current main-branch behavior
- Admin page requires `manage_options`.
- Site administrator configures GitHub owner/repository/workflow and a GitHub fine-grained token.
- Form dispatches one workflow with legacy inputs and writes a single `ark_nab_last_build` option.
- Artifact upload validates one global `ark_nab_build_token` and writes a timestamp-named APK into `uploads/ark-native-builds`.
- This is a single-admin/single-latest-artifact flow, not per-customer SaaS build ownership.

## Required SaaS transition
1. Keep private GitHub credentials out of public plugin distributions and browser clients. Use a central GitHub App/build broker with narrowly scoped permissions.
2. Enrol and verify each HTTPS WordPress store, then persist immutable tenant and Designer UUIDs.
3. Dispatch the current `flutter-release.yml` workflow with exact inputs: `store_url`, `app_name`, `package_name`, `tenant_id`, `designer_id`, optional icon/Firebase URLs, and unique UUID `build_id`.
4. Persist per-tenant/per-user build state; remove the global latest-build pointer from the SaaS path.
5. Poll GitHub Actions and bind artifact download to the authenticated tenant and initiating user. Never expose GitHub tokens or temporary artifact URLs to browser JavaScript.
6. Separate build records and APK artifacts by tenant + build UUID.
7. Enforce per-user rate limits, replay protection and cross-tenant negative authorization tests.

## Release gates
- PHP syntax and contract tests.
- Two independent staging WordPress sites, two users and two distinct APK artifacts.
- Tests prove site A cannot inspect/download site B's build.
- Existing Designer, WooCommerce bridge, Flutter components/properties and checkout regression tests remain green.

Do not deploy this legacy implementation as a multi-tenant public service until these gates pass.

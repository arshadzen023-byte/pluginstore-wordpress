# ARK Central Build Broker

This plugin is intended to run only on the platform WordPress site (for example, `https://pluginstore.shop`). Customer stores install the public ARK Native App Builder plugin, not this broker.

## Server-side GitHub credential

The broker first reads the existing platform constants `ARK_SAAS_GITHUB_TOKEN`, `ARK_SAAS_GITHUB_OWNER`, `ARK_SAAS_GITHUB_REPO`, `ARK_SAAS_GITHUB_WORKFLOW` and `ARK_SAAS_GITHUB_REF` from `wp-config.php`. These match the current pluginstore.shop configuration, so no duplicate constants or token copy are required. The broker also accepts the newer `ARK_BUILD_BROKER_GITHUB_*` names as overrides for future deployments.

Keep the GitHub token only in the platform server's `wp-config.php`. Never commit it or put it in a public plugin ZIP. Use a fine-grained token restricted to the Flutter repository with Actions read/write and Metadata read. The broker checks the constants server-side and never returns the token to a customer store.

## Register a customer store

1. Install and activate ARK App Designer and ARK Native App Builder on the customer WordPress store.
2. Open **ARK App Builder** and copy its Tenant UUID and Designer Owner UUID.
3. On pluginstore.shop, activate this broker plugin and open **ARK Build Broker**.
4. Register the exact HTTPS customer Store URL with those two UUIDs.
5. Copy the one-time shared Broker Secret from the success notice. It cannot be recovered from the database; rotate/re-register if lost.
6. On the customer store, open **ARK App Builder → Build connection settings**. Set the broker URL to `https://pluginstore.shop/wp-json/ark-build-broker/v1` and paste the shared Broker Secret.
7. Save settings and submit a test build.

## Request security and current limits

- Customer-to-broker requests use timestamped HMAC-SHA256 signatures and one-time nonces.
- The broker checks the registered tenant UUID, exact store URL and Designer Owner UUID before dispatch.
- The broker creates a central build record before contacting GitHub and rejects duplicate build UUIDs.
- Build rows are tenant-scoped and carry the initiating WordPress user ID from that store.
- Customer plugin code stores only a per-store broker signing secret. It does not store or receive the GitHub credential.
- The broker supports signed dispatch, tenant-scoped status lookup, matching the Actions run by Build UUID, and authenticated artifact discovery. The download endpoint verifies the same tenant and initiating WordPress user, then returns a short-lived HTTPS GitHub artifact URL; the customer Builder redirects to that temporary URL. The downloadable file is the Actions artifact ZIP containing the release APK variants.
- The central broker plugin must be installed and configured on the actual pluginstore.shop server before customer build dispatch can work. A repository commit alone does not deploy it.
- The WordPress plugin database stores the derived HMAC key for each tenant. Protect the platform database and WordPress salts as production secrets.


### Cross-installation HMAC signing key

Customer WordPress and the central Broker may be separate WordPress installations with different `wp-config.php` salts. The shared signing key is therefore derived as `SHA-256(one-time tenant secret)` on both sides; it must not depend on either installation's `wp_salt('auth')`. Existing tenants registered with the previous salt-dependent derivation must rotate their Broker Secret after this update is deployed on both installations.

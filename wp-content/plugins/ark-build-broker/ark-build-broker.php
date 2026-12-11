<?php
/**
 * Plugin Name: ARK Central Build Broker
 * Description: Server-side GitHub Actions dispatcher for isolated ARK customer app builds.
 * Version: 0.1.0
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) exit;

final class ARK_Central_Build_Broker {
    const VERSION = '0.1.0';
    const NS = 'ark-build-broker/v1';
    private static $instance;
    private $tenants;
    private $builds;
    private $nonces;

    public static function instance() {
        return self::$instance ?: (self::$instance = new self());
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $tenants = $wpdb->prefix . 'ark_broker_tenants';
        $builds = $wpdb->prefix . 'ark_broker_builds';
        $nonces = $wpdb->prefix . 'ark_broker_nonces';
        dbDelta("CREATE TABLE {$tenants} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            tenant_id char(36) NOT NULL,
            designer_id char(36) NOT NULL,
            store_url varchar(255) NOT NULL,
            secret_hash char(64) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY tenant_id (tenant_id),
            UNIQUE KEY store_url (store_url)
        ) {$charset};");
        dbDelta("CREATE TABLE {$builds} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            build_id char(36) NOT NULL,
            tenant_id char(36) NOT NULL,
            initiating_user_id bigint(20) unsigned NOT NULL,
            app_name varchar(48) NOT NULL,
            package_name varchar(190) NOT NULL,
            status varchar(32) NOT NULL DEFAULT 'dispatching',
            workflow_run_id bigint(20) unsigned NULL,
            workflow_url text NULL,
            artifact_id bigint(20) unsigned NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY build_id (build_id),
            KEY tenant_user (tenant_id,initiating_user_id),
            KEY tenant_status (tenant_id,status)
        ) {$charset};");
        dbDelta("CREATE TABLE {$nonces} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            tenant_id char(36) NOT NULL,
            request_nonce varchar(80) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY tenant_nonce (tenant_id,request_nonce),
            KEY created_at (created_at)
        ) {$charset};");
    }

    private function __construct() {
        global $wpdb;
        $this->tenants = $wpdb->prefix . 'ark_broker_tenants';
        $this->builds = $wpdb->prefix . 'ark_broker_builds';
        $this->nonces = $wpdb->prefix . 'ark_broker_nonces';
        add_action('rest_api_init', [$this, 'routes']);
        add_action('admin_menu', [$this, 'admin_menu']);
    }

    /**
     * Resolve platform-only GitHub settings. Prefer the documented broker constants,
     * while accepting the existing ARK_SAAS_* wp-config.php names used by pluginstore.shop.
     * Credentials are never returned to REST responses or customer-side code.
     */
    private function github_setting($name, $legacy_name = '') {
        if (defined($name) && constant($name) !== '') return constant($name);
        if ($legacy_name && defined($legacy_name) && constant($legacy_name) !== '') return constant($legacy_name);
        return '';
    }

    private function github_token() {
        return $this->github_setting('ARK_BUILD_BROKER_GITHUB_TOKEN', 'ARK_SAAS_GITHUB_TOKEN');
    }

    private function github_owner() {
        return $this->github_setting('ARK_BUILD_BROKER_GITHUB_OWNER', 'ARK_SAAS_GITHUB_OWNER');
    }

    private function github_repo() {
        return $this->github_setting('ARK_BUILD_BROKER_GITHUB_REPO', 'ARK_SAAS_GITHUB_REPO');
    }

    private function github_workflow() {
        return $this->github_setting('ARK_BUILD_BROKER_GITHUB_WORKFLOW', 'ARK_SAAS_GITHUB_WORKFLOW') ?: 'flutter-release.yml';
    }

    private function github_ref() {
        return $this->github_setting('ARK_BUILD_BROKER_GITHUB_REF', 'ARK_SAAS_GITHUB_REF') ?: 'main';
    }

    private function github_ready() {
        return $this->github_token() !== '' && $this->github_owner() !== '' && $this->github_repo() !== '';
    }

    public function routes() {
        register_rest_route(self::NS, '/dispatch', [
            'methods' => 'POST',
            'callback' => [$this, 'dispatch'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::NS, '/builds/(?P<build_id>[a-f0-9-]{36})', [
            'methods' => 'GET',
            'callback' => [$this, 'status'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::NS, '/download/(?P<build_id>[a-f0-9-]{36})', [
            'methods' => 'POST',
            'callback' => [$this, 'download'],
            'permission_callback' => '__return_true',
        ]);
    }

    private function authenticate(WP_REST_Request $request) {
        global $wpdb;
        $tenant_id = sanitize_text_field($request->get_header('x-ark-tenant'));
        $timestamp = sanitize_text_field($request->get_header('x-ark-timestamp'));
        $nonce = sanitize_text_field($request->get_header('x-ark-nonce'));
        $signature = strtolower(sanitize_text_field($request->get_header('x-ark-signature')));
        if (!wp_is_uuid($tenant_id) || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300
            || !preg_match('/^[A-Za-z0-9_-]{20,80}$/', $nonce) || !preg_match('/^[a-f0-9]{64}$/', $signature)) {
            return new WP_Error('ark_broker_auth', 'Invalid or expired broker authentication headers.', ['status' => 401]);
        }
        $tenant = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->tenants} WHERE tenant_id = %s AND status = 'active' LIMIT 1",
            $tenant_id
        ));
        if (!$tenant) return new WP_Error('ark_broker_tenant', 'Tenant is not registered or is disabled.', ['status' => 403]);

        $body = (string) $request->get_body();
        $canonical = strtoupper($request->get_method()) . "\n" . $request->get_route() . "\n" . $timestamp . "\n" . $nonce . "\n" . $body;
        $expected = hash_hmac('sha256', $canonical, $tenant->secret_hash);
        if (!hash_equals($expected, $signature)) return new WP_Error('ark_broker_signature', 'Broker request signature is invalid.', ['status' => 401]);

        $inserted = $wpdb->insert($this->nonces, [
            'tenant_id' => $tenant_id,
            'request_nonce' => $nonce,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ], ['%s','%s','%s']);
        if (!$inserted) return new WP_Error('ark_broker_replay', 'This broker request has already been used.', ['status' => 409]);
        $wpdb->query($wpdb->prepare("DELETE FROM {$this->nonces} WHERE created_at < %s", gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));
        return $tenant;
    }

    private function valid_store_asset_url($asset_url, $store_url) {
        if ($asset_url === '') return true;
        $asset = wp_parse_url($asset_url);
        $store = wp_parse_url($store_url);
        return is_array($asset) && is_array($store)
            && strtolower($asset['scheme'] ?? '') === 'https'
            && strtolower($asset['host'] ?? '') === strtolower($store['host'] ?? '');
    }

    public function dispatch(WP_REST_Request $request) {
        global $wpdb;
        if (!$this->github_ready()) return new WP_Error('ark_broker_unconfigured', 'Central GitHub credential is not configured on the platform server.', ['status' => 503]);
        $tenant = $this->authenticate($request);
        if (is_wp_error($tenant)) return $tenant;
        $data = $request->get_json_params();
        $store_url = untrailingslashit(esc_url_raw($data['store_url'] ?? ''));
        $registered_url = untrailingslashit($tenant->store_url);
        $designer_id = sanitize_text_field($data['designer_id'] ?? '');
        $build_id = sanitize_text_field($data['build_id'] ?? '');
        $user_id = absint($data['initiating_user_id'] ?? 0);
        $app_name = sanitize_text_field($data['app_name'] ?? '');
        $package = strtolower(sanitize_text_field($data['package_name'] ?? ''));
        if ($store_url !== $registered_url || !hash_equals($tenant->designer_id, $designer_id)) {
            return new WP_Error('ark_broker_identity', 'Store URL or Designer owner UUID does not match the registered tenant.', ['status' => 403]);
        }
        if (!wp_is_uuid($build_id) || !$user_id || $app_name === '' || strlen($app_name) > 48
            || !preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2,}$/', $package)) {
            return new WP_Error('ark_broker_payload', 'Build identity, app name or package ID is invalid.', ['status' => 400]);
        }
        $icon_url = esc_url_raw($data['app_icon_url'] ?? '');
        $firebase_url = esc_url_raw($data['firebase_config_url'] ?? '');
        if (!$this->valid_store_asset_url($icon_url, $store_url) || !$this->valid_store_asset_url($firebase_url, $store_url)) {
            return new WP_Error('ark_broker_asset_origin', 'App icon and Firebase config must be HTTPS assets hosted on the registered customer store.', ['status' => 400]);
        }
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->builds} WHERE build_id = %s", $build_id));
        if ($existing) return new WP_Error('ark_broker_duplicate', 'Build UUID already exists.', ['status' => 409]);

        $now = gmdate('Y-m-d H:i:s');
        $saved = $wpdb->insert($this->builds, [
            'build_id' => $build_id,
            'tenant_id' => $tenant->tenant_id,
            'initiating_user_id' => $user_id,
            'app_name' => $app_name,
            'package_name' => $package,
            'status' => 'dispatching',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s','%s','%d','%s','%s','%s','%s','%s']);
        if (!$saved) return new WP_Error('ark_broker_storage', 'Central broker could not create the build record.', ['status' => 500]);

        $owner = rawurlencode($this->github_owner());
        $repo = rawurlencode($this->github_repo());
        $workflow = $this->github_workflow();
        $dispatch_url = sprintf('https://api.github.com/repos/%s/%s/actions/workflows/%s/dispatches', $owner, $repo, rawurlencode($workflow));
        $inputs = [
            'store_url' => $store_url,
            'app_name' => $app_name,
            'package_name' => $package,
            'tenant_id' => $tenant->tenant_id,
            'designer_id' => $tenant->designer_id,
            'app_icon_url' => $icon_url,
            'firebase_config_url' => $firebase_url,
            'build_id' => $build_id,
        ];
        $response = wp_remote_post($dispatch_url, [
            'timeout' => 30,
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->github_token(),
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ARK-Central-Build-Broker',
            ],
            'body' => wp_json_encode(['ref' => $this->github_ref(), 'inputs' => $inputs]),
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 204) {
            $wpdb->update($this->builds, ['status' => 'dispatch_failed', 'updated_at' => gmdate('Y-m-d H:i:s')], ['build_id' => $build_id], ['%s','%s'], ['%s']);
            $message = is_wp_error($response) ? $response->get_error_message() : 'GitHub rejected the workflow dispatch (HTTP ' . absint(wp_remote_retrieve_response_code($response)) . ').';
            return new WP_Error('ark_broker_dispatch', $message, ['status' => 502, 'build_id' => $build_id]);
        }
        $workflow_url = 'https://github.com/' . $owner . '/' . $repo . '/actions';
        $wpdb->update($this->builds, ['status' => 'queued', 'workflow_url' => $workflow_url, 'updated_at' => gmdate('Y-m-d H:i:s')], ['build_id' => $build_id], ['%s','%s','%s'], ['%s']);
        return rest_ensure_response([
            'success' => true,
            'build_id' => $build_id,
            'tenant_id' => $tenant->tenant_id,
            'designer_id' => $tenant->designer_id,
            'status' => 'queued',
        ]);
    }

    public function status(WP_REST_Request $request) {
        global $wpdb;
        $tenant = $this->authenticate($request);
        if (is_wp_error($tenant)) return $tenant;
        $build_id = sanitize_text_field($request['build_id']);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT build_id, app_name, package_name, status, workflow_run_id, workflow_url, artifact_id, created_at
             FROM {$this->builds} WHERE tenant_id = %s AND build_id = %s LIMIT 1",
            $tenant->tenant_id, $build_id
        ), ARRAY_A);
        if (!$row) return new WP_Error('ark_broker_not_found', 'Build not found for this tenant.', ['status' => 404]);

        // Resolve the exact Actions run by its immutable build UUID; never use a global latest-run pointer.
        if ($this->github_ready() && (in_array($row['status'], ['dispatching','queued','in_progress'], true) || ($row['status'] === 'success' && empty($row['artifact_id'])))) {
            $owner = rawurlencode($this->github_owner());
            $repo = rawurlencode($this->github_repo());
            $runs_url = sprintf('https://api.github.com/repos/%s/%s/actions/runs?event=workflow_dispatch&branch=' . rawurlencode($this->github_ref()) . '&per_page=100', $owner, $repo);
            $runs_response = wp_remote_get($runs_url, ['timeout' => 20, 'headers' => [
                'Accept' => 'application/vnd.github+json',
                'Authorization' => 'Bearer ' . $this->github_token(),
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ARK-Central-Build-Broker',
            ]]);
            if (!is_wp_error($runs_response) && wp_remote_retrieve_response_code($runs_response) === 200) {
                $runs_data = json_decode(wp_remote_retrieve_body($runs_response), true);
                foreach (($runs_data['workflow_runs'] ?? []) as $run) {
                    if (strpos((string) ($run['display_title'] ?? ''), $build_id) === false) continue;
                    $status_value = sanitize_key($run['status'] ?? 'queued');
                    if ($status_value === 'completed') $status_value = sanitize_key($run['conclusion'] ?? 'completed');
                    $run_id = absint($run['id'] ?? 0);
                    $artifact_id = 0;
                    if ($status_value === 'success' && $run_id) {
                        $artifacts_url = sprintf('https://api.github.com/repos/%s/%s/actions/runs/%d/artifacts', $owner, $repo, $run_id);
                        $artifacts_response = wp_remote_get($artifacts_url, ['timeout' => 20, 'headers' => [
                            'Accept' => 'application/vnd.github+json',
                            'Authorization' => 'Bearer ' . $this->github_token(),
                            'X-GitHub-Api-Version' => '2022-11-28',
                            'User-Agent' => 'ARK-Central-Build-Broker',
                        ]]);
                        if (!is_wp_error($artifacts_response) && wp_remote_retrieve_response_code($artifacts_response) === 200) {
                            $artifact_data = json_decode(wp_remote_retrieve_body($artifacts_response), true);
                            foreach (($artifact_data['artifacts'] ?? []) as $artifact) {
                                if (strpos((string) ($artifact['name'] ?? ''), $build_id) !== false && empty($artifact['expired'])) {
                                    $artifact_id = absint($artifact['id'] ?? 0);
                                    break;
                                }
                            }
                        }
                    }
                    $wpdb->update($this->builds, [
                        'status' => $status_value,
                        'workflow_run_id' => $run_id ?: null,
                        'workflow_url' => esc_url_raw($run['html_url'] ?? ''),
                        'artifact_id' => $artifact_id ?: null,
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ], ['tenant_id' => $tenant->tenant_id, 'build_id' => $build_id], ['%s','%d','%s','%d','%s'], ['%s','%s']);
                    break;
                }
            }
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT build_id, app_name, package_name, status, workflow_run_id, workflow_url, artifact_id, created_at
                 FROM {$this->builds} WHERE tenant_id = %s AND build_id = %s LIMIT 1",
                $tenant->tenant_id, $build_id
            ), ARRAY_A);
        }
        return rest_ensure_response($row);
    }

    public function download(WP_REST_Request $request) {
        global $wpdb;
        if (!$this->github_ready()) return new WP_Error('ark_broker_unconfigured', 'Central GitHub credential is not configured.', ['status' => 503]);
        $tenant = $this->authenticate($request);
        if (is_wp_error($tenant)) return $tenant;
        $build_id = sanitize_text_field($request['build_id']);
        $data = $request->get_json_params();
        $user_id = absint($data['initiating_user_id'] ?? 0);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT build_id, tenant_id, initiating_user_id, status, artifact_id FROM {$this->builds}
             WHERE tenant_id = %s AND build_id = %s LIMIT 1",
            $tenant->tenant_id, $build_id
        ));
        if (!$row || !$user_id || absint($row->initiating_user_id) !== $user_id) {
            return new WP_Error('ark_broker_download_forbidden', 'This build does not belong to the authenticated store user.', ['status' => 403]);
        }
        if ($row->status !== 'success' || !absint($row->artifact_id)) {
            return new WP_Error('ark_broker_artifact_unavailable', 'The APK artifact is not ready or has expired.', ['status' => 409]);
        }
        $owner = rawurlencode($this->github_owner());
        $repo = rawurlencode($this->github_repo());
        $url = sprintf('https://api.github.com/repos/%s/%s/actions/artifacts/%d/zip', $owner, $repo, absint($row->artifact_id));
        $response = wp_remote_get($url, [
            'timeout' => 20,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'Authorization' => 'Bearer ' . $this->github_token(),
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ARK-Central-Build-Broker',
            ],
        ]);
        if (is_wp_error($response)) return $response;
        $code = wp_remote_retrieve_response_code($response);
        $download_url = wp_remote_retrieve_header($response, 'location');
        if ($code !== 302 || !$download_url || !preg_match('#^https://#i', $download_url)) {
            return new WP_Error('ark_broker_artifact_download', 'GitHub did not return a valid temporary artifact URL.', ['status' => 502]);
        }
        return rest_ensure_response([
            'success' => true,
            'build_id' => $build_id,
            'download_url' => esc_url_raw($download_url),
            'expires_in' => 60,
            'file_name' => 'ark-customer-apk-' . $build_id . '.zip',
        ]);
    }

    public function admin_menu() {
        add_menu_page('ARK Build Broker', 'ARK Build Broker', 'manage_options', 'ark-build-broker', [$this, 'admin_page'], 'dashicons-shield-alt', 59);
    }

    public function admin_page() {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        $notice = '';
        if (!empty($_POST['ark_broker_register'])) {
            check_admin_referer('ark_broker_register');
            $tenant_id = sanitize_text_field(wp_unslash($_POST['tenant_id'] ?? ''));
            $designer_id = sanitize_text_field(wp_unslash($_POST['designer_id'] ?? ''));
            $store_url = untrailingslashit(esc_url_raw(wp_unslash($_POST['store_url'] ?? '')));
            $parts = wp_parse_url($store_url);
            if (!wp_is_uuid($tenant_id) || !wp_is_uuid($designer_id) || empty($parts['host']) || strtolower($parts['scheme'] ?? '') !== 'https') {
                $notice = '<div class="notice notice-error"><p>Enter valid Tenant UUID, Designer Owner UUID and HTTPS Store URL.</p></div>';
            } else {
                $secret = wp_generate_password(56, false, false);
                $secret_hash = hash_hmac('sha256', $secret, wp_salt('auth'));
                $inserted = $wpdb->insert($this->tenants, [
                    'tenant_id' => $tenant_id,
                    'designer_id' => $designer_id,
                    'store_url' => $store_url,
                    'secret_hash' => $secret_hash,
                    'status' => 'active',
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ], ['%s','%s','%s','%s','%s','%s']);
                if ($inserted) {
                    $notice = '<div class="notice notice-success"><p><strong>Tenant registered.</strong> Copy this shared broker secret now; it is shown only once: <code>' . esc_html($secret) . '</code></p></div>';
                } else {
                    $notice = '<div class="notice notice-error"><p>Could not register tenant. Check for an existing Tenant UUID or Store URL.</p></div>';
                }
            }
        }
        if (!empty($_POST['ark_broker_rotate'])) {
            $tenant_id = sanitize_text_field(wp_unslash($_POST['tenant_id'] ?? ''));
            check_admin_referer('ark_broker_rotate_' . $tenant_id);
            if (wp_is_uuid($tenant_id)) {
                $secret = wp_generate_password(56, false, false);
                $secret_hash = hash_hmac('sha256', $secret, wp_salt('auth'));
                $updated = $wpdb->update($this->tenants, ['secret_hash' => $secret_hash], ['tenant_id' => $tenant_id, 'status' => 'active'], ['%s'], ['%s','%s']);
                if ($updated) {
                    $notice = '<div class="notice notice-success"><p><strong>Broker Secret rotated.</strong> Replace the secret on the customer store now; it is shown only once: <code>' . esc_html($secret) . '</code></p></div>';
                } else {
                    $notice = '<div class="notice notice-error"><p>Could not rotate the secret. Check that the tenant is active.</p></div>';
                }
            }
        }
        $rows = $wpdb->get_results("SELECT tenant_id, designer_id, store_url, status, created_at FROM {$this->tenants} ORDER BY id DESC LIMIT 100");
        echo '<div class="wrap"><h1>ARK Central Build Broker</h1>' . $notice;
        echo '<p>GitHub credential status: <strong>' . ($this->github_ready() ? 'Configured on server' : 'Missing server constants') . '</strong>. No GitHub token is stored in customer plugin settings.</p>';
        echo '<h2>Register customer store</h2><form method="post">';
        wp_nonce_field('ark_broker_register');
        echo '<table class="form-table"><tr><th>Store URL</th><td><input class="regular-text" type="url" name="store_url" required placeholder="https://customer-store.example"></td></tr>';
        echo '<tr><th>Tenant UUID</th><td><input class="regular-text" name="tenant_id" required></td></tr>';
        echo '<tr><th>Designer Owner UUID</th><td><input class="regular-text" name="designer_id" required></td></tr></table>';
        submit_button('Register Store', 'primary', 'ark_broker_register');
        echo '</form><h2>Registered stores</h2><table class="widefat striped"><thead><tr><th>Store</th><th>Tenant</th><th>Designer Owner</th><th>Status</th><th>Created</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html($row->store_url) . '</td><td><code>' . esc_html($row->tenant_id) . '</code></td><td><code>' . esc_html($row->designer_id) . '</code></td><td>' . esc_html($row->status) . '</td><td>' . esc_html($row->created_at) . '</td><td>';
            echo '<form method="post">';
            wp_nonce_field('ark_broker_rotate_' . $row->tenant_id);
            echo '<input type="hidden" name="tenant_id" value="' . esc_attr($row->tenant_id) . '"><button class="button" name="ark_broker_rotate" value="1" type="submit">Rotate Secret</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}

register_activation_hook(__FILE__, ['ARK_Central_Build_Broker', 'activate']);
add_action('plugins_loaded', ['ARK_Central_Build_Broker', 'instance']);

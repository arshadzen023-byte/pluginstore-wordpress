<?php
if (!defined('ABSPATH')) exit;

/**
 * ARK Native App Builder — tenant-aware build dispatcher.
 *
 * Public plugin code contains no platform-wide credential. Each WordPress
 * installation stores its own narrowly-scoped GitHub Actions credential.
 */
final class ARK_NAB {
    private static $instance;
    private $key = 'ark_nab_settings';
    private $table;

    public static function instance() {
        return self::$instance ?: (self::$instance = new self());
    }

    public static function activate() {
        global $wpdb;
        if (!get_option('ark_nab_build_token')) {
            add_option('ark_nab_build_token', wp_generate_password(48, false, false), '', false);
        }
        if (!get_option('ark_nab_tenant_id')) {
            add_option('ark_nab_tenant_id', wp_generate_uuid4(), '', false);
        }
        // The Designer plugin owns the stable store-owner UUID. Keep a compatible
        // fallback option name only when Designer has not been activated yet.
        if (class_exists('ARK_App_Designer') && method_exists('ARK_App_Designer', 'ensure_owner_uuid')) {
            ARK_App_Designer::ensure_owner_uuid();
        } elseif (!get_option('ark_app_designer_owner_uuid')) {
            add_option('ark_app_designer_owner_uuid', wp_generate_uuid4(), '', false);
        }
        if (!get_option('ark_nab_settings')) {
            add_option('ark_nab_settings', [
                'app_name' => get_bloginfo('name'),
                'package' => 'com.ark.glowhit',
                'version' => '1.0.0',
                'version_code' => '1',
                'owner' => '',
                'repo' => '',
                'workflow' => 'flutter-release.yml',
                'github_token' => '',
            ], '', false);
        }

        $table = $wpdb->prefix . 'ark_nab_builds';
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            build_id char(36) NOT NULL,
            tenant_id char(36) NOT NULL,
            designer_id char(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            app_name varchar(48) NOT NULL,
            package_name varchar(190) NOT NULL,
            status varchar(32) NOT NULL DEFAULT 'dispatch_requested',
            workflow_url text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY build_id (build_id),
            KEY tenant_user (tenant_id,user_id),
            KEY created_at (created_at)
        ) {$charset};");
        update_option('ark_nab_schema_version', '2', false);
    }

    private function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'ark_nab_builds';
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'settings']);
        add_action('rest_api_init', [$this, 'routes']);
        add_shortcode('ark_app_builder', [$this, 'shortcode']);
        add_action('admin_init', [$this, 'maybe_upgrade']);
    }

    public function maybe_upgrade() {
        if (get_option('ark_nab_schema_version') !== '2') self::activate();
    }

    private function opts() {
        return wp_parse_args(get_option($this->key, []), [
            'app_name' => get_bloginfo('name'),
            'package' => 'com.ark.glowhit',
            'version' => '1.0.0',
            'version_code' => '1',
            'owner' => '',
            'repo' => '',
            'workflow' => 'flutter-release.yml',
            'github_token' => '',
        ]);
    }

    private function can_build() {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    public function menu() {
        add_menu_page('ARK App Builder', 'ARK App Builder', 'manage_woocommerce', 'ark-native-app-builder', [$this, 'page'], 'dashicons-smartphone', 58);
    }

    public function settings() {
        register_setting('ark_nab_group', $this->key, [$this, 'sanitize']);
    }

    public function sanitize($input) {
        if (!current_user_can('manage_options')) return $this->opts();
        $old = $this->opts();
        $out = $old;
        $out['app_name'] = sanitize_text_field($input['app_name'] ?? $old['app_name']);
        $out['package'] = sanitize_text_field($input['package'] ?? $old['package']);
        $out['version'] = sanitize_text_field($input['version'] ?? $old['version']);
        $out['version_code'] = (string) max(1, absint($input['version_code'] ?? 1));
        $out['owner'] = sanitize_text_field($input['owner'] ?? $old['owner']);
        $out['repo'] = sanitize_text_field($input['repo'] ?? $old['repo']);
        $out['workflow'] = sanitize_file_name($input['workflow'] ?? $old['workflow']);
        if (!empty($input['github_token'])) $out['github_token'] = sanitize_text_field($input['github_token']);
        return $out;
    }

    public function page() {
        if (!$this->can_build()) wp_die(esc_html__('You are not allowed to build this store app.', 'ark-nab'));
        $message = '';
        if (!empty($_POST['ark_nab_submit_build'])) {
            check_admin_referer('ark_nab_submit_build');
            $result = $this->dispatch_build(wp_unslash($_POST), get_current_user_id());
            if (is_wp_error($result)) {
                $message = '<div class="notice notice-error"><p>' . esc_html($result->get_error_message()) . '</p></div>';
            } else {
                $message = '<div class="notice notice-success"><p>Build dispatched. <a target="_blank" rel="noopener" href="' . esc_url($result['url']) . '">Open GitHub Actions</a></p></div>';
            }
        }
        $o = $this->opts();
        echo '<div class="wrap"><h1>ARK App Builder</h1>' . $message;
        echo '<p>Builds are recorded against this WordPress store, the signed-in user and a unique build UUID.</p>';
        echo '<form method="post">';
        wp_nonce_field('ark_nab_submit_build');
        echo '<table class="form-table"><tr><th><label for="ark_app_name">App name</label></th><td><input required maxlength="48" id="ark_app_name" name="app_name" class="regular-text" value="' . esc_attr($o['app_name']) . '"></td></tr>';
        echo '<tr><th><label for="ark_package">Android package ID</label></th><td><input required id="ark_package" name="package_name" class="regular-text" value="' . esc_attr($o['package']) . '"><p class="description">Example: com.brand.store. Use a unique reverse-domain ID for each customer app.</p></td></tr>';
        echo '<tr><th><label for="ark_icon">App icon URL (optional)</label></th><td><input type="url" id="ark_icon" name="app_icon_url" class="regular-text" placeholder="HTTPS image URL hosted on this store"></td></tr>';
        echo '<tr><th><label for="ark_firebase">Firebase config URL (optional)</label></th><td><input type="url" id="ark_firebase" name="firebase_config_url" class="regular-text" placeholder="HTTPS google-services.json URL hosted on this store"></td></tr></table>';
        submit_button('Build this Store App', 'primary', 'ark_nab_submit_build');
        echo '</form><hr><h2>Recent builds</h2>';
        $this->render_history(get_current_user_id());
        if (current_user_can('manage_options')) {
            echo '<hr><h2>Build connection settings</h2><form method="post" action="options.php">';
            settings_fields('ark_nab_group');
            foreach (['owner' => 'GitHub owner', 'repo' => 'GitHub repository', 'workflow' => 'Workflow filename'] as $key => $label) {
                echo '<p><label>' . esc_html($label) . '<br><input class="regular-text" name="' . esc_attr($this->key . '[' . $key . ']') . '" value="' . esc_attr($o[$key]) . '"></label></p>';
            }
            $token_placeholder = $o['github_token'] ? 'Saved — enter to rotate' : 'Fine-grained token with Actions read/write';
            echo '<p><label>GitHub Actions token (store administrator only)<br><input type="password" autocomplete="new-password" class="regular-text" name="' . esc_attr($this->key . '[github_token]') . '" placeholder="' . esc_attr($token_placeholder) . '"></label></p>';
            submit_button('Save build connection');
            echo '<p class="description">This credential is stored only in this WordPress installation. Never paste it into app code, public JavaScript or a downloadable plugin package.</p></form>';
        }
        echo '</div>';
    }

    public function shortcode() {
        if (!$this->can_build()) return '<p>You need the WooCommerce Shop Manager or Administrator role to build this store app.</p>';
        ob_start();
        echo '<div class="ark-app-builder"><h2>Build your Store App</h2>';
        if (!empty($_POST['ark_nab_front_submit'])) {
            if (!isset($_POST['_ark_nab_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_ark_nab_nonce'])), 'ark_nab_front_build')) {
                echo '<p>Security check failed. Please refresh and try again.</p>';
            } else {
                $result = $this->dispatch_build(wp_unslash($_POST), get_current_user_id());
                if (is_wp_error($result)) echo '<p>' . esc_html($result->get_error_message()) . '</p>';
                else echo '<p>Build dispatched. <a href="' . esc_url($result['url']) . '" target="_blank" rel="noopener">View build</a></p>';
            }
        }
        echo '<form method="post"><input type="hidden" name="_ark_nab_nonce" value="' . esc_attr(wp_create_nonce('ark_nab_front_build')) . '">';
        echo '<p><label>App name <input required maxlength="48" name="app_name" value="' . esc_attr($this->opts()['app_name']) . '"></label></p>';
        echo '<p><label>Package ID <input required name="package_name" placeholder="com.brand.store"></label></p>';
        echo '<p><label>App icon URL <input type="url" name="app_icon_url"></label></p>';
        echo '<p><label>Firebase config URL <input type="url" name="firebase_config_url"></label></p>';
        echo '<button type="submit" name="ark_nab_front_submit" value="1">Build App</button></form>';
        $this->render_history(get_current_user_id());
        echo '</div>';
        return ob_get_clean();
    }

    private function valid_store_asset_url($url) {
        if ($url === '') return true;
        $asset = wp_parse_url($url);
        $store = wp_parse_url(home_url('/'));
        return is_array($asset) && is_array($store)
            && strtolower($asset['scheme'] ?? '') === 'https'
            && strtolower($asset['host'] ?? '') === strtolower($store['host'] ?? '');
    }

    private function dispatch_build($input, $user_id) {
        if (!$this->can_build()) return new WP_Error('forbidden', 'You cannot build this store app.');
        $o = $this->opts();
        if (!$o['owner'] || !$o['repo'] || !$o['github_token']) {
            return new WP_Error('configuration', 'The store administrator must configure the GitHub Actions connection first.');
        }
        $app_name = sanitize_text_field($input['app_name'] ?? $o['app_name']);
        $package = strtolower(sanitize_text_field($input['package_name'] ?? $o['package']));
        if ($app_name === '' || strlen($app_name) > 48) return new WP_Error('app_name', 'App name must be 1–48 characters.');
        if (!preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2,}$/', $package)) return new WP_Error('package', 'Use a reverse-domain package ID, for example com.brand.store.');
        $icon = esc_url_raw($input['app_icon_url'] ?? '');
        $firebase = esc_url_raw($input['firebase_config_url'] ?? '');
        if (!$this->valid_store_asset_url($icon) || !$this->valid_store_asset_url($firebase)) {
            return new WP_Error('asset_origin', 'Icon and Firebase config URLs must use HTTPS on this WordPress store domain.');
        }

        $recent = get_transient('ark_nab_rate_' . absint($user_id));
        if ($recent) return new WP_Error('rate_limit', 'Please wait 10 minutes before starting another build.');
        set_transient('ark_nab_rate_' . absint($user_id), 1, 10 * MINUTE_IN_SECONDS);

        $tenant_id = (string) get_option('ark_nab_tenant_id');
        $designer_id = class_exists('ARK_App_Designer') && method_exists('ARK_App_Designer', 'ensure_owner_uuid')
            ? (string) ARK_App_Designer::ensure_owner_uuid()
            : (string) get_option('ark_app_designer_owner_uuid', '');
        if (!wp_is_uuid($tenant_id) || !wp_is_uuid($designer_id)) {
            return new WP_Error('tenant_identity', 'This store has an invalid tenant or Designer identity. Reactivate the plugin or contact support.');
        }
        $build_id = wp_generate_uuid4();
        $url = sprintf('https://api.github.com/repos/%s/%s/actions/workflows/%s/dispatches', rawurlencode($o['owner']), rawurlencode($o['repo']), rawurlencode($o['workflow']));
        $payload = [
            'ref' => 'main',
            'inputs' => [
                'store_url' => untrailingslashit(home_url('/')),
                'app_name' => $app_name,
                'package_name' => $package,
                'tenant_id' => $tenant_id,
                'designer_id' => $designer_id,
                'app_icon_url' => $icon,
                'firebase_config_url' => $firebase,
                'build_id' => $build_id,
            ],
        ];
        $response = wp_remote_post($url, [
            'timeout' => 30,
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $o['github_token'],
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ARK-Native-App-Builder',
            ],
            'body' => wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) {
            delete_transient('ark_nab_rate_' . absint($user_id));
            return $response;
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 204) {
            delete_transient('ark_nab_rate_' . absint($user_id));
            return new WP_Error('github_dispatch', 'GitHub rejected the build request (HTTP ' . absint($code) . '). Check the repository token and workflow permissions.');
        }

        global $wpdb;
        $inserted = $wpdb->insert($this->table, [
            'build_id' => $build_id,
            'tenant_id' => $tenant_id,
            'designer_id' => $designer_id,
            'user_id' => absint($user_id),
            'app_name' => $app_name,
            'package_name' => $package,
            'status' => 'dispatch_requested',
            'workflow_url' => 'https://github.com/' . rawurlencode($o['owner']) . '/' . rawurlencode($o['repo']) . '/actions',
            'created_at' => current_time('mysql', true),
        ], ['%s','%s','%s','%d','%s','%s','%s','%s']);
        if (!$inserted) return new WP_Error('build_record', 'GitHub accepted the build but this store could not save its build record. Contact the store administrator with build ID ' . $build_id . '.');
        return ['build_id' => $build_id, 'url' => 'https://github.com/' . $o['owner'] . '/' . $o['repo'] . '/actions'];
    }

    private function render_history($user_id) {
        $this->refresh_build_statuses($user_id);
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT build_id, app_name, package_name, status, workflow_url, created_at FROM {$this->table} WHERE tenant_id = %s AND user_id = %d ORDER BY id DESC LIMIT 20",
            get_option('ark_nab_tenant_id'), absint($user_id)
        ));
        if (!$rows) { echo '<p>No builds yet.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>Build ID</th><th>App</th><th>Package</th><th>Status</th><th>Created (UTC)</th><th>Actions</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td><code>' . esc_html($row->build_id) . '</code></td><td>' . esc_html($row->app_name) . '</td><td><code>' . esc_html($row->package_name) . '</code></td><td>' . esc_html($row->status) . '</td><td>' . esc_html($row->created_at) . '</td><td><a target="_blank" rel="noopener" href="' . esc_url($row->workflow_url) . '">GitHub Actions</a></td></tr>';
        }
        echo '</tbody></table>';
    }

    private function refresh_build_statuses($user_id) {
        $o = $this->opts();
        if (!$o['owner'] || !$o['repo'] || !$o['github_token']) return;
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT build_id FROM {$this->table} WHERE tenant_id = %s AND user_id = %d AND status IN ('dispatch_requested','queued','in_progress') ORDER BY id DESC LIMIT 10",
            get_option('ark_nab_tenant_id'), absint($user_id)
        ));
        if (!$rows) return;
        $url = sprintf('https://api.github.com/repos/%s/%s/actions/runs?event=workflow_dispatch&branch=main&per_page=100', rawurlencode($o['owner']), rawurlencode($o['repo']));
        $response = wp_remote_get($url, ['timeout' => 20, 'headers' => ['Accept' => 'application/vnd.github+json', 'Authorization' => 'Bearer ' . $o['github_token'], 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'ARK-Native-App-Builder']]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return;
        $data = json_decode(wp_remote_retrieve_body($response), true);
        foreach (($data['workflow_runs'] ?? []) as $run) {
            $title = (string) ($run['display_title'] ?? '');
            foreach ($rows as $row) {
                if (strpos($title, $row->build_id) === false) continue;
                $status = sanitize_key($run['status'] ?? 'queued');
                if ($status === 'completed') $status = sanitize_key($run['conclusion'] ?? 'completed');
                $wpdb->update($this->table, ['status' => $status, 'workflow_url' => esc_url_raw($run['html_url'] ?? '')], ['build_id' => $row->build_id, 'tenant_id' => get_option('ark_nab_tenant_id'), 'user_id' => absint($user_id)], ['%s','%s'], ['%s','%s','%d']);
            }
        }
    }

    public function routes() {
        register_rest_route('ark-native/v1', '/builds', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_builds'],
            'permission_callback' => function () { return $this->can_build(); },
        ]);
    }

    public function rest_builds() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT build_id, app_name, package_name, status, created_at FROM {$this->table} WHERE tenant_id = %s AND user_id = %d ORDER BY id DESC LIMIT 20",
            get_option('ark_nab_tenant_id'), get_current_user_id()
        ), ARRAY_A);
        return rest_ensure_response(['tenant_id' => get_option('ark_nab_tenant_id'), 'builds' => $rows]);
    }
}

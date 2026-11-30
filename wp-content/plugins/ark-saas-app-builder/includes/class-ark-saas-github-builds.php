<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Private, repository-scoped GitHub Actions build center.
 * A fine-grained PAT is encrypted at rest and is never sent to the browser.
 * This is an initial single-WordPress-site build owner; SaaS tenant control-plane
 * authorization must replace this boundary before shared-host multi-tenant use.
 */
final class ARK_SaaS_GitHub_Builds {
    private const OPTION = 'ark_saas_github_build_settings_v1';
    private const TABLE = 'ark_saas_builds';
    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            owner_user_id bigint(20) unsigned NOT NULL,
            repo_owner varchar(100) NOT NULL,
            repo_name varchar(100) NOT NULL,
            workflow_file varchar(190) NOT NULL,
            git_ref varchar(190) NOT NULL,
            run_id bigint(20) unsigned DEFAULT NULL,
            artifact_id bigint(20) unsigned DEFAULT NULL,
            artifact_name varchar(190) DEFAULT NULL,
            status varchar(32) NOT NULL DEFAULT 'queued',
            conclusion varchar(32) DEFAULT NULL,
            run_url text DEFAULT NULL,
            started_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY owner_user_id (owner_user_id),
            KEY run_id (run_id),
            KEY status (status)
        ) {$charset};";
        dbDelta($sql);
    }

    private function __construct() {
        add_action('admin_menu', [$this, 'menu'], 20);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_post_ark_saas_github_connect', [$this, 'connect']);
        add_action('admin_post_ark_saas_github_disconnect', [$this, 'disconnect']);
        add_action('admin_post_ark_saas_start_build', [$this, 'start_build']);
        add_action('admin_post_ark_saas_download_build', [$this, 'download_build']);
        add_action('wp_ajax_ark_saas_build_status', [$this, 'ajax_status']);
    }

    private function can_manage() {
        return current_user_can('manage_options');
    }

    private function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    private function settings() {
        return wp_parse_args(get_option(self::OPTION, []), [
            'owner' => '', 'repo' => '', 'workflow' => 'flutter-release.yml',
            'ref' => 'main', 'token_cipher' => '', 'connected_at' => ''
        ]);
    }

    private function key() {
        if (!function_exists('openssl_encrypt')) return false;
        return hash('sha256', wp_salt('auth') . wp_salt('secure_auth') . wp_salt('logged_in'), true);
    }

    private function encrypt_token($token) {
        $key = $this->key();
        if (!$key) return new WP_Error('ark_crypto_unavailable', 'OpenSSL encryption is unavailable on this server.');
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'ark-saas-github-v1');
        if ($cipher === false) return new WP_Error('ark_encrypt_failed', 'Could not encrypt GitHub credential.');
        return base64_encode($iv . $tag . $cipher);
    }

    private function decrypt_token() {
        $s = $this->settings();
        if (empty($s['token_cipher'])) return new WP_Error('ark_not_connected', 'Connect a GitHub repository first.');
        $key = $this->key();
        $raw = base64_decode($s['token_cipher'], true);
        if (!$key || $raw === false || strlen($raw) < 29) return new WP_Error('ark_token_unreadable', 'Stored GitHub credential cannot be decrypted. Reconnect GitHub.');
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $token = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'ark-saas-github-v1');
        if (!is_string($token) || $token === '') return new WP_Error('ark_token_unreadable', 'Stored GitHub credential cannot be decrypted. Reconnect GitHub.');
        return $token;
    }

    private function api($method, $path, $body = null) {
        $token = $this->decrypt_token();
        if (is_wp_error($token)) return $token;
        $url = 'https://api.github.com' . $path;
        $args = [
            'method' => strtoupper($method),
            'timeout' => 25,
            'redirection' => 2,
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'Authorization' => 'Bearer ' . $token,
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ARK-App-Studio'
            ]
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) return $response;
        $code = wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($data) && !empty($data['message']) ? sanitize_text_field($data['message']) : 'GitHub API request failed.';
            return new WP_Error('ark_github_http_' . $code, 'GitHub HTTP ' . $code . ': ' . $message, ['status' => $code]);
        }
        return ['code' => $code, 'data' => is_array($data) ? $data : [], 'headers' => wp_remote_retrieve_headers($response)];
    }

    public function menu() {
        add_submenu_page('ark-saas-app-studio', 'Build Center', 'Build Center', 'manage_options', 'ark-saas-build-center', [$this, 'page']);
    }

    public function assets($hook) {
        if ($hook !== 'ark-saas-app-studio_page_ark-saas-build-center') return;
        wp_enqueue_style('ark-saas-build-center', ARK_SAAS_AB_URL . 'assets/build-center.css', [], ARK_SAAS_AB_VERSION);
        wp_enqueue_script('ark-saas-build-center', ARK_SAAS_AB_URL . 'assets/build-center.js', ['jquery'], ARK_SAAS_AB_VERSION, true);
        wp_localize_script('ark-saas-build-center', 'ArkSaaSBuild', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('ark_saas_build_status'),
            'pollMs' => 8000,
            'strings' => ['checking' => __('Checking build status…', 'ark-saas-app-builder')]
        ]);
    }

    public function connect() {
        if (!$this->can_manage()) wp_die('Forbidden', 403);
        check_admin_referer('ark_saas_github_connect');
        $owner = isset($_POST['repo_owner']) ? sanitize_text_field(wp_unslash($_POST['repo_owner'])) : '';
        $repo = isset($_POST['repo_name']) ? sanitize_text_field(wp_unslash($_POST['repo_name'])) : '';
        $workflow = isset($_POST['workflow_file']) ? sanitize_file_name(wp_unslash($_POST['workflow_file'])) : 'flutter-release.yml';
        $ref = isset($_POST['git_ref']) ? sanitize_text_field(wp_unslash($_POST['git_ref'])) : 'main';
        $token = isset($_POST['github_token']) ? trim((string) wp_unslash($_POST['github_token'])) : '';
        $token = preg_replace('/\s+/', '', $token);
        if (!preg_match('/^[A-Za-z0-9-]{1,100}$/', $owner) || !preg_match('/^[A-Za-z0-9._-]{1,100}$/', $repo)) {
            $this->redirect_notice('invalid_repo'); 
        }
        if (!preg_match('/^[A-Za-z0-9._\/-]{1,190}$/', $ref) || strpos($ref, '..') !== false) $this->redirect_notice('invalid_ref');
        if (!preg_match('/^[A-Za-z0-9._-]{1,120}\.yml$/', $workflow)) $this->redirect_notice('invalid_workflow');
        if ($token === '' || !preg_match('/^github_pat_[A-Za-z0-9_]+$/', $token)) $this->redirect_notice('invalid_token');

        $encrypted = $this->encrypt_token($token);
        if (is_wp_error($encrypted)) $this->redirect_notice('crypto_error');
        $old = $this->settings();
        update_option(self::OPTION, [
            'owner' => $owner, 'repo' => $repo, 'workflow' => $workflow, 'ref' => $ref,
            'token_cipher' => $encrypted, 'connected_at' => current_time('mysql', true)
        ], false);

        $check = $this->api('GET', '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo));
        if (is_wp_error($check)) {
            update_option(self::OPTION, $old, false);
            $this->redirect_notice('github_check_failed');
        }
        $wf = $this->api('GET', '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/actions/workflows/' . rawurlencode($workflow));
        if (is_wp_error($wf)) {
            update_option(self::OPTION, $old, false);
            $this->redirect_notice('workflow_check_failed');
        }
        $workflow_state = $wf['data']['state'] ?? 'unknown';
        if ($workflow_state !== 'active') {
            update_option(self::OPTION, $old, false);
            $this->redirect_notice('workflow_disabled');
        }
        $this->redirect_notice('connected');
    }

    private function redirect_notice($code) {
        wp_safe_redirect(add_query_arg(['page' => 'ark-saas-build-center', 'ark_notice' => $code], admin_url('admin.php')));
        exit;
    }

    public function disconnect() {
        if (!$this->can_manage()) wp_die('Forbidden', 403);
        check_admin_referer('ark_saas_github_disconnect');
        delete_option(self::OPTION);
        $this->redirect_notice('disconnected');
    }

    public function start_build() {
        if (!$this->can_manage()) wp_die('Forbidden', 403);
        check_admin_referer('ark_saas_start_build');
        $s = $this->settings();
        if (empty($s['token_cipher']) || empty($s['owner']) || empty($s['repo'])) $this->redirect_notice('not_connected');
        $ref = isset($_POST['git_ref']) ? sanitize_text_field(wp_unslash($_POST['git_ref'])) : $s['ref'];
        if (!preg_match('/^[A-Za-z0-9._\/-]{1,190}$/', $ref) || strpos($ref, '..') !== false) $this->redirect_notice('invalid_ref');
        global $wpdb;
        $recent = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE owner_user_id = %d AND started_at >= %s ORDER BY id DESC LIMIT 1",
            get_current_user_id(), gmdate('Y-m-d H:i:s', time() - 120)
        ));
        if ($recent) $this->redirect_notice('rate_limited');
        $active = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE owner_user_id = %d AND status IN ('dispatching','queued','in_progress') ORDER BY id DESC LIMIT 1",
            get_current_user_id()
        ));
        if ($active) $this->redirect_notice('build_already_running');
        $now = current_time('mysql', true);
        $inserted = $wpdb->insert($this->table(), [
            'owner_user_id' => get_current_user_id(), 'repo_owner' => $s['owner'], 'repo_name' => $s['repo'],
            'workflow_file' => $s['workflow'], 'git_ref' => $ref, 'status' => 'dispatching',
            'started_at' => $now, 'updated_at' => $now
        ], ['%d','%s','%s','%s','%s','%s','%s','%s']);
        if (!$inserted) $this->redirect_notice('db_error');
        $build_id = (int) $wpdb->insert_id;
        $dispatch = $this->api('POST', '/repos/' . rawurlencode($s['owner']) . '/' . rawurlencode($s['repo']) . '/actions/workflows/' . rawurlencode($s['workflow']) . '/dispatches', ['ref' => $ref]);
        if (is_wp_error($dispatch)) {
            $wpdb->update($this->table(), ['status' => 'failed', 'conclusion' => 'dispatch_failed', 'updated_at' => current_time('mysql', true)], ['id' => $build_id], ['%s','%s','%s'], ['%d']);
            $this->redirect_notice('dispatch_failed');
        }
        $wpdb->update($this->table(), ['status' => 'queued', 'updated_at' => current_time('mysql', true)], ['id' => $build_id], ['%s','%s'], ['%d']);
        wp_safe_redirect(add_query_arg(['page' => 'ark-saas-build-center', 'build' => $build_id], admin_url('admin.php')));
        exit;
    }

    private function owned_build($id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table()} WHERE id = %d AND owner_user_id = %d", $id, get_current_user_id()), ARRAY_A);
        return $row ?: null;
    }

    private function refresh_build($row) {
        global $wpdb;
        if (!$row) return new WP_Error('ark_build_not_found', 'Build not found.');
        $owner = rawurlencode($row['repo_owner']);
        $repo = rawurlencode($row['repo_name']);
        $run_id = (int) $row['run_id'];
        if (!$run_id) {
            $runs = $this->api('GET', '/repos/' . $owner . '/' . $repo . '/actions/workflows/' . rawurlencode($row['workflow_file']) . '/runs?event=workflow_dispatch&branch=' . rawurlencode($row['git_ref']) . '&per_page=10');
            if (is_wp_error($runs)) return $runs;
            $started = strtotime($row['started_at']) - 30;
            foreach (($runs['data']['workflow_runs'] ?? []) as $run) {
                if (($run['event'] ?? '') !== 'workflow_dispatch') continue;
                if (($run['head_branch'] ?? '') !== $row['git_ref']) continue;
                if (strtotime($run['created_at'] ?? '') < $started) continue;
                $run_id = (int) ($run['id'] ?? 0);
                if ($run_id) {
                    $wpdb->update($this->table(), ['run_id' => $run_id, 'run_url' => esc_url_raw($run['html_url'] ?? ''), 'status' => sanitize_key($run['status'] ?? 'queued'), 'updated_at' => current_time('mysql', true)], ['id' => $row['id']]);
                    $row['run_id'] = $run_id;
                    break;
                }
            }
            if (!$run_id) return ['status' => 'queued', 'conclusion' => null, 'jobs' => [], 'artifact' => null, 'run_url' => ''];
        }
        $run = $this->api('GET', '/repos/' . $owner . '/' . $repo . '/actions/runs/' . $run_id);
        if (is_wp_error($run)) return $run;
        $status = sanitize_key($run['data']['status'] ?? 'queued');
        $conclusion = isset($run['data']['conclusion']) ? sanitize_key($run['data']['conclusion']) : null;
        $jobs = $this->api('GET', '/repos/' . $owner . '/' . $repo . '/actions/runs/' . $run_id . '/jobs?per_page=100');
        $job_rows = [];
        if (!is_wp_error($jobs)) {
            foreach (($jobs['data']['jobs'] ?? []) as $job) {
                $steps = [];
                foreach (($job['steps'] ?? []) as $step) {
                    $steps[] = ['name' => sanitize_text_field($step['name'] ?? ''), 'status' => sanitize_key($step['status'] ?? ''), 'conclusion' => sanitize_key($step['conclusion'] ?? '')];
                }
                $job_rows[] = ['name' => sanitize_text_field($job['name'] ?? 'Build'), 'status' => sanitize_key($job['status'] ?? ''), 'conclusion' => sanitize_key($job['conclusion'] ?? ''), 'steps' => $steps];
            }
        }
        $artifact = null;
        if ($status === 'completed' && $conclusion === 'success') {
            $artifacts = $this->api('GET', '/repos/' . $owner . '/' . $repo . '/actions/runs/' . $run_id . '/artifacts?per_page=100');
            if (!is_wp_error($artifacts)) {
                foreach (($artifacts['data']['artifacts'] ?? []) as $a) {
                    if (!empty($a['expired'])) continue;
                    $artifact = ['id' => (int) $a['id'], 'name' => sanitize_text_field($a['name'] ?? 'APK build'), 'expired' => false];
                    break;
                }
            }
        }
        $wpdb->update($this->table(), [
            'status' => $status, 'conclusion' => $conclusion,
            'artifact_id' => $artifact['id'] ?? null, 'artifact_name' => $artifact['name'] ?? null,
            'run_url' => esc_url_raw($run['data']['html_url'] ?? ''),
            'updated_at' => current_time('mysql', true)
        ], ['id' => $row['id']]);
        return ['status' => $status, 'conclusion' => $conclusion, 'jobs' => $job_rows, 'artifact' => $artifact, 'run_url' => esc_url_raw($run['data']['html_url'] ?? '')];
    }

    public function ajax_status() {
        if (!$this->can_manage()) wp_send_json_error(['message' => 'Forbidden'], 403);
        check_ajax_referer('ark_saas_build_status', 'nonce');
        $id = isset($_POST['build_id']) ? absint($_POST['build_id']) : 0;
        $row = $this->owned_build($id);
        if (!$row) wp_send_json_error(['message' => 'Build not found.'], 404);
        $result = $this->refresh_build($row);
        if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 502);
        wp_send_json_success($result);
    }

    public function download_build() {
        if (!$this->can_manage()) wp_die('Forbidden', 403);
        $id = isset($_GET['build_id']) ? absint($_GET['build_id']) : 0;
        check_admin_referer('ark_saas_download_build_' . $id);
        $row = $this->owned_build($id);
        if (!$row || $row['status'] !== 'completed' || $row['conclusion'] !== 'success' || empty($row['artifact_id'])) wp_die('Build artifact unavailable.', 404);
        $temp = wp_tempnam('ark-apk-artifact.zip');
        if (!$temp) wp_die('Could not create temporary download file.', 500);
        $url = 'https://api.github.com/repos/' . rawurlencode($row['repo_owner']) . '/' . rawurlencode($row['repo_name']) . '/actions/artifacts/' . (int) $row['artifact_id'] . '/zip';
        $token = $this->decrypt_token();
        if (is_wp_error($token)) { @unlink($temp); wp_die('GitHub connection expired. Reconnect GitHub.', 403); }
        $response = wp_remote_get($url, [
            'timeout' => 120, 'redirection' => 5, 'stream' => true, 'filename' => $temp,
            'headers' => ['Accept' => 'application/vnd.github+json', 'Authorization' => 'Bearer ' . $token, 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'ARK-App-Studio']
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 || !file_exists($temp) || filesize($temp) < 100) {
            @unlink($temp);
            wp_die('GitHub artifact download failed or expired. Check the build run and reconnect if needed.', 502);
        }
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="ark-app-build-' . $id . '.zip"');
        header('Content-Length: ' . filesize($temp));
        readfile($temp);
        @unlink($temp);
        exit;
    }

    public function page() {
        if (!$this->can_manage()) return;
        $s = $this->settings();
        global $wpdb;
        $builds = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->table()} WHERE owner_user_id = %d ORDER BY id DESC LIMIT 12", get_current_user_id()), ARRAY_A);
        $notice = isset($_GET['ark_notice']) ? sanitize_key(wp_unslash($_GET['ark_notice'])) : '';
        $messages = [
            'connected' => ['success', 'GitHub repository connected. Credential is encrypted and remains server-side.'],
            'disconnected' => ['success', 'GitHub connection removed.'],
            'invalid_repo' => ['error', 'Invalid repository owner or name.'],
            'invalid_ref' => ['error', 'Invalid branch or ref.'],
            'invalid_workflow' => ['error', 'Workflow must be a YAML file name.'],
            'invalid_token' => ['error', 'Use a GitHub fine-grained token (github_pat_…).'],
            'crypto_error' => ['error', 'Secure token encryption is unavailable.'],
            'github_check_failed' => ['error', 'Could not verify repository access. Check the token and repository scope.'],
            'workflow_check_failed' => ['error', 'Could not read this workflow. Give the token Actions read permission.'],
            'workflow_disabled' => ['error', 'The selected GitHub Actions workflow is not active.'],
            'not_connected' => ['error', 'Connect GitHub before starting a build.'],
            'dispatch_failed' => ['error', 'GitHub rejected the workflow dispatch. The token needs Actions read/write permission.'],
            'db_error' => ['error', 'Could not create the build record.'],
            'rate_limited' => ['error', 'Please wait two minutes before starting another build.'],
            'build_already_running' => ['error', 'A build is already running for this administrator. Wait for it to finish.'],
        ];
        ?>
        <div class="wrap ark-build-wrap">
            <header class="ark-build-hero"><div><span>ARK APP STUDIO / CLOUD BUILDS</span><h1>Secure Build Center</h1><p>Connect one repository, start a protected build, watch progress and download its artifact.</p></div><div class="ark-build-lock"><span class="dashicons dashicons-shield-alt"></span> Server-side credentials</div></header>
            <?php if (isset($messages[$notice])) : ?><div class="notice notice-<?php echo esc_attr($messages[$notice][0]); ?> is-dismissible"><p><?php echo esc_html($messages[$notice][1]); ?></p></div><?php endif; ?>
            <div class="ark-build-layout">
                <section class="ark-build-card">
                    <div class="ark-build-card-head"><div><span class="ark-build-kicker">01 / PRIVATE CONNECTION</span><h2>GitHub repository</h2><p>Use a fine-grained token restricted to this one repository.</p></div><span class="ark-build-status-dot <?php echo $s['token_cipher'] ? 'is-on' : ''; ?>"></span></div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" autocomplete="off">
                        <input type="hidden" name="action" value="ark_saas_github_connect"><?php wp_nonce_field('ark_saas_github_connect'); ?>
                        <div class="ark-build-fields">
                            <label><span>GitHub owner</span><input name="repo_owner" required value="<?php echo esc_attr($s['owner']); ?>" placeholder="your-github-username"></label>
                            <label><span>Repository</span><input name="repo_name" required value="<?php echo esc_attr($s['repo']); ?>" placeholder="ark-native-commerce-platform"></label>
                            <label><span>Workflow file</span><input name="workflow_file" required value="<?php echo esc_attr($s['workflow']); ?>" placeholder="flutter-release.yml"></label>
                            <label><span>Default branch / ref</span><input name="git_ref" required value="<?php echo esc_attr($s['ref']); ?>" placeholder="main"></label>
                            <label class="is-wide"><span>Fine-grained GitHub token</span><input type="password" name="github_token" required autocomplete="new-password" placeholder="github_pat_••••••••••••"><small>Required permissions for this repository: Actions Read and Write; Contents Read. Never paste a classic token or account password.</small></label>
                        </div>
                        <div class="ark-build-actions"><button class="button button-primary button-hero" type="submit">Verify &amp; connect GitHub</button><span>Token is encrypted with this site's WordPress secret salts.</span></div>
                    </form>
                    <?php if ($s['token_cipher']) : ?>
                    <div class="ark-build-connected"><span class="dashicons dashicons-yes-alt"></span><div><b>Repository connection saved</b><small><?php echo esc_html($s['owner'] . '/' . $s['repo'] . ' · ' . $s['workflow']); ?></small></div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('ark_saas_github_disconnect'); ?><input type="hidden" name="action" value="ark_saas_github_disconnect"><button class="button" type="submit">Disconnect</button></form></div>
                    <?php endif; ?>
                </section>
                <section class="ark-build-card ark-build-start-card">
                    <span class="ark-build-kicker">02 / START BUILD</span><h2>Build your Android app</h2>
                    <p>GitHub Actions performs analysis, tests and release APK packaging. Build status is refreshed from GitHub every few seconds.</p>
                    <?php if ($s['token_cipher']) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('ark_saas_start_build'); ?><input type="hidden" name="action" value="ark_saas_start_build"><label><span>Build from branch / ref</span><input name="git_ref" required value="<?php echo esc_attr($s['ref']); ?>"></label><button class="button button-primary button-hero" type="submit"><span class="dashicons dashicons-controls-play"></span> Start secure APK build</button></form>
                    <?php else : ?><div class="ark-build-disabled"><span class="dashicons dashicons-lock"></span> Connect GitHub to enable builds.</div><?php endif; ?>
                    <small class="ark-build-note">Current workflow produces the GlowHit APK artifact. Tenant-specific branding/package injection requires the next Flutter pipeline milestone.</small>
                </section>
            </div>
            <section class="ark-build-card ark-build-history"><div class="ark-build-card-head"><div><span class="ark-build-kicker">03 / LIVE MONITORING</span><h2>Build history</h2><p>Build records are scoped to the signed-in WordPress administrator.</p></div><span class="ark-build-live-label"><i></i> LIVE STATUS</span></div>
                <?php if (!$builds) : ?><div class="ark-build-empty"><span class="dashicons dashicons-cloud"></span><b>No builds yet</b><p>Connect your private repository and start your first build.</p></div>
                <?php else : foreach ($builds as $b) : ?>
                    <article class="ark-build-row" data-build-id="<?php echo (int) $b['id']; ?>">
                        <div class="ark-build-row-main"><b>Build #<?php echo (int) $b['id']; ?></b><span><?php echo esc_html($b['repo_owner'] . '/' . $b['repo_name'] . ' · ' . $b['git_ref']); ?></span><small><?php echo esc_html($b['started_at']); ?></small></div>
                        <div class="ark-build-progress"><span class="ark-build-state"><?php echo esc_html(ucfirst($b['status'])); ?></span><div class="ark-build-track"><i></i></div><div class="ark-build-steps" aria-live="polite">Waiting for GitHub Actions…</div></div>
                        <div class="ark-build-row-actions"><a class="ark-build-run-link" href="<?php echo esc_url($b['run_url'] ?: '#'); ?>" target="_blank" rel="noopener" <?php echo $b['run_url'] ? '' : 'hidden'; ?>>GitHub run</a><a class="button ark-build-download" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=ark_saas_download_build&build_id=' . (int) $b['id']), 'ark_saas_download_build_' . (int) $b['id'])); ?>" <?php echo ($b['status'] === 'completed' && $b['conclusion'] === 'success' && $b['artifact_id']) ? '' : 'hidden'; ?>>Download APK ZIP</a></div>
                    </article>
                <?php endforeach; endif; ?>
            </section>
            <p class="ark-build-footnote">Security note: use a fine-grained token limited to this repository. GitHub credentials are never returned by the plugin's AJAX endpoints. Disconnect revokes local access; also revoke the token in GitHub when you no longer need it.</p>
        </div>
        <?php
    }
}

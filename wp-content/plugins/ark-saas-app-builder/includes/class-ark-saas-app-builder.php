<?php
if (!defined('ABSPATH')) { exit; }

/**
 * WordPress-side tenant onboarding shell.
 * Build orchestration, billing and licence entitlements belong to the central
 * ARK SaaS control plane. This plugin never stores GitHub credentials.
 */
final class ARK_SaaS_App_Builder {
    private static $instance = null;
    private const OPTION = 'ark_saas_app_builder_v1';

    public static function instance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    public static function activate() {
        $saved = get_option(self::OPTION, []);
        if (!is_array($saved)) $saved = [];
        if (empty($saved['site_instance_id'])) $saved['site_instance_id'] = wp_generate_uuid4();
        if (!isset($saved['schema_version'])) $saved['schema_version'] = 1;
        if (!isset($saved['app_name'])) $saved['app_name'] = get_bloginfo('name');
        if (!isset($saved['store_url'])) $saved['store_url'] = home_url('/');
        update_option(self::OPTION, $saved, false);
    }

    private function __construct() {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_post_ark_saas_save_app', [$this, 'save_app']);
    }

    private function settings() {
        return wp_parse_args(get_option(self::OPTION, []), [
            'schema_version' => 1, 'site_instance_id' => '',
            'app_name' => get_bloginfo('name'), 'package_name' => '',
            'store_url' => home_url('/'), 'icon_attachment_id' => 0,
            'onboarding_complete' => 0,
        ]);
    }

    public function register_menu() {
        add_menu_page(__('ARK App Studio', 'ark-saas-app-builder'), __('ARK App Studio', 'ark-saas-app-builder'),
            'manage_options', 'ark-saas-app-studio', [$this, 'render_page'], 'dashicons-smartphone', 58);
    }

    public function enqueue_assets($hook) {
        if ($hook !== 'toplevel_page_ark-saas-app-studio') return;
        wp_enqueue_media();
        wp_enqueue_style('ark-saas-app-studio', ARK_SAAS_AB_URL . 'assets/admin.css', [], ARK_SAAS_AB_VERSION);
        wp_enqueue_script('ark-saas-app-studio', ARK_SAAS_AB_URL . 'assets/admin.js', ['jquery'], ARK_SAAS_AB_VERSION, true);
        wp_localize_script('ark-saas-app-studio', 'ArkSaaSAppStudio', [
            'chooseTitle' => __('Choose app icon', 'ark-saas-app-builder'),
            'chooseButton' => __('Use this image', 'ark-saas-app-builder'),
        ]);
    }

    public function save_app() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage this app.', 'ark-saas-app-builder'), 403);
        check_admin_referer('ark_saas_save_app');
        $current = $this->settings();
        $app_name = isset($_POST['app_name']) ? sanitize_text_field(wp_unslash($_POST['app_name'])) : '';
        $package = isset($_POST['package_name']) ? strtolower(sanitize_text_field(wp_unslash($_POST['package_name']))) : '';
        $store_url = isset($_POST['store_url']) ? esc_url_raw(wp_unslash($_POST['store_url'])) : '';
        $icon_id = isset($_POST['icon_attachment_id']) ? absint($_POST['icon_attachment_id']) : 0;
        $errors = [];
        if ($app_name === '' || strlen($app_name) > 48) $errors[] = __('App name is required and must be 48 characters or fewer.', 'ark-saas-app-builder');
        if ($package !== '' && !preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2,}$/', $package)) $errors[] = __('Package ID must use reverse-domain format, for example com.yourbrand.shop.', 'ark-saas-app-builder');
        if (!$store_url || !wp_http_validate_url($store_url) || wp_parse_url($store_url, PHP_URL_SCHEME) !== 'https') $errors[] = __('Store URL must be a valid HTTPS URL.', 'ark-saas-app-builder');
        if ($icon_id && !wp_attachment_is_image($icon_id)) $errors[] = __('Select a valid image from the WordPress Media Library.', 'ark-saas-app-builder');
        if ($errors) {
            set_transient('ark_saas_app_errors_' . get_current_user_id(), $errors, 60);
            wp_safe_redirect(admin_url('admin.php?page=ark-saas-app-studio&setup=error')); exit;
        }
        $current['app_name'] = $app_name;
        $current['package_name'] = $package;
        $current['store_url'] = $store_url;
        $current['icon_attachment_id'] = $icon_id;
        $current['onboarding_complete'] = 1;
        update_option(self::OPTION, $current, false);
        wp_safe_redirect(admin_url('admin.php?page=ark-saas-app-studio&saved=1')); exit;
    }

    private function notice() {
        if (isset($_GET['saved']) && sanitize_text_field(wp_unslash($_GET['saved'])) === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('App profile saved on this WordPress site. Connect ARK App Studio to start a cloud build.', 'ark-saas-app-builder') . '</p></div>';
        }
        $errors = get_transient('ark_saas_app_errors_' . get_current_user_id());
        if (is_array($errors) && $errors) {
            delete_transient('ark_saas_app_errors_' . get_current_user_id());
            echo '<div class="notice notice-error"><ul>';
            foreach ($errors as $error) echo '<li>' . esc_html($error) . '</li>';
            echo '</ul></div>';
        }
    }

    public function render_page() {
        if (!current_user_can('manage_options')) return;
        $s = $this->settings();
        $icon = $s['icon_attachment_id'] ? wp_get_attachment_image_url((int) $s['icon_attachment_id'], 'medium') : '';
        $saved = !empty($s['onboarding_complete']);
        ?>
        <div class="wrap ark-saas-wrap">
            <?php $this->notice(); ?>
            <header class="ark-saas-hero">
                <div class="ark-saas-brand">
                    <span class="ark-saas-mark"><span class="dashicons dashicons-smartphone"></span></span>
                    <div><p class="ark-saas-eyebrow"><?php esc_html_e('ARK ECOSYSTEM', 'ark-saas-app-builder'); ?></p>
                    <h1><?php esc_html_e('App Studio', 'ark-saas-app-builder'); ?></h1>
                    <p><?php esc_html_e('Create, customize and build your own native shopping app.', 'ark-saas-app-builder'); ?></p></div>
                </div>
                <span class="ark-saas-status"><i></i><?php esc_html_e('Setup workspace', 'ark-saas-app-builder'); ?></span>
            </header>
            <nav class="ark-saas-steps" aria-label="<?php esc_attr_e('App setup steps', 'ark-saas-app-builder'); ?>">
                <span class="is-current"><b>1</b><?php esc_html_e('App details', 'ark-saas-app-builder'); ?></span>
                <span><b>2</b><?php esc_html_e('Connect account', 'ark-saas-app-builder'); ?></span>
                <span><b>3</b><?php esc_html_e('Choose plan', 'ark-saas-app-builder'); ?></span>
                <span><b>4</b><?php esc_html_e('Build app', 'ark-saas-app-builder'); ?></span>
            </nav>
            <div class="ark-saas-grid">
                <main class="ark-saas-panel">
                    <div class="ark-saas-panel-head"><div><span class="ark-saas-kicker"><?php esc_html_e('STEP 01 / CONFIGURATION', 'ark-saas-app-builder'); ?></span>
                    <h2><?php esc_html_e('Your app identity', 'ark-saas-app-builder'); ?></h2>
                    <p><?php esc_html_e('These details identify your app. You can update them before requesting your first build.', 'ark-saas-app-builder'); ?></p></div><span class="ark-saas-step-number">01</span></div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="ark_saas_save_app"><?php wp_nonce_field('ark_saas_save_app'); ?>
                        <div class="ark-saas-form-grid">
                            <label class="ark-saas-field ark-saas-field-wide"><span><?php esc_html_e('App display name', 'ark-saas-app-builder'); ?></span>
                            <input type="text" name="app_name" maxlength="48" required value="<?php echo esc_attr($s['app_name']); ?>" placeholder="My Shopping App">
                            <small><?php esc_html_e('This name appears below the app icon.', 'ark-saas-app-builder'); ?></small></label>
                            <label class="ark-saas-field"><span><?php esc_html_e('Android package ID', 'ark-saas-app-builder'); ?></span>
                            <input type="text" name="package_name" value="<?php echo esc_attr($s['package_name']); ?>" placeholder="com.yourbrand.shop">
                            <small><?php esc_html_e('Unique reverse-domain ID. Choose carefully before publishing.', 'ark-saas-app-builder'); ?></small></label>
                            <label class="ark-saas-field"><span><?php esc_html_e('WooCommerce store URL', 'ark-saas-app-builder'); ?></span>
                            <input type="url" name="store_url" required value="<?php echo esc_attr($s['store_url']); ?>" placeholder="https://example.com">
                            <small><?php esc_html_e('Use the HTTPS address of this store.', 'ark-saas-app-builder'); ?></small></label>
                        </div>
                        <div class="ark-saas-icon-picker">
                            <div class="ark-saas-icon-preview"><?php if ($icon) : ?><img id="ark-saas-icon-preview" src="<?php echo esc_url($icon); ?>" alt=""><?php else : ?><span id="ark-saas-icon-placeholder" class="dashicons dashicons-format-image"></span><img id="ark-saas-icon-preview" src="" alt="" hidden><?php endif; ?></div>
                            <div class="ark-saas-icon-copy"><strong><?php esc_html_e('App icon', 'ark-saas-app-builder'); ?></strong>
                            <p><?php esc_html_e('Choose a square image from your Media Library. 512 × 512 px or larger is recommended.', 'ark-saas-app-builder'); ?></p>
                            <input type="hidden" id="ark-saas-icon-id" name="icon_attachment_id" value="<?php echo esc_attr((string) $s['icon_attachment_id']); ?>">
                            <button type="button" class="button" id="ark-saas-choose-icon"><?php esc_html_e('Choose image', 'ark-saas-app-builder'); ?></button>
                            <button type="button" class="button button-link-delete" id="ark-saas-clear-icon"><?php esc_html_e('Remove', 'ark-saas-app-builder'); ?></button></div>
                        </div>
                        <div class="ark-saas-form-footer"><span><?php esc_html_e('Settings stay on this WordPress site until you connect your ARK account.', 'ark-saas-app-builder'); ?></span>
                        <button type="submit" class="button button-primary button-hero"><?php esc_html_e('Save app details', 'ark-saas-app-builder'); ?></button></div>
                    </form>
                </main>
                <aside class="ark-saas-side">
                    <section class="ark-saas-plan-card"><span class="ark-saas-kicker"><?php esc_html_e('YOUR WORKSPACE', 'ark-saas-app-builder'); ?></span>
                    <h3><?php echo $saved ? esc_html($s['app_name']) : esc_html__('New app workspace', 'ark-saas-app-builder'); ?></h3>
                    <p><?php esc_html_e('One WordPress store connects to its own tenant app. Customer apps, builds, plans and licences are isolated in the ARK SaaS control plane.', 'ark-saas-app-builder'); ?></p>
                    <div class="ark-saas-plan-line"><span><?php esc_html_e('App profile', 'ark-saas-app-builder'); ?></span><b><?php echo $saved ? esc_html__('Saved', 'ark-saas-app-builder') : esc_html__('Not saved', 'ark-saas-app-builder'); ?></b></div>
                    <div class="ark-saas-plan-line"><span><?php esc_html_e('Cloud account', 'ark-saas-app-builder'); ?></span><b class="is-pending"><?php esc_html_e('Not connected', 'ark-saas-app-builder'); ?></b></div>
                    <div class="ark-saas-plan-line"><span><?php esc_html_e('Build status', 'ark-saas-app-builder'); ?></span><b class="is-pending"><?php esc_html_e('Not started', 'ark-saas-app-builder'); ?></b></div></section>
                    <section class="ark-saas-info-card"><span class="dashicons dashicons-shield-alt"></span>
                    <h3><?php esc_html_e('Secure by design', 'ark-saas-app-builder'); ?></h3>
                    <p><?php esc_html_e('GitHub credentials, payment secrets and signing keys will never be placed in this plugin’s browser UI. Builds and licence checks will be handled by the central service.', 'ark-saas-app-builder'); ?></p></section>
                </aside>
            </div>
            <footer class="ark-saas-footer"><?php esc_html_e('ARK App Studio', 'ark-saas-app-builder'); ?> <span>v<?php echo esc_html(ARK_SAAS_AB_VERSION); ?></span> · <?php esc_html_e('WordPress onboarding foundation', 'ark-saas-app-builder'); ?></footer>
        </div>
        <?php
    }
}

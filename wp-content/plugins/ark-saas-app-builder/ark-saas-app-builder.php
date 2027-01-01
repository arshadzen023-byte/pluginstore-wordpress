<?php
/**
 * Plugin Name: ARK SaaS App Builder
 * Description: Tenant-ready WordPress onboarding for creating a dedicated native Android commerce app through ARK App Studio.
 * Version: 0.2.0
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Text Domain: ark-saas-app-builder
 */
if (!defined('ABSPATH')) { exit; }
define('ARK_SAAS_AB_VERSION', '0.2.0');
define('ARK_SAAS_AB_FILE', __FILE__);
define('ARK_SAAS_AB_DIR', plugin_dir_path(__FILE__));
define('ARK_SAAS_AB_URL', plugin_dir_url(__FILE__));
require_once ARK_SAAS_AB_DIR . 'includes/class-ark-saas-app-builder.php';
require_once ARK_SAAS_AB_DIR . 'includes/class-ark-saas-github-builds.php';
register_activation_hook(__FILE__, function () {
    ARK_SaaS_App_Builder::activate();
    ARK_SaaS_GitHub_Builds::activate();
});
add_action('plugins_loaded', ['ARK_SaaS_App_Builder', 'instance']);
add_action('plugins_loaded', ['ARK_SaaS_GitHub_Builds', 'instance']);

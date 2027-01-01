<?php
/**
 * ARK App Designer component catalog and publish/read-back contract checks.
 *
 * These are static regression checks: CI validates the server-side allow-list,
 * role preservation and sanitizer rules without requiring a live WordPress DB.
 */
$root = dirname(__DIR__);
$php = file_get_contents($root . '/ark-app-designer.php');
$checks = [
    'SQL Banner view fraction supports the Flutter minimum of forty percent' =>
        strpos($php, "'card_width' => min(1.00, max(0.40, (float) (\$settings['card_width'] ?? \$defaults['card_width'])))") !== false,
    'Legacy Banner migration preserves fade transition and autoplay interval' =>
        strpos($php, "'transition' => in_array((\$section['transition'] ?? (!empty(\$section['fade']) ? 'fade' : 'slide'))") !== false &&
        strpos($php, "'interval_ms' => \$section['interval_ms'] ?? 3500") !== false,
    'Legacy Banner migration persists view fraction, controls and pause behavior' =>
        strpos($php, "'card_width' => \$section['card_width'] ?? \$section['view_fraction'] ?? 0.92") !== false &&
        strpos($php, "'show_arrows' => \$section['show_arrows'] ?? \$section['arrows'] ?? false") !== false &&
        strpos($php, "'pause_on_interaction' => !array_key_exists('pause_on_interaction', \$section)") !== false,

    'current Publish sanitizer and legacy migration both preserve Banner Style settings' =>
        substr_count($php, "'transition' => in_array((\$section['transition'] ?? (!empty(\$section['fade']) ? 'fade' : 'slide'))") >= 2 &&
        substr_count($php, "'pause_on_interaction' => !array_key_exists('pause_on_interaction', \$section)") >= 2,
    'Order Confirmation defaults are part of the published configuration' =>
        strpos($php, "'order_confirmation' => [") !== false &&
        strpos($php, "'animation_tenant_id' => self::ensure_owner_uuid()") !== false,
    'Order Confirmation sanitizer validates animation design and preserves visibility keys' =>
        strpos($php, "['premium','celebration','minimal','custom']") !== false &&
        strpos($php, "['lottie','image']") !== false &&
        strpos($php, "'animation_height'] = min(360, max(90") !== false &&
        strpos($php, "foreach (['show_title','show_description','show_order_id'") !== false,
    'Order Confirmation custom theme colors are sanitized' =>
        strpos($php, "foreach (['background_color','surface_color','primary_color','accent_color','text_color','muted_color']") !== false,
    'plugin source is readable' => is_string($php) && strlen($php) > 50000,
    'Flutter-selected designer role is preserved before storage type normalization' =>
        strpos($php, "\$section['designer_component_type'] ?? \$type") !== false &&
        strpos($php, "\$item['designer_component_type'] = \$designer_component_type") !== false,
    'all four Banner layout roles remain allow-listed' =>
        strpos($php, "'banner_grid' => ['label' => 'Banner Grid'") !== false &&
        strpos($php, "'banner_list' => ['label' => 'Banner List'") !== false &&
        strpos($php, "'banner_scroll' => ['label' => 'Banner Scroll'") !== false &&
        strpos($php, "'banner_slider' => ['label' => 'Banner Slider'") !== false,
    'all five Category layout roles remain allow-listed' =>
        strpos($php, "'category_list' => ['label' => 'Category List'") !== false &&
        strpos($php, "'category_grid' => ['label' => 'Category Grid'") !== false &&
        strpos($php, "'category_list_tile' => ['label' => 'Category List Tile'") !== false &&
        strpos($php, "'category_slider' => ['label' => 'Category Slider'") !== false &&
        strpos($php, "'category_scroll' => ['label' => 'Category Scroll'") !== false,
    'Product collection and native roles are all catalogued' =>
        strpos($php, "'product_grid' => ['label' => 'Product Grid'") !== false &&
        strpos($php, "'product_carousel' => ['label' => 'Product Slider'") !== false &&
        strpos($php, "'product_list' => ['label' => 'Product List'") !== false &&
        strpos($php, "'product_scroll' => ['label' => 'Product Scroll'") !== false &&
        strpos($php, "'product_gallery' => ['label' => 'Product gallery'") !== false &&
        strpos($php, "'product_details' => ['label' => 'Product details'") !== false &&
        strpos($php, "'product_description' => ['label' => 'Description'") !== false &&
        strpos($php, "'product_attributes' => ['label' => 'Product attributes'") !== false,
    'product specs legacy role remains available' =>
        strpos($php, "'product_specs' => ['label' => 'Specifications'") !== false,
    'section width and product card width remain separate' =>
        strpos($php, "\$section['card_width'] ?? \$section['view_fraction'] ?? 0.46") !== false &&
        strpos($php, "min(0.82, max(0.32") !== false,
    'Product source filters include category tag new arrival best selling wishlist and sale' =>
        strpos($php, "['latest','new_arrival','featured','sale','category','tag','top_rated','best_selling','wishlist','recent']") !== false &&
        strpos($php, "\$item['tag_id'] = absint(\$section['tag_id'] ?? 0)") !== false,
    'Five-percent edge-to-edge Width is not raised during publish sanitization' =>
        strpos($php, "'width_pct' => [5, 100]") !== false,
    'Category parent and Show All state are independent and default OFF' =>
        strpos($php, "\$parent_category_id = absint(\$section['parent_category_id'] ?? \$section['category_id'] ?? 0)") !== false &&
        strpos($php, "\$show_all_categories = array_key_exists('show_all_categories', \$section)") !== false &&
        strpos($php, "\$item['category_id'] = \$show_all_categories") !== false &&
        strpos($php, "\$item['show_all_categories'] = \$show_all_categories") !== false,
    'Flutter layout aliases normalize to bounded canonical dimensions' =>
        strpos($php, "'max_width_px' => ['max_width_px', 'max_cross_axis_extent', 'max_width']") !== false &&
        strpos($php, "'cross_axis_count' => ['cross_axis_count', 'columns']") !== false &&
        strpos($php, "'cross_aspect_ratio' => ['cross_aspect_ratio', 'card_aspect_ratio']") !== false &&
        strpos($php, "'fixed_grid_view_count' => ['fixed_grid_view_count', 'limit']") !== false &&
        strpos($php, "\$item['horizontal'] = array_key_exists('horizontal', \$section)") !== false,
    'Product collection toggles preserve explicit false values' =>
        strpos($php, "'show_product_image','show_product_title','show_product_price'") !== false &&
        strpos($php, "'show_product_discount','show_discount','show_wishlist'") !== false &&
        strpos($php, "'show_share','show_add_to_cart'") !== false &&
        strpos($php, "!array_key_exists(\$visibility_key, \$section)") !== false,
    'native Product Details toggles have their own sanitizer' =>
        strpos($php, "if (\$type === 'product_details' || \$designer_component_type === 'product_details')") !== false &&
        strpos($php, "'show_add_to_cart','show_buy_now'") !== false,
    'native Product Attributes toggles have their own sanitizer' =>
        strpos($php, "if (\$type === 'product_attributes' || \$type === 'product_specs'") !== false &&
        strpos($php, "'show_sku','show_weight','show_vendor','show_category'") !== false &&
        strpos($php, "'show_gst','show_stock','show_attributes'") !== false,
    'Product Gallery sanitizer works from the stable designer role too' =>
        strpos($php, "if (\$type === 'product_gallery' || \$designer_component_type === 'product_gallery')") !== false,
    'Product Description sanitizer works from the stable designer role too' =>
        strpos($php, "if (\$type === 'product_description' || \$designer_component_type === 'product_description')") !== false,
    'custom page background and per-page controls are sanitized and retained' =>
        strpos($php, "$" . "page['background_color'] = sanitize_hex_color") !== false &&
        strpos($php, "$" . "page['app_bar']['enabled'] = !array_key_exists('enabled'") !== false &&
        strpos($php, "$" . "page['floating_actions']['enabled'] = (bool)") !== false &&
        strpos($php, "$" . "page['navigation_bar']['visible'] = !array_key_exists('visible'") !== false,
    'custom pages preserve title description theme app bar actions backgrounds and order' =>
        strpos($php, "$" . "page['description'] = sanitize_textarea_field") !== false &&
        strpos($php, "$" . "page['background_video_url'] = $" . "this->clean_url") !== false &&
        strpos($php, "$" . "page['app_bar'] = is_array") !== false &&
        strpos($php, "$" . "page['floating_actions'] = is_array") !== false &&
        strpos($php, "$" . "page['position_index'] = min(999999") !== false,
    'each WordPress installation owns a persistent Designer UUID for tenant separation' =>
        strpos($php, "const OWNER_UUID = 'ark_app_designer_owner_uuid'") !== false &&
        strpos($php, "public static function ensure_owner_uuid()") !== false &&
        strpos($php, 'update_option(self::OWNER_UUID, $owner_uuid, false)') !== false,
    'custom page editor exposes edit duplicate delete and reorder actions' =>
        strpos(file_get_contents($root . '/assets/admin.js'), 'function renameCustomPage') !== false &&
        strpos(file_get_contents($root . '/assets/admin.js'), 'function duplicateCustomPage') !== false &&
        strpos(file_get_contents($root . '/assets/admin.js'), 'function deleteCustomPage') !== false &&
        strpos(file_get_contents($root . '/assets/admin.js'), 'function moveCustomPage') !== false,
    'Publish endpoint returns the sanitized configuration for app read-back' =>
        strpos($php, "'published_config' => \$clean") !== false &&
        strpos($php, "'config' => \$clean") !== false,
];

$failed = [];
foreach ($checks as $label => $passed) {
    if (!$passed) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, "Component publish contract checks failed: " . implode('; ', $failed) . PHP_EOL);
    exit(1);
}
echo "ARK Designer component publish contract checks passed (" . count($checks) . ")." . PHP_EOL;

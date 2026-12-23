<?php
/**
 * Static regression checks for the authenticated tenant-scoped Lottie upload.
 */
$root = dirname(__DIR__);
$php = file_get_contents($root . '/ark-native-api-bridge.php');
$checks = [
    'Lottie upload route is registered' =>
        strpos($php, 'register_rest_route(self::NS, \'/designer/order-animation\'') !== false,
    'Lottie upload route requires administrator authorization' =>
        strpos($php, "'callback' => [\$this, 'designer_order_animation_upload']") !== false &&
        strpos($php, "'permission_callback' => [\$this, 'authorize_admin']") !== false,
    'Upload requires the WordPress upload capability' =>
        strpos($php, "current_user_can('upload_files')") !== false,
    'Upload enforces the two megabyte size limit' =>
        strpos($php, '2 * MB_IN_BYTES') !== false,
    'Upload validates JSON and Lottie layers before storage' =>
        strpos($php, 'json_decode($contents, true)') !== false &&
        strpos($php, '!is_array($animation[\'layers\'])') !== false &&
        strpos($php, 'empty($animation[\'v\'])') !== false,
    'Animation files are isolated under the Designer tenant UUID' =>
        strpos($php, "ark-order-animations/' . \$tenant_uuid") !== false &&
        strpos($php, "'tenant_id' => \$tenant_uuid") !== false,
    'Upload response returns the native app animation URL' =>
        strpos($php, "'animation_url' => esc_url_raw(\$animation_url)") !== false,
];
$failed = [];
foreach ($checks as $label => $passed) {
    if (!$passed) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, "Order animation upload contract checks failed: " . implode('; ', $failed) . PHP_EOL);
    exit(1);
}
echo "Order animation upload contract checks passed (" . count($checks) . ")." . PHP_EOL;

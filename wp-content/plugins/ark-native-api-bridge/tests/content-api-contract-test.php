<?php
// Static contract checks for the unified WordPress content API.
$source = file_get_contents(dirname(__DIR__) . '/ark-native-api-bridge.php');
$posts_call = 'query_public_content(' . '$request' . ', ' . "'post'" . ')';
$pages_call = 'query_public_content(' . '$request' . ', ' . "'page'" . ')';
$checks = [
    'published posts endpoint is registered' => strpos($source, "'/content/posts'") !== false && strpos($source, $posts_call) !== false,
    'published pages endpoint is registered' => strpos($source, "'/content/pages'") !== false && strpos($source, $pages_call) !== false,
    'media library endpoint is administrator-only' => strpos($source, "'/content/media'") !== false && strpos($source, "authorize_admin") !== false,
    'content queries exclude drafts' => strpos($source, "'post_status' => 'publish'") !== false,
    'pagination is bounded to 100 records' => strpos($source, '$per_page = min(100, $per_page)') !== false,
    'media response exposes attachment identity and URLs' => strpos($source, "'source_url' => esc_url_raw($url)") !== false && strpos($source, "'mime_type' =>") !== false,
];
$failed = [];
foreach ($checks as $label => $passed) {
    if (!$passed) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, "Content API contract failures:\n - " . implode("\n - ", $failed) . PHP_EOL);
    exit(1);
}
echo 'WordPress content API contract checks passed: ' . count($checks) . PHP_EOL;

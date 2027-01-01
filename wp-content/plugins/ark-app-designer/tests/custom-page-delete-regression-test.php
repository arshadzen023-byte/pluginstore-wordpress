<?php
/**
 * Regression guard for deleting custom pages from an explicit Designer publish.
 * The baseline merge must preserve omitted plugin settings without resurrecting
 * a custom page that the current request intentionally removed.
 */
$source = file_get_contents(__DIR__ . '/../ark-app-designer.php');
$checks = [
    'explicit submitted pages map is captured before the baseline merge' =>
        strpos($source, "$" . "submitted_pages = (array_key_exists('pages', $" . "raw)") !== false,
    'submitted custom page keys define authoritative membership' =>
        strpos($source, "$" . "submitted_custom_page_keys = $" . "submitted_pages === null ? null") !== false,
    'custom pages omitted from an explicit request are removed after baseline merge' =>
        strpos($source, "!in_array($" . "existing_page_key, $" . "submitted_custom_page_keys, true)") !== false &&
        strpos($source, "unset($" . "raw['pages'][$" . "existing_page_key])") !== false,
    'custom page sanitizer still preserves retained page metadata' =>
        strpos($source, "$" . "page['title'] = sanitize_text_field") !== false &&
        strpos($source, "$" . "page['description'] = sanitize_textarea_field") !== false,
];
$failed = [];
foreach ($checks as $label => $passed) {
    if (!$passed) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, 'Custom-page delete regression checks failed: ' . implode('; ', $failed) . PHP_EOL);
    exit(1);
}
echo 'Custom-page delete regression checks passed (' . count($checks) . ').' . PHP_EOL;

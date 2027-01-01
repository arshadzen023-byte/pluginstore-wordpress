<?php
/**
 * Regression guard for the WordPress Media Library -> SQL Banner -> Flutter
 * video contract. These checks intentionally require explicit media metadata
 * at each boundary so video uploads cannot be silently treated as images.
 */
$source = file_get_contents(__DIR__ . '/../ark-app-designer.php');
$checks = [
    'Media Library returns both image and video attachment MIME groups' =>
        strpos($source, "'post_mime_type' => ['image','video']") !== false,
    'Video media library items have no fake image thumbnail and preserve MIME type' =>
        strpos($source, '$is_video = strpos(strtolower($mime_type), \'video/\') === 0;') !== false &&
        strpos($source, "'thumbnail_url' => $" . "thumbnail !== '' ? esc_url_raw($" . "thumbnail) : ''") !== false &&
        strpos($source, "'type' => $" . "is_video ? 'video' : 'image'") !== false,
    'SQL slider schema stores media type and MIME without replacing existing image URL column' =>
        strpos($source, 'media_type varchar(12) NOT NULL DEFAULT \'image\'') !== false &&
        strpos($source, 'mime_type varchar(100) NOT NULL DEFAULT \'\'') !== false &&
        strpos($source, 'image_url text NOT NULL') !== false,
    'Existing SQL installs receive the media metadata schema upgrade' =>
        strpos($source, "ark_app_designer_live_slider_schema', 3") !== false,
    'One media resolver validates video_url MIME and video file extensions' =>
        strpos($source, 'private function resolve_live_slider_media($slide)') !== false &&
        strpos($source, "$" . "slide['video_url']") !== false &&
        strpos($source, "strpos(strtolower($" . "mime_type), 'video/')") !== false,
    'Video slides are validated before existing SQL rows are replaced' =>
        strpos($source, 'if (!$this->resolve_live_slider_media($slide))') !== false &&
        strpos($source, 'Existing saved media were kept.') !== false,
    'SQL writes media type and MIME and reads video_url back to the native app' =>
        strpos($source, "'media_type' => $" . "media['media_type']") !== false &&
        strpos($source, "'mime_type' => $" . "media['mime_type']") !== false &&
        strpos($source, "'video_url' => $" . "media_type === 'video' ? $" . "media_url : ''") !== false,
    'Legacy Children migration preserves video URL and media type' =>
        strpos($source, "'video_url' => $" . "is_video ?") !== false &&
        strpos($source, "'media_type' => $" . "is_video ? 'video' : 'image'") !== false,
];
$failed = [];
foreach ($checks as $label => $passed) {
    if (!$passed) $failed[] = $label;
}
if ($failed) {
    fwrite(STDERR, 'Banner video media regression checks failed: ' . implode('; ', $failed) . PHP_EOL);
    exit(1);
}
echo 'Banner video media regression checks passed (' . count($checks) . ').' . PHP_EOL;

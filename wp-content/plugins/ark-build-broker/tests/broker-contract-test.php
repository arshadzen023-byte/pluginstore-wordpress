<?php
/**
 * Static security contract checks for the central broker integration.
 * Run with: php tests/broker-contract-test.php
 */
$root = dirname(__DIR__);
$broker = file_get_contents($root . '/ark-build-broker.php');
$builder_path = dirname($root) . '/ark-native-app-builder/includes/class-ark-nab.php';
$builder = file_get_contents($builder_path);
$designer_path = dirname($root) . '/ark-app-designer/ark-app-designer.php';
$designer = file_get_contents($designer_path);

$checks = [
    'broker credential is server-configured' => strpos($broker, 'ARK_BUILD_BROKER_GITHUB_TOKEN') !== false,
    'broker accepts existing platform ARK SaaS constants' => strpos($broker, 'ARK_SAAS_GITHUB_TOKEN') !== false && strpos($broker, 'ARK_SAAS_GITHUB_OWNER') !== false && strpos($broker, 'ARK_SAAS_GITHUB_REPO') !== false && strpos($broker, 'ARK_SAAS_GITHUB_WORKFLOW') !== false && strpos($broker, 'ARK_SAAS_GITHUB_REF') !== false,
    'broker uses configured workflow ref for dispatch and lookup' => strpos($broker, "'ref' => \$this->github_ref()") !== false && strpos($broker, "branch=' . rawurlencode(\$this->github_ref())") !== false,
    'broker dispatches workflow server-side' => strpos($broker, 'actions/workflows') !== false,
    'broker authenticates tenant HMAC' => strpos($broker, 'X-ARK-Signature') !== false || strpos($broker, 'x-ark-signature') !== false,
    'broker derives tenant signing key without platform-specific WordPress salts' => strpos($broker, 'hash(\'sha256\', $secret)') !== false && strpos($broker, 'hash_hmac(\'sha256\', $secret, wp_salt(\'auth\'))') === false,
    'customer derives the same salt-independent tenant signing key' => strpos($builder, 'hash(\'sha256\', $o[\'broker_secret\'])') !== false && strpos($builder, 'hash_hmac(\'sha256\', $o[\'broker_secret\'], wp_salt(\'auth\'))') === false,
    'broker signature binds method and route' => strpos($broker, '$request->get_route()') !== false && strpos($broker, '$request->get_method()') !== false,
    'broker rejects replayed nonces' => strpos($broker, '$this->nonces') !== false && strpos($broker, 'ark_broker_replay') !== false,
    'broker checks registered store and designer owner' => strpos($broker, 'hash_equals($tenant->designer_id, $designer_id)') !== false,
    'broker persists initiating user identity' => strpos($broker, 'initiating_user_id') !== false,
    'artifact download requires successful build' => strpos($broker, '$row->status !== \'success\'') !== false,
    'broker validates customer asset origins' => strpos($broker, 'valid_store_asset_url') !== false,
    'broker download is tenant authenticated' => strpos($broker, "'/download/(?P<build_id>") !== false && strpos($broker, 'initiating_user_id') !== false,
    'builder sends broker requests, not GitHub credentials' => strpos($builder, 'broker_secret') !== false && strpos($builder, "'github_token' =>") === false && strpos($builder, 'api.github.com') === false,
    'builder enforces tenant and initiating user ownership' => strpos($builder, 'WHERE tenant_id = %s AND user_id = %d') !== false,
    'builder exposes authenticated APK download action' => strpos($builder, 'admin_post_ark_nab_download') !== false && strpos($builder, 'check_admin_referer(\'ark_nab_download_') !== false,
    'designer exposes stable owner UUID' => strpos($designer, 'ark_app_designer_owner_uuid') !== false && strpos($designer, 'ensure_owner_uuid') !== false,
];

$failed = [];
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ' - ' . $name . PHP_EOL;
    if (!$passed) $failed[] = $name;
}
if ($failed) {
    fwrite(STDERR, count($failed) . " broker contract check(s) failed." . PHP_EOL);
    exit(1);
}
echo 'All ARK Central Build Broker contract checks passed.' . PHP_EOL;

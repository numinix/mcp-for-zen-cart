<?php
/**
 * zctest custom test (remote_php, after_upgrade): verify the cross-key
 * selected upgrade path preserved state: either a cross-key NuminixMcp 1.x migration or a same-key ZenCartMcp upgrade.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
if ($db->connect_error) {
    fwrite(STDERR, "database connection failed\n");
    exit(1);
}
$table = static fn (string $name): string => DB_PREFIX . $name;
$fail = static function (string $message): void {
    fwrite(STDERR, $message . "\n");
    exit(1);
};
$one = static function (string $sql) use ($db) {
    $result = $db->query($sql);
    return $result ? $result->fetch_assoc() : null;
};

$versionDirs = glob($root . '/zc_plugins/ZenCartMcp/v*', GLOB_ONLYDIR) ?: [];
if (count($versionDirs) !== 1) {
    $fail('expected exactly one deployed ZenCartMcp version directory');
}
$candidateVersion = basename((string) $versionDirs[0]);
$new = $one("SELECT status, version FROM {$table('plugin_control')} WHERE unique_key = 'ZenCartMcp'");
if ((int) ($new['status'] ?? 0) !== 1 || (string) ($new['version'] ?? '') !== $candidateVersion) {
    $fail('the candidate ZenCartMcp version is not active after upgrade');
}

$mode = is_file($root . '/zctest_mcp_upgrade_mode.txt') ? trim((string) file_get_contents($root . '/zctest_mcp_upgrade_mode.txt')) : '';
if ($mode === 'same_key_upgrade') {
    foreach ([
        'ZEN_CART_MCP_PUBLIC_ENABLED' => 'true',
        'ZEN_CART_MCP_RATE_LIMIT_RPM' => '88',
    ] as $key => $expected) {
        $row = $one("SELECT configuration_value FROM {$table('configuration')} WHERE configuration_key = '{$key}'");
        if ((string) ($row['configuration_value'] ?? '') !== $expected) {
            $fail("same-key configuration {$key} did not survive the upgrade");
        }
    }
    $sameKeyToken = 'zen_cart_mcp_' . str_repeat('B', 26);
    $sameKeyHash = hash('sha256', $sameKeyToken);
    $sameKeyPrefix = substr($sameKeyToken, 0, 19);
    $token = $one("SELECT token_prefix, scope, label, revoked_at FROM {$table('zen_cart_mcp_tokens')} WHERE token_hash = '{$sameKeyHash}'");
    if (!$token || (string) $token['token_prefix'] !== $sameKeyPrefix || (string) $token['scope'] !== 'operator' || (string) $token['label'] !== 'zctest same-key token' || !empty($token['revoked_at'])) {
        $fail('the same-key bearer token did not survive the upgrade');
    }
    if (!$one("SELECT audit_id FROM {$table('zen_cart_mcp_audit')} WHERE result_summary = 'zctest same-key audit row'")) {
        $fail('the same-key audit row did not survive the upgrade');
    }
    foreach (['zen_cart_mcp.php', 'numinix_mcp.php'] as $endpointFile) {
        $content = is_file($root . '/' . $endpointFile) ? (string) file_get_contents($root . '/' . $endpointFile) : '';
        if (!str_contains($content, 'ZenCartMcp\McpHttpHandler')) {
            $fail("{$endpointFile} was not refreshed by the same-key upgrade");
        }
    }
    if (!is_file($root . '/includes/extra_configures/zen_cart_mcp_status.php')) {
        $fail('the copied core-status API is missing after the same-key upgrade');
    }
    echo "PASS: same-key ZenCartMcp upgrade completed; legacy migration assertions are not applicable
";
    exit(0);
}
if ($mode !== 'cross_key_migration') {
    $fail('the migration seed did not record the upgrade mode');
}

$legacy = $one("SELECT status, version FROM {$table('plugin_control')} WHERE unique_key = 'NuminixMcp'");
if ((int) ($legacy['status'] ?? 1) === 1) {
    $fail('legacy NuminixMcp is still active after migration');
}

foreach ([
    'ZEN_CART_MCP_PUBLIC_ENABLED' => 'true',
    'ZEN_CART_MCP_RATE_LIMIT_RPM' => '77',
    'ZEN_CART_MCP_PRICING_CHANGE_THRESHOLD' => '42',
] as $key => $expected) {
    $row = $one("SELECT configuration_value FROM {$table('configuration')} WHERE configuration_key = '{$key}'");
    if ((string) ($row['configuration_value'] ?? '') !== $expected) {
        $fail("configuration {$key} did not migrate; got " . var_export($row['configuration_value'] ?? null, true));
    }
}
$legacyConfig = $one("SELECT configuration_value FROM {$table('configuration')} WHERE configuration_key = 'NUMINIX_MCP_RATE_LIMIT_RPM'");
if ((string) ($legacyConfig['configuration_value'] ?? '') !== '77') {
    $fail('legacy configuration rows were not retained for rollback verification');
}

$legacyToken = 'numinix_mcp_' . str_repeat('A', 26);
$legacyHash = hash('sha256', $legacyToken);
$token = $one("SELECT token_prefix, scope, label, revoked_at FROM {$table('zen_cart_mcp_tokens')} WHERE token_hash = '{$legacyHash}'");
if (!$token || (string) $token['scope'] !== 'operator' || (string) $token['label'] !== 'zctest migration token' || !empty($token['revoked_at'])) {
    $fail('the legacy bearer token hash did not migrate into zen_cart_mcp_tokens');
}
if ((string) $token['token_prefix'] !== substr($legacyToken, 0, 19)) {
    $fail('the migrated token prefix changed');
}
if (!is_file($root . '/zctest_legacy_token.txt') || trim((string) file_get_contents($root . '/zctest_legacy_token.txt')) !== $legacyToken) {
    $fail('the migration test token file is missing or changed');
}

$audit = $one("SELECT result_summary FROM {$table('zen_cart_mcp_audit')} WHERE result_summary = 'zctest migration audit row'");
if (!$audit) {
    $fail('the audit row did not migrate');
}
$topic = $one("SELECT title, status FROM {$table('zen_cart_mcp_topics')} WHERE topic_id = 'zctest-migration'");
if ((string) ($topic['title'] ?? '') !== 'zctest migration topic' || (string) ($topic['status'] ?? '') !== 'active') {
    $fail('the topic row did not migrate');
}
$request = $one("SELECT customer_summary, admin_notes FROM {$table('zen_cart_mcp_cs_requests')} WHERE request_type = 'zctest_migration'");
if ((string) ($request['customer_summary'] ?? '') !== 'zctest migration request' || (string) ($request['admin_notes'] ?? '') !== 'private note') {
    $fail('the customer-service request row did not migrate');
}

$improvement = $one("SELECT title, claim, status FROM {$table('zen_cart_mcp_improvement_drafts')} WHERE title = 'zctest migration improvement'");
if ((string) ($improvement['claim'] ?? '') !== 'zctest migration claim' || (string) ($improvement['status'] ?? '') !== 'pending') {
    $fail('the improvement draft row did not migrate');
}
$job = $one("SELECT status, proposal_count FROM {$table('zen_cart_mcp_improvement_jobs')} WHERE chat_id = 920001");
if ((string) ($job['status'] ?? '') !== 'done' || (int) ($job['proposal_count'] ?? 0) !== 1) {
    $fail('the improvement job row did not migrate');
}

// Rollback data is deliberately copied rather than moved in the v2.x migration.
$legacyTokenRow = $one("SELECT token_hash FROM {$table('numinix_mcp_tokens')} WHERE token_hash = '{$legacyHash}'");
if (!$legacyTokenRow) {
    $fail('legacy token table data was moved/deleted instead of copied');
}

foreach (['zenCartMcpSettings', 'zenCartMcpAudit', 'zenCartMcpUpdates', 'zenCartMcpCsRequests', 'zenCartMcpTopics', 'zenCartMcpImprovements'] as $page) {
    if (!$one("SELECT page_key FROM {$table('admin_pages')} WHERE page_key = '{$page}'")) {
        $fail("renamed admin page {$page} is missing");
    }
}
foreach (['numinixMcpSettings', 'numinixMcpAudit', 'numinixMcpUpdates', 'numinixMcpCsRequests', 'numinixMcpTopics', 'numinixMcpImprovements', 'numinixMcpKbFacts'] as $page) {
    if ($one("SELECT page_key FROM {$table('admin_pages')} WHERE page_key = '{$page}'")) {
        $fail("legacy admin page {$page} still exists");
    }
}

foreach (['zenCartMcpSettings', 'zenCartMcpAudit', 'zenCartMcpImprovements'] as $page) {
    if (!$one("SELECT profile_id FROM {$table('admin_pages_to_profiles')} WHERE profile_id = 901 AND page_key = '{$page}'")) {
        $fail("admin profile grant {$page} did not migrate for profile 901");
    }
}
$duplicate = $one("SELECT COUNT(*) AS count_rows FROM {$table('admin_pages_to_profiles')} WHERE profile_id = 902 AND page_key = 'zenCartMcpSettings'");
if ((int) ($duplicate['count_rows'] ?? 0) !== 1) {
    $fail('a pre-existing new-key admin profile grant was duplicated or removed');
}
foreach (['numinixMcpSettings', 'numinixMcpAudit', 'numinixMcpKbFacts'] as $page) {
    if ($one("SELECT profile_id FROM {$table('admin_pages_to_profiles')} WHERE profile_id IN (901, 902) AND page_key = '{$page}'")) {
        $fail("legacy admin profile grant {$page} still exists");
    }
}

foreach (['zen_cart_mcp.php', 'numinix_mcp.php'] as $endpointFile) {
    $content = is_file($root . '/' . $endpointFile) ? (string) file_get_contents($root . '/' . $endpointFile) : '';
    if (!str_contains($content, 'ZenCartMcp\\McpHttpHandler')) {
        $fail("{$endpointFile} was not replaced by the v2 endpoint shim");
    }
}
if (!is_file($root . '/includes/extra_configures/zen_cart_mcp_status.php')) {
    $fail('the copied core-status API is missing');
}

if (!defined('DIR_FS_CATALOG')) {
    define('DIR_FS_CATALOG', $root . '/');
}
require_once $root . '/zc_plugins/ZenCartMcp/' . $candidateVersion . '/catalog/includes/library/ZenCartMcp/Services/TopicStoreService.php';
$topicStore = new ZenCartMcp\Services\TopicStoreService();
$loadedTopic = $topicStore->loadPhpTopic('zctest-file-topic');
if ((string) ($loadedTopic['title'] ?? '') !== 'zctest primary topic file') {
    $fail('the primary zen_cart_mcp topic file did not win over the legacy fallback');
}
$phpTopicMeta = [];
foreach ($topicStore->listPhpTopicMeta() as $meta) {
    $phpTopicMeta[(string) $meta['id']] = (string) $meta['title'];
}
if (($phpTopicMeta['zctest-file-topic'] ?? '') !== 'zctest primary topic file') {
    $fail('topic metadata was overwritten by the legacy fallback');
}
if (($phpTopicMeta['zctest-legacy-only'] ?? '') !== 'zctest legacy only topic') {
    $fail('a legacy-only topic file is missing from fallback metadata');
}
if (($phpTopicMeta['123'] ?? '') !== 'zctest numeric topic file') {
    $fail('a numeric topic filename is missing from fallback metadata');
}

require_once $root . '/zc_plugins/ZenCartMcp/' . $candidateVersion . '/catalog/includes/library/ZenCartMcp/Services/ShippingUpgradeService.php';
class ZctestMigrationCart
{
    public array $calls = [];
    public function add_cart($id, $qty, $attrs = [], $notify = true): void
    {
        $this->calls[] = [$id, $qty, $attrs, $notify];
    }
}
$_SESSION['cart'] = new ZctestMigrationCart();
$_SESSION['numinix_mcp_saved_cart'] = [
    ['id' => '17', 'qty' => 2, 'attributes' => [], 'attributes_values' => []],
];
(new ZenCartMcp\Services\ShippingUpgradeService())->restoreStashedCart();
$cartCalls = $_SESSION['cart']->calls;
if (count($cartCalls) !== 1 || (int) $cartCalls[0][0] !== 17 || (float) $cartCalls[0][1] !== 2.0) {
    $fail('a legacy numinix_mcp_saved_cart stash was not restored after migration');
}
if (isset($_SESSION['numinix_mcp_saved_cart']) || isset($_SESSION['zen_cart_mcp_saved_cart'])) {
    $fail('migrated cart stash session keys were not cleared');
}

echo "PASS: cross-key migration copied settings, tables, tokens, pages and endpoints\n";

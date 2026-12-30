<?php
/**
 * zctest custom test (remote_php, before_upgrade): create representative
 * upgrade state appropriate to the selected baseline: Numinix MCP 1.x data for a cross-key migration, or existing ZenCartMcp data for a same-key upgrade.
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
$db->query("SET SESSION sql_mode = ''");
$table = static fn (string $name): string => DB_PREFIX . $name;
$fail = static function (string $message): void {
    fwrite(STDERR, $message . "\n");
    exit(1);
};
$query = static function (string $sql) use ($db, $fail): void {
    if (!$db->query($sql)) {
        $fail('SQL failed: ' . $db->error);
    }
};

$modeFile = $root . '/zctest_mcp_upgrade_mode.txt';
$legacy = $db->query("SELECT version, status FROM {$table('plugin_control')} WHERE unique_key = 'NuminixMcp'")->fetch_assoc();
if ((int) ($legacy['status'] ?? 0) !== 1) {
    $newBaseline = $db->query("SELECT status, version FROM {$table('plugin_control')} WHERE unique_key = 'ZenCartMcp'")->fetch_assoc();
    if ((int) ($newBaseline['status'] ?? 0) === 1) {
        file_put_contents($modeFile, 'same_key_upgrade');
        foreach ([
            'ZEN_CART_MCP_PUBLIC_ENABLED' => 'true',
            'ZEN_CART_MCP_RATE_LIMIT_RPM' => '88',
        ] as $key => $value) {
            $query("UPDATE {$table('configuration')} SET configuration_value = '{$value}' WHERE configuration_key = '{$key}'");
            if ($db->affected_rows < 1) {
                $fail("same-key configuration {$key} was not installed");
            }
        }
        $sameKeyToken = 'zen_cart_mcp_' . str_repeat('B', 26);
        $sameKeyHash = hash('sha256', $sameKeyToken);
        $sameKeyPrefix = substr($sameKeyToken, 0, 19);
        $query("DELETE FROM {$table('zen_cart_mcp_tokens')} WHERE token_hash = '{$sameKeyHash}'");
        $query("INSERT INTO {$table('zen_cart_mcp_tokens')} (token_hash, token_prefix, scope, label, created_by, created_at) VALUES ('{$sameKeyHash}', '{$sameKeyPrefix}', 'operator', 'zctest same-key token', 'zctest', NOW())");
        $query("INSERT INTO {$table('zen_cart_mcp_audit')} (token_prefix, tool_name, args_hash, result_status, result_summary, client_ip, dry_run, created_at) VALUES ('{$sameKeyPrefix}', 'store.ping', '" . hash('sha256', 'same-key-seed') . "', 'ok', 'zctest same-key audit row', '127.0.0.1', 0, NOW())");
        echo "PASS: same-key ZenCartMcp upgrade state is seeded
";
        exit(0);
    }
    $fail('neither a NuminixMcp migration baseline nor a ZenCartMcp upgrade baseline is installed and active');
}
file_put_contents($modeFile, 'cross_key_migration');
$new = $db->query("SELECT status FROM {$table('plugin_control')} WHERE unique_key = 'ZenCartMcp'")->fetch_assoc();
if ((int) ($new['status'] ?? 0) === 1) {
    $fail('ZenCartMcp is unexpectedly active before the migration');
}

// Non-superuser admin profiles can be granted individual MCP pages. Seed one
// ordinary legacy grant set, one legacy alias that maps to Improvements, and
// one pre-existing new-key grant to prove the migration merges rather than
// duplicating or dropping profile access.
$query("DELETE FROM {$table('admin_pages_to_profiles')} WHERE profile_id IN (901, 902)");
$query("DELETE FROM {$table('admin_profiles')} WHERE profile_id IN (901, 902)");
$query("INSERT INTO {$table('admin_profiles')} (profile_id, profile_name) VALUES (901, 'zctest MCP migration one'), (902, 'zctest MCP migration two')");
$query("INSERT INTO {$table('admin_pages_to_profiles')} (profile_id, page_key) VALUES
    (901, 'numinixMcpSettings'),
    (901, 'numinixMcpAudit'),
    (901, 'numinixMcpKbFacts'),
    (902, 'numinixMcpSettings'),
    (902, 'zenCartMcpSettings')");

// Numinix MCP 1.x installers did not copy the root endpoint; merchants copied
// it by hand. Mirror that real installation layout so the migration proves the
// v2 installer replaces the legacy shim rather than depending on it.
$endpointSource = $root . '/zc_plugins/NuminixMcp/' . $legacy['version'] . '/catalog/numinix_mcp.php';
if (!is_file($endpointSource) || !copy($endpointSource, $root . '/numinix_mcp.php')) {
    $fail('cannot copy the legacy endpoint into the catalog root');
}

// Upgraded stores may have topic PHP files in both the old and new fallback
// directories. The primary zen_cart_mcp file must win when the ids collide.
foreach ([$root . '/includes/zen_cart_mcp/topics', $root . '/includes/numinix_mcp/topics'] as $topicDir) {
    if (!is_dir($topicDir) && !mkdir($topicDir, 0755, true) && !is_dir($topicDir)) {
        $fail('cannot create topic fixture directory ' . $topicDir);
    }
}
file_put_contents($root . '/includes/zen_cart_mcp/topics/zctest-file-topic.php', "<?php
return ['title' => 'zctest primary topic file', 'summary' => 'primary'];
");
file_put_contents($root . '/includes/numinix_mcp/topics/zctest-file-topic.php', "<?php
return ['title' => 'zctest legacy topic file', 'summary' => 'legacy'];
");
file_put_contents($root . '/includes/numinix_mcp/topics/zctest-legacy-only.php', "<?php
return ['title' => 'zctest legacy only topic', 'summary' => 'legacy only'];
");
file_put_contents($root . '/includes/zen_cart_mcp/topics/123.php', "<?php
return ['title' => 'zctest numeric topic file', 'summary' => 'numeric'];
");

// Non-default settings prove configuration values move instead of resetting.
foreach ([
    'NUMINIX_MCP_PUBLIC_ENABLED' => 'true',
    'NUMINIX_MCP_RATE_LIMIT_RPM' => '77',
    'NUMINIX_MCP_PRICING_CHANGE_THRESHOLD' => '42',
] as $key => $value) {
    $query("UPDATE {$table('configuration')} SET configuration_value = '{$value}' WHERE configuration_key = '{$key}'");
    if ($db->affected_rows < 1) {
        $fail("legacy configuration {$key} was not installed");
    }
}

$legacyToken = 'numinix_mcp_' . str_repeat('A', 26);
$legacyHash = hash('sha256', $legacyToken);
$legacyPrefix = substr($legacyToken, 0, 19);
$query("DELETE FROM {$table('numinix_mcp_tokens')} WHERE token_hash = '{$legacyHash}'");
$query("INSERT INTO {$table('numinix_mcp_tokens')} (token_hash, token_prefix, scope, label, created_by, created_at) VALUES ('{$legacyHash}', '{$legacyPrefix}', 'operator', 'zctest migration token', 'zctest', NOW())");
file_put_contents($root . '/zctest_legacy_token.txt', $legacyToken);

$query("INSERT INTO {$table('numinix_mcp_audit')} (token_prefix, tool_name, args_hash, result_status, result_summary, client_ip, dry_run, created_at) VALUES ('{$legacyPrefix}', 'store.ping', '" . hash('sha256', 'migration-seed') . "', 'ok', 'zctest migration audit row', '127.0.0.1', 0, NOW())");
$query("REPLACE INTO {$table('numinix_mcp_topics')} (topic_id, title, summary, customer_guidance, markdown, process_json, status, updated_at, updated_by) VALUES ('zctest-migration', 'zctest migration topic', 'summary', 'guidance', '# Migration topic', NULL, 'active', NOW(), 0)");
$query("INSERT INTO {$table('numinix_mcp_cs_requests')} (orders_id, customers_id, request_type, status, customer_summary, admin_notes, payload_json, created_at, updated_at) VALUES (0, 0, 'zctest_migration', 'queued', 'zctest migration request', 'private note', '{}', NOW(), NOW())");

$query("INSERT INTO {$table('numinix_mcp_improvement_drafts')} (kind, status, severity, source, scope, title, claim, rationale, suggested_text, landing_target, evidence_json, topic_id, source_session, source_chat_id, proposed_by, created_at) VALUES ('kb_fact', 'pending', 'low', 'mid_chat', 'general', 'zctest migration improvement', 'zctest migration claim', 'migration evidence', 'suggested text', 'topic', '{}', 'zctest-migration', 'zctest-session', 0, 'chatbot', NOW())");
$query("INSERT INTO {$table('numinix_mcp_improvement_jobs')} (chat_id, status, source, attempts, error, proposal_count, created_at) VALUES (920001, 'done', 'resolve', 1, '', 1, NOW())");

echo "PASS: Numinix MCP 1.x migration state is seeded\n";

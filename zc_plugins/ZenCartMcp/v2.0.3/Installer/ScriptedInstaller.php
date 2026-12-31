<?php
/**
 * MCP for Zen Cart — scripted installer.
 */
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    private const GROUP_TITLE = 'MCP for Zen Cart';

    /** @var array<string, string>|null */
    private $legacyConfigurationValues = null;

    protected function executeInstall()
    {
        $groupId = $this->ensureGroup();
        $this->migrateLegacyAdminPages();
        $this->ensureAdminPages();
        $this->hideGroupFromAdmin($groupId);

        $this->addConfigurationKey('ZEN_CART_MCP_ENABLED', [
            'configuration_title' => 'MCP: Enabled',
            'configuration_value' => 'true',
            'configuration_description' => 'Master switch for the store-hosted MCP endpoint.',
            'configuration_group_id' => $groupId,
            'sort_order' => 10,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_PUBLIC_ENABLED', [
            'configuration_title' => 'MCP: Public Discovery',
            'configuration_value' => 'false',
            'configuration_description' => 'When true, publishes /.well-known/mcp.json and HTML discovery tags for anonymous read-only tools.',
            'configuration_group_id' => $groupId,
            'sort_order' => 20,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_DRY_RUN', [
            'configuration_title' => 'MCP: Default Dry Run',
            'configuration_value' => 'false',
            'configuration_description' => 'When true, mutating tools return previews without writing unless dry_run=false is passed.',
            'configuration_group_id' => $groupId,
            'sort_order' => 30,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_ENDPOINT_PATH', [
            'configuration_title' => 'MCP: Endpoint Path',
            'configuration_value' => 'zen_cart_mcp.php',
            'configuration_description' => 'Catalog-root PHP shim filename for JSON-RPC MCP requests.',
            'configuration_group_id' => $groupId,
            'sort_order' => 40,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_RATE_LIMIT_RPM', [
            'configuration_title' => 'MCP: Rate Limit (requests/min per token)',
            'configuration_value' => '120',
            'configuration_description' => 'Maximum authenticated MCP requests per minute per token.',
            'configuration_group_id' => $groupId,
            'sort_order' => 50,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_PUBLIC_RATE_LIMIT_RPM', [
            'configuration_title' => 'MCP: Public Rate Limit (requests/min per IP)',
            'configuration_value' => '30',
            'configuration_description' => 'Maximum anonymous MCP requests per minute per client IP.',
            'configuration_group_id' => $groupId,
            'sort_order' => 60,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_PRICING_CHANGE_THRESHOLD', [
            'configuration_title' => 'MCP: Pricing Change Threshold (%)',
            'configuration_value' => '25',
            'configuration_description' => 'Price changes above this percentage require a confirm_token from product.preview.',
            'configuration_group_id' => $groupId,
            'sort_order' => 70,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_ALLOW_TEMP_PASSWORD', [
            'configuration_title' => 'MCP: Allow Temporary Passwords',
            'configuration_value' => 'false',
            'configuration_description' => 'When true, customer.password.temp is allowed for admin-scoped tokens.',
            'configuration_group_id' => $groupId,
            'sort_order' => 80,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->ensureShippingUpgradeConfig($groupId);
        $this->ensureCancelConfig($groupId);
        $this->ensureOperationalConfig($groupId);
        $this->ensureShippingUpgradesTable();
        $this->ensureCsRequestsTable();
        $this->ensureTopicsTables();
        $this->ensureKbFactDraftsTable();
        $this->ensureImprovementTables();
        $this->migrateLegacyPluginData();

        $this->ensureChatbotTokenScope();
        $this->ensureEmailVerificationTemplate();
        $this->ensureEndpointFiles();
        $this->ensureStatusApiFiles();
        $this->alignPluginContribId();

        return true;
    }

    public function doUpgrade($oldVersion = null): ?bool
    {
        return $this->executeUpgrade($oldVersion);
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $groupId = $this->ensureGroup();
        $this->migrateLegacyAdminPages();
        $this->ensureAdminPages();
        $this->ensureShippingUpgradeConfig($groupId);
        $this->ensureCancelConfig($groupId);
        $this->ensureOperationalConfig($groupId);
        $this->ensureShippingUpgradesTable();
        $this->ensureCsRequestsTable();
        $this->ensureTopicsTables();
        $this->ensureKbFactDraftsTable();
        $this->ensureImprovementTables();
        $this->migrateLegacyPluginData();
        $this->ensureChatbotTokenScope();
        $this->ensureEmailVerificationTemplate();
        $this->ensureEndpointFiles();
        $this->ensureStatusApiFiles();
        $this->alignPluginContribId();
        return true;
    }

    protected function executeUninstall()
    {
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages('zenCartMcpSettings');
            zen_deregister_admin_pages('zenCartMcpAudit');
            zen_deregister_admin_pages('zenCartMcpUpdates');
            zen_deregister_admin_pages('zenCartMcpCsRequests');
            zen_deregister_admin_pages('zenCartMcpTopics');
            zen_deregister_admin_pages('zenCartMcpKbFacts');
            zen_deregister_admin_pages('zenCartMcpImprovements');
        }
        return true;
    }

    private function alignPluginContribId(): void
    {
        $contribId = function_exists('zen_get_zcversion') && version_compare(preg_replace('/[^0-9.]/', '', (string) zen_get_zcversion()), '2.1.0', '<') ? 0 : 3106;
        $this->dbConn->Execute("UPDATE " . TABLE_PLUGIN_CONTROL . " SET zc_contrib_id = {$contribId} WHERE unique_key = 'ZenCartMcp'");
    }

    private function ensureGroup(): int
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $groupTable = '`' . $prefix . 'configuration_group`';
        $result = $this->dbConn->Execute(
            "SELECT configuration_group_id FROM {$groupTable}
              WHERE configuration_group_title = '" . $this->dbConn->prepareInput(self::GROUP_TITLE) . "'
              LIMIT 1"
        );
        if (!$result->EOF) {
            return (int) $result->fields['configuration_group_id'];
        }
        $this->dbConn->Execute(
            "INSERT INTO {$groupTable}
                (configuration_group_title, configuration_group_description, sort_order, visible)
             VALUES (
                '" . $this->dbConn->prepareInput(self::GROUP_TITLE) . "',
                'Runtime settings for the MCP for Zen Cart connector (managed via Tools menu).',
                910,
                1
             )"
        );
        return (int) $this->dbConn->Insert_ID();
    }

    private function hideGroupFromAdmin(int $groupId): void
    {
        if ($groupId < 1) {
            return;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $this->dbConn->Execute(
            "UPDATE `" . $prefix . "configuration_group`
                SET visible = 0
              WHERE configuration_group_id = " . (int) $groupId
        );
    }

    private function ensureAdminPages(): void
    {
        // ZC 1.5.8+ plugin manager provides zen_register_admin_pages()
        // (plural); 1.5.7 core only has zen_register_admin_page()
        // (singular), which does not dedupe via zen_page_key_exists().
        $register = function (string $key, string $langKey, string $fileName, int $sort): void {
            if (function_exists('zen_register_admin_pages')) {
                zen_register_admin_pages($key, $langKey, $fileName, '', 'tools', 'Y', $sort);
                return;
            }
            if (function_exists('zen_register_admin_page')
                && (!function_exists('zen_page_key_exists') || !zen_page_key_exists($key))
            ) {
                zen_register_admin_page($key, $langKey, $fileName, '', 'tools', 'Y', $sort);
            }
        };
        $register('zenCartMcpSettings', 'BOX_TOOLS_ZEN_CART_MCP_SETTINGS', 'FILENAME_ZEN_CART_MCP_SETTINGS', 510);
        $register('zenCartMcpAudit', 'BOX_TOOLS_ZEN_CART_MCP_AUDIT', 'FILENAME_ZEN_CART_MCP_AUDIT', 511);
        $register('zenCartMcpUpdates', 'BOX_TOOLS_ZEN_CART_MCP_UPDATES', 'FILENAME_ZEN_CART_MCP_UPDATES', 512);
        $register('zenCartMcpCsRequests', 'BOX_TOOLS_ZEN_CART_MCP_CS_REQUESTS', 'FILENAME_ZEN_CART_MCP_CS_REQUESTS', 513);
        $register('zenCartMcpTopics', 'BOX_TOOLS_ZEN_CART_MCP_TOPICS', 'FILENAME_ZEN_CART_MCP_TOPICS', 514);
        // Migrate the legacy Kb Facts page key before registering the new
        // Improvements key — page_key is unique, so registering first then
        // renaming the old row collides on upgraded installs.
        $register('zenCartMcpImprovements', 'BOX_TOOLS_ZEN_CART_MCP_IMPROVEMENTS', 'FILENAME_ZEN_CART_MCP_IMPROVEMENTS', 515);
    }

    /**
     * Rename Numinix MCP 1.x admin page rows before registering the MCP for
     * Zen Cart pages. This preserves the merchant's menu positions and any
     * non-superuser profile grants while avoiding duplicate Tools entries.
     * When the new row already exists, the stale legacy row is removed instead
     * of colliding on the unique page_key.
     */
    private function migrateLegacyAdminPages(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = defined('TABLE_ADMIN_PAGES') ? TABLE_ADMIN_PAGES : $prefix . 'admin_pages';
        $exists = $this->dbConn->Execute("SHOW TABLES LIKE '" . $this->dbConn->prepareInput($table) . "'");
        if ($exists->EOF) {
            return;
        }
        $quoted = '`' . str_replace('`', '', $table) . '`';
        $grantsTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES') ? TABLE_ADMIN_PAGES_TO_PROFILES : $prefix . 'admin_pages_to_profiles';
        $grantsExist = $this->dbConn->Execute("SHOW TABLES LIKE '" . $this->dbConn->prepareInput($grantsTable) . "'");
        $grantsQuoted = '`' . str_replace('`', '', $grantsTable) . '`';
        $pages = [
            ['numinixMcpSettings', 'zenCartMcpSettings', 'BOX_TOOLS_ZEN_CART_MCP_SETTINGS', 'FILENAME_ZEN_CART_MCP_SETTINGS'],
            ['numinixMcpAudit', 'zenCartMcpAudit', 'BOX_TOOLS_ZEN_CART_MCP_AUDIT', 'FILENAME_ZEN_CART_MCP_AUDIT'],
            ['numinixMcpUpdates', 'zenCartMcpUpdates', 'BOX_TOOLS_ZEN_CART_MCP_UPDATES', 'FILENAME_ZEN_CART_MCP_UPDATES'],
            ['numinixMcpCsRequests', 'zenCartMcpCsRequests', 'BOX_TOOLS_ZEN_CART_MCP_CS_REQUESTS', 'FILENAME_ZEN_CART_MCP_CS_REQUESTS'],
            ['numinixMcpTopics', 'zenCartMcpTopics', 'BOX_TOOLS_ZEN_CART_MCP_TOPICS', 'FILENAME_ZEN_CART_MCP_TOPICS'],
            ['numinixMcpImprovements', 'zenCartMcpImprovements', 'BOX_TOOLS_ZEN_CART_MCP_IMPROVEMENTS', 'FILENAME_ZEN_CART_MCP_IMPROVEMENTS'],
            ['numinixMcpKbFacts', 'zenCartMcpImprovements', 'BOX_TOOLS_ZEN_CART_MCP_IMPROVEMENTS', 'FILENAME_ZEN_CART_MCP_IMPROVEMENTS'],
            // Defensive support for stores that tested an intermediate rename.
            ['zenCartMcpKbFacts', 'zenCartMcpImprovements', 'BOX_TOOLS_ZEN_CART_MCP_IMPROVEMENTS', 'FILENAME_ZEN_CART_MCP_IMPROVEMENTS'],
        ];
        foreach ($pages as [$legacyKey, $newKey, $languageKey, $mainPage]) {
            // Admin profile grants reference page_key rather than the mutable
            // admin_pages row. Copy them before changing or deleting the page
            // row, and also when the page row is already gone from a partial
            // migration. INSERT IGNORE merges a store that already has the new
            // grant without violating the table's unique profile/page keys.
            if (!$grantsExist->EOF) {
                $this->dbConn->Execute(
                    "INSERT IGNORE INTO {$grantsQuoted} (profile_id, page_key)
                     SELECT profile_id, '" . $this->dbConn->prepareInput($newKey) . "'
                       FROM {$grantsQuoted}
                      WHERE page_key = '" . $this->dbConn->prepareInput($legacyKey) . "'"
                );
                $this->dbConn->Execute(
                    "DELETE FROM {$grantsQuoted}
                      WHERE page_key = '" . $this->dbConn->prepareInput($legacyKey) . "'"
                );
            }
            $legacy = $this->dbConn->Execute(
                "SELECT page_key FROM {$quoted} WHERE page_key = '" . $this->dbConn->prepareInput($legacyKey) . "' LIMIT 1"
            );
            if ($legacy->EOF) {
                continue;
            }
            $new = $this->dbConn->Execute(
                "SELECT page_key FROM {$quoted} WHERE page_key = '" . $this->dbConn->prepareInput($newKey) . "' LIMIT 1"
            );
            if (!$new->EOF) {
                $this->dbConn->Execute(
                    "DELETE FROM {$quoted} WHERE page_key = '" . $this->dbConn->prepareInput($legacyKey) . "'"
                );
                continue;
            }
            $this->dbConn->Execute(
                "UPDATE {$quoted}
                    SET page_key = '" . $this->dbConn->prepareInput($newKey) . "',
                        language_key = '" . $this->dbConn->prepareInput($languageKey) . "',
                        main_page = '" . $this->dbConn->prepareInput($mainPage) . "'
                  WHERE page_key = '" . $this->dbConn->prepareInput($legacyKey) . "'"
            );
        }
    }

    /**
     * Ensure token scope enum includes chatbot and auto-minted chatbot
     * tokens are not stuck with an empty invalid enum value.
     */
    private function ensureChatbotTokenScope(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $bare = $prefix . 'zen_cart_mcp_tokens';
        $table = '`' . $bare . '`';
        // Zen Cart Execute() dies on SQL errors (not Throwable) — probe first.
        $exists = $this->dbConn->Execute(
            "SHOW TABLES LIKE '" . $this->dbConn->prepareInput($bare) . "'"
        );
        if ($exists->EOF) {
            return;
        }
        // Prefer INFORMATION_SCHEMA over ALTER when chatbot is already present.
        $col = $this->dbConn->Execute(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = '" . $this->dbConn->prepareInput($bare) . "'
                AND COLUMN_NAME = 'scope'
              LIMIT 1"
        );
        $type = (!$col->EOF && isset($col->fields['COLUMN_TYPE']))
            ? (string) $col->fields['COLUMN_TYPE']
            : '';
        if ($type !== '' && stripos($type, "'chatbot'") === false) {
            $this->dbConn->Execute(
                "ALTER TABLE {$table}
                    MODIFY scope ENUM('chatbot','readonly','operator','admin')
                    NOT NULL DEFAULT 'readonly'"
            );
        }
        $this->dbConn->Execute(
            "UPDATE {$table}
                SET scope = 'chatbot'
              WHERE (scope = '' OR scope IS NULL)
                AND label LIKE 'OpenAI GPT Chatbot%'"
        );
    }

    /**
     * Polyfill for Zen Cart cores that lack ScriptedInstaller::addConfigurationKey
     * (added upstream after 1.5.7a). Safe no-op when the key already exists.
     */
    public function addConfigurationKey($key_name, array $properties): int
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'configuration`';
        $prep = method_exists($this->dbConn, 'prepareInput')
            ? 'prepareInput'
            : 'prepare_input';
        $exists = $this->dbConn->Execute(
            "SELECT configuration_id FROM {$table}
              WHERE configuration_key = '" . $this->dbConn->{$prep}($key_name) . "'
              LIMIT 1"
        );
        if (!$exists->EOF) {
            return (int) $exists->fields['configuration_id'];
        }
        $title = isset($properties['configuration_title']) ? $properties['configuration_title'] : $key_name;
        $value = isset($properties['configuration_value']) ? $properties['configuration_value'] : '';
        $legacyValues = $this->legacyConfigurationValues();
        $legacyKey = str_replace('ZEN_CART_MCP_', 'NUMINIX_MCP_', (string) $key_name);
        if (array_key_exists($legacyKey, $legacyValues)) {
            $value = $this->migrateLegacyConfigurationValue((string) $key_name, (string) $legacyValues[$legacyKey]);
        }
        $desc = isset($properties['configuration_description']) ? $properties['configuration_description'] : '';
        $groupId = isset($properties['configuration_group_id']) ? (int) $properties['configuration_group_id'] : 0;
        $sort = isset($properties['sort_order']) ? (int) $properties['sort_order'] : 0;
        $useFn = isset($properties['use_function']) ? $properties['use_function'] : '';
        $setFn = isset($properties['set_function']) ? $properties['set_function'] : '';
        $this->dbConn->Execute(
            "INSERT INTO {$table}
                (configuration_title, configuration_key, configuration_value, configuration_description,
                 configuration_group_id, sort_order, use_function, set_function, date_added)
             VALUES (
                '" . $this->dbConn->{$prep}($title) . "',
                '" . $this->dbConn->{$prep}($key_name) . "',
                '" . $this->dbConn->{$prep}($value) . "',
                '" . $this->dbConn->{$prep}($desc) . "',
                {$groupId},
                {$sort},
                '" . $this->dbConn->{$prep}($useFn) . "',
                '" . $this->dbConn->{$prep}($setFn) . "',
                NOW()
             )"
        );
        return (int) $this->dbConn->Insert_ID();
    }

    /**
     * Store policy knobs whose defaults need a small amount of store-specific
     * installation data. Runtime code reads these IDs/classes only; it does
     * not match English status names.
     */
    private function ensureOperationalConfig(int $groupId): void
    {
        $this->addConfigurationKey('ZEN_CART_MCP_NON_EDITABLE_ORDER_STATUS_IDS', [
            'configuration_title' => 'MCP: Non-editable Order Status IDs',
            'configuration_value' => implode(',', $this->detectNonEditableStatusIds()),
            'configuration_description' => 'Comma-separated orders_status_id values that lock orders against MCP edits unless admin scope uses force=true. Seeded once at install from common fulfilled/shipped status names; edit the IDs here for this store.',
            'configuration_group_id' => $groupId,
            'sort_order' => 110,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_CREDIT_ORDER_TOTAL_CLASSES', [
            'configuration_title' => 'MCP: Credit Order-total Classes',
            'configuration_value' => 'ot_coupon,ot_gv,ot_group_pricing',
            'configuration_description' => 'Comma-separated order-total module classes whose positive stored values reduce the order total during recalculation. Negative stored values are always treated as already signed.',
            'configuration_group_id' => $groupId,
            'sort_order' => 111,
        ]);
    }

    /** @return list<int> */
    private function detectNonEditableStatusIds(): array
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'orders_status`';
        $ids = [];
        try {
            $rows = $this->dbConn->Execute(
                "SELECT orders_status_id, orders_status_name FROM {$table}
                  WHERE orders_status_name LIKE '%Shipped%'
                     OR orders_status_name LIKE '%Delivered%'
                     OR orders_status_name LIKE '%Dispatched%'
                     OR orders_status_name LIKE '%Despatched%'
                     OR orders_status_name LIKE '%Printed%'
                     OR orders_status_name LIKE '%Fulfilled%'"
            );
            while (!$rows->EOF) {
                $id = (int) $rows->fields['orders_status_id'];
                if ($id > 0) {
                    $ids[$id] = true;
                }
                $rows->MoveNext();
            }
        } catch (Throwable $e) {
            // A missing/nonstandard orders_status table must not block install.
        }
        return array_keys($ids);
    }

    /** @return array<string, string> */
    private function legacyConfigurationValues(): array
    {
        if ($this->legacyConfigurationValues !== null) {
            return $this->legacyConfigurationValues;
        }
        $this->legacyConfigurationValues = [];
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'configuration`';
        $rows = $this->dbConn->Execute(
            "SELECT configuration_key, configuration_value FROM {$table}
              WHERE LEFT(configuration_key, 12) = 'NUMINIX_MCP_'"
        );
        while (!$rows->EOF) {
            $this->legacyConfigurationValues[(string) $rows->fields['configuration_key']] = (string) $rows->fields['configuration_value'];
            $rows->MoveNext();
        }
        return $this->legacyConfigurationValues;
    }

    private function migrateLegacyConfigurationValue(string $newKey, string $legacyValue): string
    {
        if ($newKey === 'ZEN_CART_MCP_ENDPOINT_PATH' && trim($legacyValue) === 'numinix_mcp.php') {
            return 'zen_cart_mcp.php';
        }
        return $legacyValue;
    }

    private function ensureShippingUpgradeConfig(int $groupId): void
    {
        $this->addConfigurationKey('ZEN_CART_MCP_SHIPPING_UPGRADE_ENABLED', [
            'configuration_title' => 'MCP: Shipping Upgrades Enabled',
            'configuration_value' => 'true',
            'configuration_description' => 'Allow chatbot/operator tools to live-quote and create shipping-upgrade fee products for existing orders.',
            'configuration_group_id' => $groupId,
            'sort_order' => 90,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_SHIPPING_UPGRADE_TTL_HOURS', [
            'configuration_title' => 'MCP: Shipping Upgrade Pending TTL (hours)',
            'configuration_value' => '24',
            'configuration_description' => 'Pending upgrade fee products expire after this many hours if unpaid.',
            'configuration_group_id' => $groupId,
            'sort_order' => 91,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_SHIPPING_UPGRADE_CATEGORY_ID', [
            'configuration_title' => 'MCP: Shipping Upgrade Fee Category ID',
            'configuration_value' => '0',
            'configuration_description' => 'Optional category for temporary shipping-upgrade fee products (0 = none). Prefer a hidden category.',
            'configuration_group_id' => $groupId,
            'sort_order' => 92,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_SHIPPING_UPGRADE_TAX_CLASS_ID', [
            'configuration_title' => 'MCP: Shipping Upgrade Fee Tax Class ID',
            'configuration_value' => '0',
            'configuration_description' => 'Tax class for temporary shipping-upgrade fee products (0 = no tax).',
            'configuration_group_id' => $groupId,
            'sort_order' => 93,
        ]);
    }

    private function ensureCancelConfig(int $groupId): void
    {
        $this->addConfigurationKey('ZEN_CART_MCP_CANCEL_MODE', [
            'configuration_title' => 'MCP: Cancel Mode',
            'configuration_value' => 'hold_notify',
            'configuration_description' => 'hold_notify = place on hold + notify; cancel_refund_pending = Refund Pending + queue; cancel_refund_auto = attempt refund only when a refund adapter is enabled, otherwise refund pending/queue.',
            'configuration_group_id' => $groupId,
            'sort_order' => 100,
            'set_function' => 'zen_cfg_select_option(array(\'hold_notify\', \'cancel_refund_pending\', \'cancel_refund_auto\'),',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_CANCEL_HOLD_STATUS_ID', [
            'configuration_title' => 'MCP: Cancel Hold Status ID',
            'configuration_value' => '0',
            'configuration_description' => 'Orders status ID used for hold_notify cancels (0 = comment only).',
            'configuration_group_id' => $groupId,
            'sort_order' => 101,
            'set_function' => 'zen_cfg_pull_down_order_statuses(',
            'use_function' => 'zen_get_order_status_name',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_CANCEL_REFUND_PENDING_STATUS_ID', [
            'configuration_title' => 'MCP: Cancel Refund Pending Status ID',
            'configuration_value' => '0',
            'configuration_description' => 'Orders status ID for refund-pending cancels (0 = comment only).',
            'configuration_group_id' => $groupId,
            'sort_order' => 102,
            'set_function' => 'zen_cfg_pull_down_order_statuses(',
            'use_function' => 'zen_get_order_status_name',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_CANCEL_CANCELLED_STATUS_ID', [
            'configuration_title' => 'MCP: Cancelled Status ID',
            'configuration_value' => '0',
            'configuration_description' => 'Orders status ID after successful auto cancel/refund (0 = comment only).',
            'configuration_group_id' => $groupId,
            'sort_order' => 103,
            'set_function' => 'zen_cfg_pull_down_order_statuses(',
            'use_function' => 'zen_get_order_status_name',
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_CANCEL_NOTIFY_EMAIL', [
            'configuration_title' => 'MCP: Cancel / CS Notify Email',
            'configuration_value' => '',
            'configuration_description' => 'Email notified when chatbot queues a cancel/CS request (blank = no email).',
            'configuration_group_id' => $groupId,
            'sort_order' => 104,
        ]);

        $this->addConfigurationKey('ZEN_CART_MCP_CANCEL_REFUND_AUTO_ENABLED', [
            'configuration_title' => 'MCP: Auto Refund Enabled',
            'configuration_value' => 'false',
            'configuration_description' => 'When true, cancel_refund_auto may attempt PaymentRefundService adapters. Leave false until a store-specific adapter is wired.',
            'configuration_group_id' => $groupId,
            'sort_order' => 105,
            'set_function' => 'zen_cfg_select_option(array(\'true\', \'false\'),',
        ]);
    }

    private function ensureShippingUpgradesTable(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'zen_cart_mcp_shipping_upgrades`';
        try {
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$table} (
                  upgrade_id int(11) NOT NULL AUTO_INCREMENT,
                  source_orders_id int(11) NOT NULL,
                  customers_id int(11) NOT NULL,
                  products_id int(11) NOT NULL,
                  from_module varchar(64) NOT NULL DEFAULT '',
                  from_title varchar(255) NOT NULL DEFAULT '',
                  from_cost decimal(15,4) NOT NULL DEFAULT 0.0000,
                  to_module varchar(64) NOT NULL,
                  to_title varchar(255) NOT NULL,
                  to_cost decimal(15,4) NOT NULL DEFAULT 0.0000,
                  delta_amount decimal(15,4) NOT NULL DEFAULT 0.0000,
                  fee_orders_id int(11) DEFAULT NULL,
                  status enum('pending','applied','cancelled','expired') NOT NULL DEFAULT 'pending',
                  kind varchar(32) NOT NULL DEFAULT 'shipping_upgrade',
                  pending_json mediumtext DEFAULT NULL,
                  created_at datetime NOT NULL,
                  updated_at datetime NOT NULL,
                  expires_at datetime DEFAULT NULL,
                  PRIMARY KEY (upgrade_id),
                  KEY idx_source_status (source_orders_id, status),
                  KEY idx_source_kind (source_orders_id, kind, status),
                  KEY idx_products_id (products_id),
                  KEY idx_fee_orders (fee_orders_id),
                  KEY idx_expires (expires_at, status)
                )"
            );
        } catch (Throwable $e) {
            // Best-effort on hosts where CREATE is restricted.
        }

        // Upgrade existing installs: add kind + pending_json when missing.
        // Avoid SHOW INDEX ... WHERE (not portable) and avoid relying on
        // try/catch — Zen Cart Execute() dies on SQL errors instead of throwing.
        $bare = $prefix . 'zen_cart_mcp_shipping_upgrades';
        $exists = $this->dbConn->Execute(
            "SHOW TABLES LIKE '" . $this->dbConn->prepareInput($bare) . "'"
        );
        if ($exists->EOF) {
            return;
        }
        $cols = $this->dbConn->Execute("SHOW COLUMNS FROM {$table} LIKE 'kind'");
        if ($cols->EOF) {
            $this->dbConn->Execute(
                "ALTER TABLE {$table}
                    ADD COLUMN kind varchar(32) NOT NULL DEFAULT 'shipping_upgrade' AFTER status,
                    ADD COLUMN pending_json mediumtext DEFAULT NULL AFTER kind"
            );
        }
        $hasIdx = false;
        $idx = $this->dbConn->Execute("SHOW INDEX FROM {$table}");
        while (!$idx->EOF) {
            if (isset($idx->fields['Key_name']) && $idx->fields['Key_name'] === 'idx_source_kind') {
                $hasIdx = true;
                break;
            }
            $idx->MoveNext();
        }
        if (!$hasIdx) {
            $this->dbConn->Execute(
                "ALTER TABLE {$table} ADD KEY idx_source_kind (source_orders_id, kind, status)"
            );
        }
    }

    private function ensureCsRequestsTable(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'zen_cart_mcp_cs_requests`';
        try {
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$table} (
                  request_id int(11) NOT NULL AUTO_INCREMENT,
                  orders_id int(11) NOT NULL DEFAULT 0,
                  customers_id int(11) NOT NULL DEFAULT 0,
                  request_type varchar(64) NOT NULL,
                  status enum('queued','in_progress','done','cancelled') NOT NULL DEFAULT 'queued',
                  customer_summary text NOT NULL,
                  admin_notes text,
                  payload_json mediumtext DEFAULT NULL,
                  created_at datetime NOT NULL,
                  updated_at datetime NOT NULL,
                  PRIMARY KEY (request_id),
                  KEY idx_status_created (status, created_at),
                  KEY idx_orders (orders_id),
                  KEY idx_customers (customers_id)
                )"
            );
        } catch (Throwable $e) {
            // Best-effort on hosts where CREATE is restricted.
        }
    }

    private function ensureTopicsTables(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $topics = '`' . $prefix . 'zen_cart_mcp_topics`';
        $revs = '`' . $prefix . 'zen_cart_mcp_topic_revisions`';
        try {
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$topics} (
                  topic_id varchar(64) NOT NULL,
                  title varchar(255) NOT NULL DEFAULT '',
                  summary text NOT NULL,
                  customer_guidance text NOT NULL,
                  markdown mediumtext NOT NULL,
                  process_json mediumtext DEFAULT NULL,
                  status varchar(16) NOT NULL DEFAULT 'active',
                  updated_at datetime NOT NULL,
                  updated_by int(11) unsigned NOT NULL DEFAULT 0,
                  PRIMARY KEY (topic_id),
                  KEY idx_mcp_topics_status (status)
                )"
            );
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$revs} (
                  revision_id int(11) unsigned NOT NULL AUTO_INCREMENT,
                  topic_id varchar(64) NOT NULL,
                  payload_json mediumtext NOT NULL,
                  admin_id int(11) unsigned NOT NULL DEFAULT 0,
                  note varchar(255) NOT NULL DEFAULT '',
                  created_at datetime NOT NULL,
                  PRIMARY KEY (revision_id),
                  KEY idx_mcp_topic_revs (topic_id, revision_id)
                )"
            );
        } catch (Throwable $e) {
            // Best-effort on hosts where CREATE is restricted.
        }
    }

    private function ensureKbFactDraftsTable(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'zen_cart_mcp_kb_fact_drafts`';
        try {
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$table} (
                  draft_id int(10) unsigned NOT NULL AUTO_INCREMENT,
                  status varchar(16) NOT NULL DEFAULT 'pending',
                  scope varchar(32) NOT NULL DEFAULT 'general',
                  claim text NOT NULL,
                  evidence_json mediumtext DEFAULT NULL,
                  topic_id varchar(64) DEFAULT NULL,
                  source_session varchar(128) NOT NULL DEFAULT '',
                  proposed_by varchar(64) NOT NULL DEFAULT 'chatbot',
                  created_at datetime NOT NULL,
                  decided_at datetime DEFAULT NULL,
                  decided_by int(10) unsigned NOT NULL DEFAULT 0,
                  decision_note varchar(255) NOT NULL DEFAULT '',
                  merged_topic_id varchar(64) DEFAULT NULL,
                  PRIMARY KEY (draft_id),
                  KEY idx_mcp_kb_fact_drafts_status (status, created_at)
                )"
            );
        } catch (Throwable $e) {
            // Best-effort on hosts where CREATE is restricted.
        }
    }

    private function ensureImprovementTables(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $drafts = '`' . $prefix . 'zen_cart_mcp_improvement_drafts`';
        $jobs = '`' . $prefix . 'zen_cart_mcp_improvement_jobs`';
        try {
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$drafts} (
                  draft_id int(10) unsigned NOT NULL AUTO_INCREMENT,
                  kind varchar(32) NOT NULL DEFAULT 'kb_fact',
                  status varchar(16) NOT NULL DEFAULT 'pending',
                  severity varchar(8) NOT NULL DEFAULT 'low',
                  source varchar(16) NOT NULL DEFAULT 'mid_chat',
                  scope varchar(32) NOT NULL DEFAULT 'general',
                  title varchar(255) NOT NULL DEFAULT '',
                  claim text NOT NULL,
                  rationale text,
                  suggested_text text,
                  landing_target varchar(64) NOT NULL DEFAULT '',
                  evidence_json mediumtext DEFAULT NULL,
                  topic_id varchar(64) DEFAULT NULL,
                  source_session varchar(128) NOT NULL DEFAULT '',
                  source_chat_id int(10) unsigned NOT NULL DEFAULT 0,
                  proposed_by varchar(64) NOT NULL DEFAULT 'chatbot',
                  created_at datetime NOT NULL,
                  decided_at datetime DEFAULT NULL,
                  decided_by int(10) unsigned NOT NULL DEFAULT 0,
                  decision_note varchar(255) NOT NULL DEFAULT '',
                  merged_topic_id varchar(64) DEFAULT NULL,
                  applied_at datetime DEFAULT NULL,
                  occurrence_count int(10) unsigned NOT NULL DEFAULT 1,
                  last_seen_at datetime DEFAULT NULL,
                  PRIMARY KEY (draft_id),
                  KEY idx_mcp_improvement_drafts_status (status, created_at),
                  KEY idx_mcp_improvement_drafts_kind (kind, status),
                  KEY idx_mcp_improvement_drafts_chat (source_chat_id)
                )"
            );
            // Upgrade path: installs that created this table before dedup
            // (occurrence_count/last_seen_at) existed.
            foreach (['occurrence_count' => "ADD COLUMN occurrence_count int(10) unsigned NOT NULL DEFAULT 1 AFTER applied_at", 'last_seen_at' => "ADD COLUMN last_seen_at datetime DEFAULT NULL AFTER occurrence_count"] as $column => $alterSql) {
                $col = $this->dbConn->Execute("SHOW COLUMNS FROM {$drafts} LIKE '" . $this->dbConn->prepareInput($column) . "'");
                if ($col->EOF) {
                    $this->dbConn->Execute("ALTER TABLE {$drafts} {$alterSql}");
                }
            }
            $this->dbConn->Execute(
                "CREATE TABLE IF NOT EXISTS {$jobs} (
                  job_id int(10) unsigned NOT NULL AUTO_INCREMENT,
                  chat_id int(10) unsigned NOT NULL,
                  status varchar(16) NOT NULL DEFAULT 'pending',
                  source varchar(16) NOT NULL DEFAULT 'resolve',
                  attempts int(10) unsigned NOT NULL DEFAULT 0,
                  error varchar(255) NOT NULL DEFAULT '',
                  proposal_count int(10) unsigned NOT NULL DEFAULT 0,
                  created_at datetime NOT NULL,
                  claimed_at datetime DEFAULT NULL,
                  analyzed_at datetime DEFAULT NULL,
                  PRIMARY KEY (job_id),
                  UNIQUE KEY idx_mcp_improvement_jobs_chat (chat_id),
                  KEY idx_mcp_improvement_jobs_status (status, created_at)
                )"
            );
        } catch (Throwable $e) {
            // Best-effort on hosts where CREATE is restricted.
        }

        // One-time migration of legacy kb_fact_drafts rows into the unified
        // table (only while it is still empty — never overwrites decisions).
        $bareLegacy = $prefix . 'zen_cart_mcp_kb_fact_drafts';
        $existsLegacy = $this->dbConn->Execute(
            "SHOW TABLES LIKE '" . $this->dbConn->prepareInput($bareLegacy) . "'"
        );
        if ($existsLegacy->EOF) {
            return;
        }
        $countRow = $this->dbConn->Execute("SELECT COUNT(*) AS c FROM {$drafts}");
        if ($countRow->EOF || (int) $countRow->fields['c'] > 0) {
            return;
        }
        $this->dbConn->Execute(
            "INSERT INTO {$drafts}
                (kind, status, severity, source, scope, title, claim, evidence_json, topic_id,
                 source_session, proposed_by, created_at, decided_at, decided_by, decision_note, merged_topic_id)
             SELECT
                'kb_fact', status, 'low', 'mid_chat', scope, '', claim, evidence_json, topic_id,
                source_session, proposed_by, created_at, decided_at, decided_by, decision_note, merged_topic_id
             FROM `" . $bareLegacy . "`"
        );
    }

    /**
     * Take over Numinix MCP 1.x data after the v2 tables exist. Rows are
     * copied, not moved, so a failed first upgrade can be retried and a
     * rollback backup still has the source data. Token hashes are copied
     * byte-for-byte; existing numinix_mcp_* bearer tokens therefore keep
     * working under the renamed verifier.
     */
    private function migrateLegacyPluginData(): void
    {
        $map = [
            // Unified improvements first; legacy kb_fact rows are migrated into
            // it only when it is still empty.
            'improvement_drafts' => 'improvement_drafts',
            'kb_fact_drafts' => 'kb_fact_drafts',
            'tokens' => 'tokens',
            'audit' => 'audit',
            'confirm_tokens' => 'confirm_tokens',
            'idempotency' => 'idempotency',
            'customer_notes' => 'customer_notes',
            'rate_limit' => 'rate_limit',
            'shipping_upgrades' => 'shipping_upgrades',
            'cs_requests' => 'cs_requests',
            'topics' => 'topics',
            'topic_revisions' => 'topic_revisions',
            'improvement_jobs' => 'improvement_jobs',
        ];
        foreach ($map as $legacySuffix => $newSuffix) {
            $this->copyLegacyTable('numinix_mcp_' . $legacySuffix, 'zen_cart_mcp_' . $newSuffix);
        }
        // If this was a direct upgrade from a release that only had KB fact
        // drafts, moving the rows above makes the existing one-time unifier do
        // the format conversion into improvement_drafts.
        $this->ensureImprovementTables();
        $this->disableLegacyPluginControlRow();
    }

    private function copyLegacyTable(string $legacyBare, string $newBare): bool
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $legacyBare = $prefix . $legacyBare;
        $newBare = $prefix . $newBare;
        if (!$this->tableExists($legacyBare) || !$this->tableExists($newBare)) {
            return false;
        }
        $newQuoted = $this->quoteIdentifier($newBare);
        $count = $this->dbConn->Execute("SELECT COUNT(*) AS c FROM {$newQuoted}");
        if (!$count->EOF && (int) $count->fields['c'] > 0) {
            return false;
        }

        $columns = array_values(array_intersect($this->tableColumns($newBare), $this->tableColumns($legacyBare)));
        if ($columns === []) {
            return false;
        }
        $columnSql = '`' . implode('`, `', array_map(static function (string $column): string {
            return str_replace('`', '', $column);
        }, $columns)) . '`';
        $legacyQuoted = $this->quoteIdentifier($legacyBare);
        try {
            $this->dbConn->Execute(
                "INSERT INTO {$newQuoted} ({$columnSql}) SELECT {$columnSql} FROM {$legacyQuoted}"
            );
        } catch (Throwable $e) {
            error_log('MCP for Zen Cart legacy migration skipped ' . $legacyBare . ': ' . $e->getMessage());
            return false;
        }
        return true;
    }

    private function tableExists(string $bareTable): bool
    {
        $result = $this->dbConn->Execute(
            "SHOW TABLES LIKE '" . $this->dbConn->prepareInput($bareTable) . "'"
        );
        return !$result->EOF;
    }

    /** @return list<string> */
    private function tableColumns(string $bareTable): array
    {
        $rows = $this->dbConn->Execute('SHOW COLUMNS FROM ' . $this->quoteIdentifier($bareTable));
        $columns = [];
        while (!$rows->EOF) {
            $columns[] = (string) $rows->fields['Field'];
            $rows->MoveNext();
        }
        return $columns;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '', $identifier) . '`';
    }

    /**
     * Plugin keys cannot be renamed in plugin_control. Once data has been
     * copied, leave the old NuminixMcp row visible but disabled so Plugin
     * Manager does not load both plugin trees at once. The merchant can remove
     * the old row/file tree after verifying the migration.
     */
    private function disableLegacyPluginControlRow(): void
    {
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        $table = '`' . $prefix . 'plugin_control`';
        if (!$this->tableExists($prefix . 'plugin_control')) {
            return;
        }
        $this->dbConn->Execute(
            "UPDATE {$table}
                SET status = 2
              WHERE unique_key = 'NuminixMcp'
                AND status = 1"
        );
    }

    /** Copy both endpoint shims to the catalog root, refreshing changed files on upgrade. */
    private function ensureEndpointFiles(): void
    {
        if (!defined('DIR_FS_CATALOG') || DIR_FS_CATALOG === '') {
            return;
        }
        $root = rtrim((string) DIR_FS_CATALOG, '/\\');
        foreach (['zen_cart_mcp.php', 'numinix_mcp.php'] as $file) {
            $this->copyPluginFileIfChanged(
                dirname(__DIR__) . '/catalog/' . $file,
                $root . '/' . $file
            );
        }
    }

    /**
     * Copy the procedural core-status API outside the encapsulated plugin as
     * well. Zen Cart only autoloads an encapsulated plugin while enabled; the
     * copied function-only file is harmless when disabled and lets dependent
     * extensions report a clean missing-core state.
     */
    private function ensureStatusApiFiles(): void
    {
        if (!defined('DIR_FS_CATALOG') || DIR_FS_CATALOG === '') {
            return;
        }
        $catalogRoot = rtrim((string) DIR_FS_CATALOG, '/\\');
        $this->copyPluginFileIfChanged(
            dirname(__DIR__) . '/catalog/includes/extra_configures/zen_cart_mcp_status.php',
            $catalogRoot . '/includes/extra_configures/zen_cart_mcp_status.php'
        );
        if (defined('DIR_FS_ADMIN') && DIR_FS_ADMIN !== '') {
            $adminRoot = rtrim((string) DIR_FS_ADMIN, '/\\');
            $this->copyPluginFileIfChanged(
                dirname(__DIR__) . '/admin/includes/extra_configures/zen_cart_mcp_status.php',
                $adminRoot . '/includes/extra_configures/zen_cart_mcp_status.php'
            );
        }
    }

    private function copyPluginFileIfChanged(string $source, string $destination): bool
    {
        if (!is_file($source)) {
            return false;
        }
        $dir = dirname($destination);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_file($destination) && sha1_file($source) === sha1_file($destination)) {
            return true;
        }
        if (!@copy($source, $destination)) {
            error_log('MCP for Zen Cart could not copy ' . basename($source) . ' to ' . $destination);
            return false;
        }
        return true;
    }

    /**
     * Copy the MCP email-verification HTML template into the store email/ folder
     * when missing (plugin catalog copy may already have placed it).
     */
    private function ensureEmailVerificationTemplate(): void
    {
        $src = dirname(__DIR__) . '/catalog/email/email_template_mcp_email_verification.html';
        if (!is_file($src)) {
            return;
        }
        $destDir = defined('DIR_FS_EMAIL_TEMPLATES')
            ? rtrim((string) DIR_FS_EMAIL_TEMPLATES, '/\\')
            : (defined('DIR_FS_CATALOG') ? rtrim((string) DIR_FS_CATALOG, '/\\') . '/email' : '');
        if ($destDir === '') {
            return;
        }
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }
        $dest = $destDir . '/email_template_mcp_email_verification.html';
        // Always refresh so branding updates (logo / TM shell) ship on upgrade.
        @copy($src, $dest);
    }
}

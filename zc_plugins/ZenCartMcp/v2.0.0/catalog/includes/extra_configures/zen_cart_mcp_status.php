<?php
/**
 * MCP for Zen Cart availability API.
 *
 * The installer copies this file to includes/extra_configures/. It is small and
 * independent of the plugin loader on purpose: extensions can call it even when
 * the core plugin is present but disabled.
 */
if (!defined('ZEN_CART_MCP_CORE_PLUGIN_KEY')) {
    define('ZEN_CART_MCP_CORE_PLUGIN_KEY', 'ZenCartMcp');
}
if (!defined('ZEN_CART_MCP_CORE_LEGACY_PLUGIN_KEY')) {
    define('ZEN_CART_MCP_CORE_LEGACY_PLUGIN_KEY', 'NuminixMcp');
}

if (!function_exists('zen_cart_mcp_core_status')) {
    /**
     * @return array{plugin_key:string,installed:bool,active:bool,version:?string,legacy_installed:bool,legacy_active:bool,legacy_version:?string}
     */
    function zen_cart_mcp_core_status(): array
    {
        $status = [
            'plugin_key' => 'ZenCartMcp',
            'installed' => false,
            'active' => false,
            'version' => null,
            'legacy_installed' => false,
            'legacy_active' => false,
            'legacy_version' => null,
        ];
        global $db;
        if (!isset($db) || !is_object($db)) {
            return $status;
        }
        $table = defined('TABLE_PLUGIN_CONTROL') ? TABLE_PLUGIN_CONTROL : (defined('DB_PREFIX') ? DB_PREFIX . 'plugin_control' : 'plugin_control');
        foreach (['ZenCartMcp' => false, 'NuminixMcp' => true] as $key => $legacy) {
            $row = $db->Execute(
                'SELECT version, status FROM ' . $table . " WHERE unique_key = '" . $db->prepareInput($key) . "' LIMIT 1"
            );
            if (!$row || $row->EOF) {
                continue;
            }
            if ($legacy) {
                $status['legacy_installed'] = true;
                $status['legacy_active'] = ((int) $row->fields['status'] === 1);
                $status['legacy_version'] = (string) ($row->fields['version'] ?? '');
            } else {
                $status['installed'] = true;
                $status['active'] = ((int) $row->fields['status'] === 1);
                $status['version'] = (string) ($row->fields['version'] ?? '');
            }
        }
        return $status;
    }
}

if (!function_exists('zen_cart_mcp_core_available')) {
    /**
     * Is MCP for Zen Cart active, and optionally at least this version?
     *
     * When $detailed is true, return the status array plus availability and a
     * machine-readable reason instead of a boolean. No scalar return type is
     * declared because this file is shared with older storefront PHP versions.
     *
     * @return bool|array<string,mixed>
     */
    function zen_cart_mcp_core_available(?string $minimumVersion = null, bool $detailed = false)
    {
        $status = zen_cart_mcp_core_status();
        $available = false;
        $reason = 'available';
        if (!$status['installed']) {
            $reason = 'not_installed';
        } elseif (!$status['active']) {
            $reason = 'inactive';
        } elseif (empty($status['version'])) {
            $reason = 'version_missing';
        } elseif ($minimumVersion === null || $minimumVersion === '') {
            $available = true;
        } elseif (version_compare(ltrim((string) $status['version'], 'vV'), ltrim($minimumVersion, 'vV'), '>=')) {
            $available = true;
        } else {
            $reason = 'too_old';
        }

        if ($detailed) {
            return $status + [
                'available' => $available,
                'reason' => $available ? 'available' : $reason,
                'minimum_version' => $minimumVersion,
            ];
        }
        return $available;
    }
}

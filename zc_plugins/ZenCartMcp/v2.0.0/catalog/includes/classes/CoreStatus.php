<?php
/**
 * MCP for Zen Cart availability API for companion plugins.
 *
 * Zen Cart only registers this plugin's Catalog namespace while the core
 * plugin is enabled, so class_exists(CoreStatus::class) is itself a quick
 * active-core check. The procedural helpers in extra_configures delegate to
 * the same status shape for stores that prefer functions.
 */

namespace Zencart\Plugins\Catalog\ZenCartMcp;

final class CoreStatus
{
    public const PLUGIN_KEY = 'ZenCartMcp';
    public const LEGACY_PLUGIN_KEY = 'NuminixMcp';

    /** @return array{plugin_key:string,installed:bool,active:bool,version:?string,legacy_installed:bool,legacy_active:bool,legacy_version:?string} */
    public static function status(): array
    {
        $status = [
            'plugin_key' => self::PLUGIN_KEY,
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
        foreach ([self::PLUGIN_KEY => false, self::LEGACY_PLUGIN_KEY => true] as $key => $legacy) {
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

    /** Is MCP for Zen Cart active, and optionally at least this version? */
    public static function available(?string $minimumVersion = null): bool
    {
        $status = self::status();
        if (!$status['active'] || empty($status['version'])) {
            return false;
        }
        if ($minimumVersion === null || $minimumVersion === '') {
            return true;
        }
        return version_compare(ltrim((string) $status['version'], 'vV'), ltrim($minimumVersion, 'vV'), '>=');
    }
}

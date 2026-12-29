<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Writes /.well-known/mcp.json for public MCP discovery.
 */
final class WellKnownWriter
{
    public const RELATIVE_PATH = '.well-known/mcp.json';
    private const DIR_MODE = 0755;
    private const FILE_MODE = 0644;

    private const HTACCESS = <<<'HTACCESS'
# Auto-written by MCP for Zen Cart connector.
<Files "mcp.json">
    Require all granted
    Order allow,deny
    Allow from all
</Files>

HTACCESS;

    public static function buildPayload(string $endpointUrl, Security\AnonymousPolicy $policy): string
    {
        $payload = [
            'name' => defined('STORE_NAME') ? STORE_NAME : 'Zen Cart Store',
            'description' => 'Store-hosted MCP for catalog and customer service operations.',
            'endpoints' => [
                [
                    'type' => 'mcp',
                    'transport' => 'http',
                    'url' => $endpointUrl,
                    'auth' => 'none',
                ],
            ],
            'tools' => $policy->allowedTools(),
            'rate_limits' => [
                'per_ip_per_minute' => defined('ZEN_CART_MCP_PUBLIC_RATE_LIMIT_RPM') ? (int) ZEN_CART_MCP_PUBLIC_RATE_LIMIT_RPM : 30,
            ],
            'generator' => 'mcp-for-zen-cart',
        ];
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
    }

    /** @return list<array{path:string,status:string,detail?:string}> */
    public static function write(string $endpointUrl): array
    {
        $policy = new Security\AnonymousPolicy();
        $json = self::buildPayload($endpointUrl, $policy);
        $results = [];
        foreach (self::resolveTargets() as $target) {
            $results[] = self::writeOne($target, $json);
        }
        return $results;
    }

    /** @return list<array{path:string,status:string}> */
    public static function remove(): array
    {
        $results = [];
        foreach (self::resolveTargets() as $target) {
            $filePath = $target . '/.well-known/mcp.json';
            if (is_file($filePath)) {
                $results[] = ['path' => $filePath, 'status' => @unlink($filePath) ? 'removed' : 'failed'];
            }
        }
        return $results;
    }

    /** @return list<string> */
    private static function resolveTargets(): array
    {
        $targets = [];
        if (defined('DIR_FS_CATALOG')) {
            $catalog = rtrim(str_replace('\\', '/', (string) DIR_FS_CATALOG), '/');
            if ($catalog !== '' && is_dir($catalog)) {
                $targets[] = $catalog;
            }
        }
        $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', (string) $_SERVER['DOCUMENT_ROOT']), '/') : '';
        if ($docRoot !== '' && is_dir($docRoot) && !in_array($docRoot, $targets, true)) {
            $targets[] = $docRoot;
        }
        return $targets;
    }

    /** @return array{path:string,status:string,detail?:string} */
    private static function writeOne(string $baseDir, string $json): array
    {
        $wellKnownDir = $baseDir . '/.well-known';
        $filePath = $wellKnownDir . '/mcp.json';
        try {
            if (!is_dir($wellKnownDir)) {
                if (!@mkdir($wellKnownDir, self::DIR_MODE, true) && !is_dir($wellKnownDir)) {
                    return ['path' => $filePath, 'status' => 'failed', 'detail' => 'mkdir_failed'];
                }
            }
            if (is_file($filePath)) {
                $existing = @file_get_contents($filePath);
                if (is_string($existing) && $existing === $json) {
                    return ['path' => $filePath, 'status' => 'unchanged'];
                }
            }
            $tmp = $filePath . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $json) === false) {
                return ['path' => $filePath, 'status' => 'failed', 'detail' => 'write_failed'];
            }
            @chmod($tmp, self::FILE_MODE);
            if (!@rename($tmp, $filePath)) {
                @unlink($tmp);
                return ['path' => $filePath, 'status' => 'failed', 'detail' => 'rename_failed'];
            }
            $htaccessPath = $wellKnownDir . '/.htaccess';
            $existingHtaccess = is_file($htaccessPath) ? @file_get_contents($htaccessPath) : false;
            if ($existingHtaccess === false || str_contains((string) $existingHtaccess, 'Auto-written by MCP for Zen Cart connector.')) {
                if ($existingHtaccess !== self::HTACCESS) {
                    @file_put_contents($htaccessPath, self::HTACCESS);
                }
            }
            return ['path' => $filePath, 'status' => 'written'];
        } catch (\Throwable $e) {
            return ['path' => $filePath, 'status' => 'failed', 'detail' => $e->getMessage()];
        }
    }
}

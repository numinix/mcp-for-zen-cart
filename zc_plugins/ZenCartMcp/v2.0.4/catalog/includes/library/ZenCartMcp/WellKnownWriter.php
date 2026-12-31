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
</Files>

HTACCESS;

    private const LEGACY_HTACCESS = <<<'HTACCESS'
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
            if (!is_file($filePath)) {
                continue;
            }
            $htaccessPath = $target . '/.well-known/.htaccess';
            $htaccess = is_file($htaccessPath) ? @file_get_contents($htaccessPath) : false;
            if ($htaccess === self::HTACCESS || $htaccess === self::LEGACY_HTACCESS) {
                @unlink($htaccessPath);
            }
            $existing = @file_get_contents($filePath);
            $data = is_string($existing) ? json_decode($existing, true) : null;
            if (!is_array($data)) {
                $results[] = ['path' => $filePath, 'status' => 'skipped_invalid_json'];
                continue;
            }
            if (!self::hasForeignDiscoveryData($data)) {
                $results[] = ['path' => $filePath, 'status' => @unlink($filePath) ? 'removed' : 'failed'];
                continue;
            }
            unset($data['mcp_for_zen_cart']);
            if (isset($data['endpoints']) && is_array($data['endpoints'])) {
                $data['endpoints'] = array_values(array_filter(
                    $data['endpoints'],
                    static fn($endpoint): bool => !is_array($endpoint) || !self::isOurEndpointUrl((string) ($endpoint['url'] ?? ''))
                ));
            }
            if (isset($data['tools']) && is_array($data['tools'])) {
                $data['tools'] = array_values(array_diff($data['tools'], self::ourToolNames()));
            }
            if (($data['generator'] ?? '') === 'mcp-for-zen-cart') {
                unset($data['generator'], $data['rate_limits'], $data['tools']);
            }
            if (!self::hasForeignDiscoveryData($data)) {
                $results[] = ['path' => $filePath, 'status' => @unlink($filePath) ? 'removed' : 'failed'];
                continue;
            }
            $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $results[] = is_string($json) ? self::writeJsonFile($filePath, $json) : ['path' => $filePath, 'status' => 'failed', 'detail' => 'encode_failed'];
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
                if (is_string($existing)) {
                    $json = self::mergePayload($filePath, $existing, $json);
                    if ($json === null) {
                        return ['path' => $filePath, 'status' => 'skipped_invalid_json'];
                    }
                    if ($existing === $json) {
                        return ['path' => $filePath, 'status' => 'unchanged'];
                    }
                }
            }
            $result = self::writeJsonFile($filePath, $json);
            if ($result['status'] !== 'written') {
                return $result;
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

    private static function mergePayload(string $path, string $existingJson, string $mcpJson): ?string
    {
        $existing = json_decode($existingJson, true);
        $ours = json_decode($mcpJson, true);
        if ($existingJson === '' || $existing === null) {
            if (trim($existingJson) === '') {
                return $mcpJson;
            }
            error_log('MCP discovery merge skipped invalid JSON: ' . $path);
            return null;
        }
        if (!is_array($existing) || !is_array($ours)) {
            return $mcpJson;
        }
        if (!self::hasForeignDiscoveryData($existing)) {
            return $mcpJson;
        }

        $merged = $existing;
        $merged['mcp_for_zen_cart'] = $ours;
        $endpoints = [];
        if (isset($merged['endpoints']) && is_array($merged['endpoints'])) {
            foreach ($merged['endpoints'] as $endpoint) {
                if (is_array($endpoint) && !self::isOurEndpointUrl((string) ($endpoint['url'] ?? ''))) {
                    $endpoints[] = $endpoint;
                }
            }
        }
        if (isset($ours['endpoints']) && is_array($ours['endpoints'])) {
            foreach ($ours['endpoints'] as $endpoint) {
                $endpoints[] = $endpoint;
            }
        }
        $merged['endpoints'] = $endpoints;
        $tools = isset($merged['tools']) && is_array($merged['tools']) ? $merged['tools'] : [];
        $merged['tools'] = array_values(array_unique(array_merge($tools, self::ourToolNames())));
        return json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: null;
    }

    private static function hasForeignDiscoveryData(array $data): bool
    {
        if (isset($data['endpoints']) && is_array($data['endpoints'])) {
            foreach ($data['endpoints'] as $endpoint) {
                if (is_array($endpoint) && !self::isOurEndpointUrl((string) ($endpoint['url'] ?? ''))) {
                    return true;
                }
            }
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, ['name', 'description', 'endpoints', 'tools', 'rate_limits', 'generator', 'mcp_for_zen_cart'], true)) {
                return true;
            }
        }
        return false;
    }

    private static function isOurEndpointUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        $filename = basename(is_string($path) && $path !== '' ? $path : $url);
        $ourFilenames = ['zen_cart_mcp.php', 'numinix_mcp.php'];
        if (defined('ZEN_CART_MCP_ENDPOINT_PATH')) {
            $configured = basename(ltrim((string) ZEN_CART_MCP_ENDPOINT_PATH, '/'));
            if ($configured !== '' && !in_array($configured, $ourFilenames, true)) {
                $ourFilenames[] = $configured;
            }
        }
        return in_array($filename, $ourFilenames, true);
    }

    /** @return list<string> */
    private static function ourToolNames(): array
    {
        return (new Security\AnonymousPolicy())->allowedTools();
    }

    /** @return array{path:string,status:string,detail?:string} */
    private static function writeJsonFile(string $filePath, string $json): array
    {
        $tmp = $filePath . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $json) === false) {
            return ['path' => $filePath, 'status' => 'failed', 'detail' => 'write_failed'];
        }
        @chmod($tmp, self::FILE_MODE);
        if (!@rename($tmp, $filePath)) {
            @unlink($tmp);
            return ['path' => $filePath, 'status' => 'failed', 'detail' => 'rename_failed'];
        }
        return ['path' => $filePath, 'status' => 'written'];
    }
}

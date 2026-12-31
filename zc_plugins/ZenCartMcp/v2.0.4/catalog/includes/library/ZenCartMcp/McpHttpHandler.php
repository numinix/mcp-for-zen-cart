<?php
declare(strict_types=1);

namespace ZenCartMcp;

use ZenCartMcp\Security\AuditWriter;
use ZenCartMcp\Security\ConfirmToken;
use ZenCartMcp\Security\RateLimiter;
use ZenCartMcp\Security\ScopePolicy;

/**
 * HTTP entry-point handler for catalog-root zen_cart_mcp.php shim.
 */
final class McpHttpHandler
{
    public static function handleRequest(): void
    {
        if (!defined('ZEN_CART_MCP_ENABLED') || ZEN_CART_MCP_ENABLED !== 'true') {
            self::jsonResponse(503, ['error' => 'mcp_disabled']);
        }

        header('Content-Type: application/json; charset=utf-8');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            self::jsonResponse(405, ['error' => 'method_not_allowed']);
        }

        $raw = file_get_contents('php://input') ?: '';
        $envelope = json_decode($raw, true);
        if (!is_array($envelope)) {
            self::jsonResponse(400, ['error' => 'invalid_json']);
        }
        if (array_key_exists('params', $envelope) && !is_array($envelope['params'])) {
            self::jsonResponse(400, ['error' => 'invalid_params']);
        }

        global $db;
        $rateLimiter = new RateLimiter($db);
        $audit = new AuditWriter($db);
        $confirm = new ConfirmToken($db);
        $scopePolicy = new ScopePolicy();
        $tokenStore = new TokenStore($db);

        $anonymous = self::isAnonymousRequest();
        $token = null;
        $scope = 'readonly';

        if (!$anonymous) {
            $rawToken = self::extractBearerToken();
            if ($rawToken === null) {
                self::jsonResponse(401, ['error' => 'missing_bearer_token']);
            }
            $token = $tokenStore->verify($rawToken);
            if ($token === null) {
                self::jsonResponse(401, ['error' => 'invalid_token']);
            }
            $scope = (string) $token['scope'];
            $rpm = defined('ZEN_CART_MCP_RATE_LIMIT_RPM') ? (int) ZEN_CART_MCP_RATE_LIMIT_RPM : 120;
            self::enforceRateLimit($rateLimiter, 'token:' . $token['token_prefix'], $rpm);
        } else {
            $rpm = defined('ZEN_CART_MCP_PUBLIC_RATE_LIMIT_RPM') ? (int) ZEN_CART_MCP_PUBLIC_RATE_LIMIT_RPM : 30;
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            self::enforceRateLimit($rateLimiter, 'anon:' . $ip, $rpm);
        }

        $dryRunGlobal = defined('ZEN_CART_MCP_DRY_RUN') && ZEN_CART_MCP_DRY_RUN === 'true';
        $dryRunArg = isset($envelope['params']['arguments']['dry_run'])
            ? (bool) $envelope['params']['arguments']['dry_run']
            : null;
        $dryRun = $dryRunArg ?? $dryRunGlobal;
        $shopperCustomersId = null;
        if ($scope === 'chatbot' && !$anonymous) {
            $claim = self::extractShopperIdentityClaim($envelope);
            if ($claim !== null) {
                $shopperCustomersId = self::verifyShopperIdentityClaim($claim, (string) $rawToken);
            }
            unset($envelope['params']['arguments']['customer_identity']);
        }

        $ctx = new ToolContext(
            $token,
            $scope,
            $dryRun,
            $anonymous,
            $audit,
            $confirm,
            $scopePolicy,
            $db,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            $shopperCustomersId
        );

        ToolRegistry::resetBuiltFlag();
        $server = new JsonRpcServer(new ToolRegistry());
        $response = $server->handle($envelope, $ctx);
        if ($response === null) {
            http_response_code(204);
            exit;
        }
        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private static function enforceRateLimit(RateLimiter $rateLimiter, string $bucketKey, int $rpm): void
    {
        try {
            $rateLimiter->hit($bucketKey, $rpm);
        } catch (ToolException $e) {
            self::jsonResponse(429, ['error' => 'rate_limited']);
        }
    }

    public static function endpointUrl(): string
    {
        $path = defined('ZEN_CART_MCP_ENDPOINT_PATH') ? ZEN_CART_MCP_ENDPOINT_PATH : 'zen_cart_mcp.php';
        $path = ltrim($path, '/');
        $server = '';
        foreach (['HTTPS_CATALOG_SERVER', 'HTTP_CATALOG_SERVER', 'HTTPS_SERVER', 'HTTP_SERVER'] as $constant) {
            if (defined($constant) && constant($constant) !== '') {
                $server = (string) constant($constant);
                break;
            }
        }
        if ($server === '' && !empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $server = $scheme . '://' . (string) $_SERVER['HTTP_HOST'];
        }
        $catalog = defined('DIR_WS_CATALOG') ? DIR_WS_CATALOG : '/';
        return rtrim($server, '/') . rtrim($catalog, '/') . '/' . $path;
    }

    private static function isAnonymousRequest(): bool
    {
        if (!defined('ZEN_CART_MCP_PUBLIC_ENABLED') || ZEN_CART_MCP_PUBLIC_ENABLED !== 'true') {
            return false;
        }
        return self::extractBearerToken() === null;
    }

    /**
     * Trusted chatbot integrations bind a browser session to a customer by
     * signing the id with the same bearer token. Operators do not need this
     * header/argument; chatbot customer/order/email tools enforce it.
     */
    /** @param array<string, mixed> $envelope */
    private static function extractShopperIdentityClaim(array $envelope): ?string
    {
        $claim = (string) ($_SERVER['HTTP_X_MCP_CUSTOMER_IDENTITY'] ?? '');
        if ($claim !== '') {
            return $claim;
        }
        $params = is_array($envelope['params'] ?? null) ? $envelope['params'] : [];
        if (array_key_exists('customer_identity', $params)) {
            return is_string($params['customer_identity']) ? $params['customer_identity'] : '';
        }
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        if (array_key_exists('customer_identity', $arguments)) {
            return is_string($arguments['customer_identity']) ? $arguments['customer_identity'] : '';
        }
        return null;
    }

    private static function verifyShopperIdentityClaim(string $claim, string $rawToken): int
    {
        if (!preg_match('/^(\d{1,10})\.([a-f0-9]{64})$/i', trim($claim), $m)) {
            self::jsonResponse(403, ['error' => 'invalid_shopper_identity']);
        }
        $customersId = (int) $m[1];
        $expected = hash_hmac('sha256', 'customer:' . $customersId, $rawToken);
        if ($customersId < 1 || !hash_equals($expected, strtolower($m[2]))) {
            self::jsonResponse(403, ['error' => 'invalid_shopper_identity']);
        }
        return $customersId;
    }

    private static function extractBearerToken(): ?string
    {
        $candidates = [
            $_SERVER['HTTP_AUTHORIZATION'] ?? '',
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
            $_SERVER['HTTP_X_MCP_AUTHORIZATION'] ?? '',
        ];
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    $lower = strtolower((string) $name);
                    if ($lower === 'authorization' || $lower === 'x-mcp-authorization') {
                        $candidates[] = (string) $value;
                    }
                }
            }
        }
        foreach ($candidates as $header) {
            if (preg_match('/^Bearer\s+(\S+)/i', (string) $header, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    /** @param array<string, mixed> $body */
    private static function jsonResponse(int $code, array $body): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

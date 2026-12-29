<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * MCP client config snippet builders for admin copy-paste.
 */
final class SnippetBuilder
{
    public function __construct(
        private readonly string $endpointUrl,
        private readonly string $storeKey = 'store',
    ) {
    }

    public function buildServerKey(?string $displayName = null): string
    {
        $slug = $this->slugify($displayName ?? $this->storeKey);
        return 'zen-cart-mcp-' . ($slug !== '' ? $slug : 'store');
    }

    /** @return array<string, mixed> */
    public function buildHttpBlock(string $rawToken, ?string $transportType = null): array
    {
        $block = [
            'url' => $this->endpointUrl,
            'headers' => [
                'Authorization' => 'Bearer ' . $rawToken,
                'X-MCP-Authorization' => 'Bearer ' . $rawToken,
            ],
        ];
        if ($transportType !== null) {
            $block = ['type' => $transportType] + $block;
        }
        return $block;
    }

    public function buildCursorSnippet(string $rawToken, ?string $displayName = null): string
    {
        $key = $this->buildServerKey($displayName);
        return json_encode([
            'mcpServers' => [$key => $this->buildHttpBlock($rawToken)],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function buildClaudeSnippet(string $rawToken, ?string $displayName = null): string
    {
        $key = $this->buildServerKey($displayName);
        return json_encode([
            'mcpServers' => [$key => $this->buildHttpBlock($rawToken, 'http')],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function buildClineSnippet(string $rawToken, ?string $displayName = null): string
    {
        $key = $this->buildServerKey($displayName);
        return json_encode([
            'mcpServers' => [
                $key => $this->buildHttpBlock($rawToken, 'streamableHttp') + [
                    'disabled' => false,
                    'autoApprove' => [],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function buildContinueSnippet(string $rawToken, ?string $displayName = null): string
    {
        $key = $this->buildServerKey($displayName);
        $token = self::yamlSingleQuoted('Bearer ' . $rawToken);
        $nl = chr(10);
        return '# Add under mcpServers in Continue config.yaml' . $nl
            . 'mcpServers:' . $nl
            . '  - name: ' . self::yamlSingleQuoted($key) . $nl
            . '    type: streamable-http' . $nl
            . '    url: ' . self::yamlSingleQuoted($this->endpointUrl) . $nl
            . '    requestOptions:' . $nl
            . '      headers:' . $nl
            . '        Authorization: ' . $token . $nl
            . '        X-MCP-Authorization: ' . $token;
    }

    public function buildCurlSnippet(string $rawToken): string
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]);
        return 'curl -sS -X POST "' . $this->endpointUrl . '" '
            . '-H "Content-Type: application/json" '
            . '-H "Authorization: Bearer ' . $rawToken . '" '
            . '-H "X-MCP-Authorization: Bearer ' . $rawToken . '" '
            . '-d \'' . $body . '\'';
    }

    private static function yamlSingleQuoted(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function slugify(string $name): string
    {
        $s = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? '');
        return trim(preg_replace('/-+/', '-', $s) ?? '', '-');
    }
}

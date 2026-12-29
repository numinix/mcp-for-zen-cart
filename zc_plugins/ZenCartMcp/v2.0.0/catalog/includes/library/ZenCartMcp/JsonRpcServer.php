<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * MCP JSON-RPC 2.0 handler (protocol 2024-11-05).
 */
final class JsonRpcServer
{
    public const PROTOCOL_VERSION = '2024-11-05';
    public const SERVER_NAME = 'zen-cart-mcp';
    public const SERVER_VERSION = '2.0.0';

    public function __construct(
        private readonly ToolRegistry $registry,
    ) {
    }

    /** @param array<string, mixed> $envelope */
    public function handle(array $envelope, ToolContext $ctx): ?array
    {
        $jsonrpc = $envelope['jsonrpc'] ?? null;
        $method = $envelope['method'] ?? null;
        $id = $envelope['id'] ?? null;
        $params = $envelope['params'] ?? [];
        if (!is_array($params)) {
            $params = [];
        }
        if ($jsonrpc !== '2.0' || !is_string($method)) {
            return $this->error($id, -32600, 'invalid_request');
        }

        $isNotification = !array_key_exists('id', $envelope);

        try {
            switch ($method) {
                case 'initialize':
                    return $isNotification ? null : $this->success($id, $this->initializePayload());

                case 'notifications/initialized':
                case 'initialized':
                    return null;

                case 'ping':
                    return $isNotification ? null : $this->success($id, ['ok' => true, 'ts' => time()]);

                case 'tools/list':
                    if ($isNotification) {
                        return null;
                    }
                    $anonymousPolicy = new \ZenCartMcp\Security\AnonymousPolicy();
                    $tools = $this->registry->descriptors($ctx);
                    $tools = array_values(array_filter(
                        $tools,
                        static function (array $d) use ($ctx, $anonymousPolicy): bool {
                            if ($ctx->anonymous) {
                                return $anonymousPolicy->isAllowed((string) ($d['name'] ?? ''));
                            }
                            if (empty($d['mutates'])) {
                                return true;
                            }
                            return $ctx->scopePolicy->canSeeMutatingTool(
                                $ctx->scope,
                                (string) ($d['name'] ?? '')
                            );
                        }
                    ));
                    return $this->success($id, ['tools' => $tools]);

                case 'tools/call':
                    return $this->handleToolsCall($id, $params, $ctx, $isNotification);

                default:
                    return $isNotification ? null : $this->error($id, -32601, 'method_not_found', ['method' => $method]);
            }
        } catch (\Throwable $e) {
            if ($isNotification) {
                return null;
            }
            return $this->error($id, -32603, 'internal_error', ['message' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $params */
    private function handleToolsCall(mixed $id, array $params, ToolContext $ctx, bool $isNotification): ?array
    {
        $name = isset($params['name']) ? (string) $params['name'] : '';
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        if ($name === '') {
            return $isNotification ? null : $this->error($id, -32602, 'invalid_params', ['reason' => 'missing_name']);
        }

        if ($ctx->anonymous && !(new \ZenCartMcp\Security\AnonymousPolicy())->isAllowed($name)) {
            return $isNotification ? null : $this->error($id, -32601, 'tool_not_found', ['name' => $name]);
        }

        $tool = $this->registry->get($name);
        if ($tool === null || (!$ctx->anonymous && !$ctx->scopePolicy->canUseTool($ctx->scope, $name))) {
            return $isNotification ? null : $this->error($id, -32601, 'tool_not_found', ['name' => $name]);
        }

        try {
            if ($tool->isMutating()) {
                $ctx->requireMutationAllowed($name);
            }
            $ctx->scopePolicy->assertMinimumScope($ctx->scope, $tool->requiredScope());

            $result = $tool->execute($ctx, $args);
            $ctx->audit->log(
                $ctx->anonymous ? null : $ctx->tokenPrefix(),
                $name,
                $args,
                'ok',
                null,
                $ctx->dryRun,
                $ctx->clientIp
            );
            if ($isNotification) {
                return null;
            }
            return $this->success($id, [
                'content' => [
                    ['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)],
                ],
                'structuredContent' => $result,
                'isError' => false,
            ]);
        } catch (ToolException $e) {
            $ctx->audit->log(
                $ctx->anonymous ? null : $ctx->tokenPrefix(),
                $name,
                $args,
                'error',
                $e->getMessage(),
                $ctx->dryRun,
                $ctx->clientIp
            );
            if ($isNotification) {
                return null;
            }
            return $this->success($id, [
                'content' => [
                    ['type' => 'text', 'text' => json_encode(['error' => $e->getMessage(), 'detail' => $e->detail()], JSON_PRETTY_PRINT)],
                ],
                'structuredContent' => ['error' => $e->getMessage(), 'detail' => $e->detail()],
                'isError' => true,
            ]);
        } catch (\Throwable $e) {
            // A broken tool or extension enrichment must not terminate the JSON-RPC
            // endpoint. Return a tool-level MCP error and keep other tools usable.
            try {
                $ctx->audit->log(
                    $ctx->anonymous ? null : $ctx->tokenPrefix(),
                    $name,
                    $args,
                    'error',
                    'tool_internal_error',
                    $ctx->dryRun,
                    $ctx->clientIp
                );
            } catch (\Throwable $ignored) {
            }
            error_log('MCP for Zen Cart tool execution failed [' . $name . ']: ' . $e->getMessage());
            if ($isNotification) {
                return null;
            }
            $payload = ['error' => 'tool_internal_error'];
            return $this->success($id, [
                'content' => [
                    ['type' => 'text', 'text' => json_encode($payload, JSON_PRETTY_PRINT)],
                ],
                'structuredContent' => $payload,
                'isError' => true,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function initializePayload(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
        ];
    }

    /** @param array<string, mixed> $result */
    private function success(mixed $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @param array<string, mixed> $data */
    private function error(mixed $id, int $code, string $message, array $data = []): array
    {
        $err = ['code' => $code, 'message' => $message];
        if ($data !== []) {
            $err['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $err];
    }
}

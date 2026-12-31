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
    public const SERVER_VERSION = '2.0.4';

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
            error_log('MCP for Zen Cart JSON-RPC failure [' . $method . ']: ' . $e->getMessage());
            return $this->error($id, -32603, 'internal_error');
        }
    }

    /** @param array<string, mixed> $params */
    private function handleToolsCall(mixed $id, array $params, ToolContext $ctx, bool $isNotification): ?array
    {
        if (isset($params['name']) && !is_string($params['name'])) {
            return $isNotification ? null : $this->error($id, -32602, 'invalid_params', ['reason' => 'name_must_be_string']);
        }
        $name = isset($params['name']) ? $params['name'] : '';
        if (isset($params['arguments']) && !is_array($params['arguments'])) {
            return $isNotification ? null : $this->error($id, -32602, 'invalid_params', ['reason' => 'arguments_must_be_object']);
        }
        $args = isset($params['arguments']) ? $params['arguments'] : [];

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
            $this->assertValidArguments($tool, $args);
            $this->enforceShopperIdentity($tool, $args, $ctx);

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

    /** @param array<string, mixed> $args */
    private function assertValidArguments(Tool $tool, array $args): void
    {
        $schema = $tool->inputSchema();
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        foreach ($required as $field) {
            $field = (string) $field;
            if (!array_key_exists($field, $args) || $args[$field] === null) {
                throw new ToolException('missing_required_argument', 400, ['argument' => $field]);
            }
        }

        foreach ($properties as $field => $definition) {
            if (!array_key_exists($field, $args) || $args[$field] === null || !is_array($definition)) {
                continue;
            }
            $value = $args[$field];
            $type = $definition['type'] ?? null;
            if ($type !== null && !$this->argumentMatchesType($value, $type)) {
                throw new ToolException('invalid_argument_type', 400, [
                    'argument' => (string) $field,
                    'expected' => is_array($type) ? implode('|', $type) : (string) $type,
                ]);
            }
            if (isset($definition['enum']) && is_array($definition['enum']) && !in_array($value, $definition['enum'], true)) {
                throw new ToolException('invalid_argument_value', 400, ['argument' => (string) $field]);
            }
        }
    }

    private function argumentMatchesType(mixed $value, mixed $type): bool
    {
        foreach ((array) $type as $candidate) {
            $matches = match ($candidate) {
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'string' => is_string($value),
                'boolean' => is_bool($value),
                'array' => is_array($value),
                'object' => is_array($value),
                'null' => $value === null,
                default => true,
            };
            if ($matches) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $args */
    private function enforceShopperIdentity(Tool $tool, array $args, ToolContext $ctx): void
    {
        if ($ctx->scope !== 'chatbot' || $ctx->anonymous) {
            return;
        }

        if (isset($args['customers_id']) && (int) $args['customers_id'] > 0) {
            $ctx->assertShopperCustomer((int) $args['customers_id']);
        }
        if (isset($args['customer_id']) && (int) $args['customer_id'] > 0) {
            $ctx->assertShopperCustomer((int) $args['customer_id']);
        }
        if (isset($args['orders_id']) && (int) $args['orders_id'] > 0) {
            $ctx->assertShopperCustomer($this->orderCustomerId((int) $args['orders_id']));
        }
        if (isset($args['order_number']) && (int) $args['order_number'] > 0) {
            $ctx->assertShopperCustomer($this->orderCustomerId((int) $args['order_number']));
        }

        if ($tool instanceof ShopperTool) {
            $options = $tool->shopperOptions();
            if (!empty($options['login']) || !empty($options['identity'])) {
                $ctx->requireShopperIdentity();
            }
            $identity = $options['identity'] ?? [];
            if (is_array($identity)) {
                foreach ($identity as $argument => $field) {
                    if ($field === 'customers_id' && isset($args[$argument])) {
                        $ctx->assertShopperCustomer((int) $args[$argument]);
                    }
                    if (in_array($field, ['email', 'first_name', 'last_name'], true)) {
                        $this->assertShopperProfileField($ctx, (string) $field, (string) ($args[$argument] ?? ''));
                    }
                }
            }
        }

        $emailBoundTools = [
            'customer.find',
            'customer.password.reset',
            'email.verification.send',
            'email.verification.verify',
        ];
        if (in_array($tool->name(), $emailBoundTools, true)) {
            $value = $tool->name() === 'customer.find'
                ? (string) ($args['query'] ?? '')
                : (string) ($args['email'] ?? '');
            $this->assertShopperEmailOrQuery($ctx, $value, $tool->name() === 'customer.find');
        }
    }

    private function orderCustomerId(int $ordersId): int
    {
        $row = $GLOBALS['db']->Execute(
            'SELECT customers_id FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        return $row->EOF ? 0 : (int) $row->fields['customers_id'];
    }

    private function assertShopperEmailOrQuery(ToolContext $ctx, string $value, bool $allowCustomerId): void
    {
        $customersId = $ctx->requireShopperIdentity();
        $row = $GLOBALS['db']->Execute(
            'SELECT customers_id, customers_email_address FROM ' . TABLE_CUSTOMERS . '
              WHERE customers_id = ' . $customersId . ' LIMIT 1'
        );
        $claimedEmail = $row->EOF ? '' : strtolower((string) $row->fields['customers_email_address']);
        $normalized = strtolower(trim($value));
        $matches = $normalized !== '' && hash_equals($claimedEmail, $normalized);
        if ($allowCustomerId && preg_match('/^\d+$/', $normalized)) {
            $matches = (int) $normalized === $customersId;
        }
        if (!$matches) {
            throw new ToolException('shopper_identity_mismatch', 403);
        }
    }

    private function assertShopperProfileField(ToolContext $ctx, string $field, string $value): void
    {
        $customersId = $ctx->requireShopperIdentity();
        $column = match ($field) {
            'email' => 'customers_email_address',
            'first_name' => 'customers_firstname',
            'last_name' => 'customers_lastname',
            default => '',
        };
        if ($column === '') {
            return;
        }
        $row = $GLOBALS['db']->Execute(
            'SELECT ' . $column . ' FROM ' . TABLE_CUSTOMERS . '
              WHERE customers_id = ' . $customersId . ' LIMIT 1'
        );
        $claimed = $row->EOF ? '' : strtolower((string) $row->fields[$column]);
        if (!hash_equals($claimed, strtolower(trim($value)))) {
            throw new ToolException('shopper_identity_mismatch', 403);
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

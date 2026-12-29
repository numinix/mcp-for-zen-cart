<?php
declare(strict_types=1);

use ZenCartMcp\AbstractTool;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

final class ExampleOrderNoteAddTool extends AbstractTool
{
    public function name(): string
    {
        return 'example.order_note.add';
    }

    public function description(): string
    {
        return 'Mutation example: add a private order-history note after dry-run confirmation.';
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'comment' => ['type' => 'string'],
            'confirm_token' => ['type' => 'string'],
        ], ['orders_id', 'comment']);
    }

    public function requiredScope(): string
    {
        return 'operator';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $ordersId = (int) ($args['orders_id'] ?? 0);
        $comment = trim((string) ($args['comment'] ?? ''));
        if ($ordersId <= 0 || $comment === '') {
            throw new ToolException('invalid_arguments', 400);
        }
        $payload = ['orders_id' => $ordersId, 'comment' => $comment];

        if ($ctx->dryRun) {
            return [
                'dry_run' => true,
                'would_add_note' => $payload,
                'confirm_token' => $ctx->confirm->mint($this->name(), $payload, $ctx->tokenPrefix()),
            ];
        }

        $ctx->requireConfirmToken($this->name(), $payload, $args['confirm_token'] ?? null);

        global $db;
        $order = $db->Execute(
            'SELECT orders_status FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }
        $db->Execute(
            'INSERT INTO ' . TABLE_ORDERS_STATUS_HISTORY . '
                (orders_id, orders_status_id, date_added, customer_notified, comments)
             VALUES (
                ' . $ordersId . ',
                ' . (int) $order->fields['orders_status'] . ',
                NOW(),
                -1,
                \'' . $db->prepareInput($comment) . '\'
             )'
        );
        return ['ok' => true, 'orders_id' => $ordersId];
    }
}

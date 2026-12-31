<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Orders;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\OrderService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

final class OrderSearchTool extends AbstractTool
{
    public function name(): string { return 'order.search'; }
    public function description(): string { return 'Search orders by ID, email, name, status, or date range.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'email' => ['type' => 'string'],
            'customers_name' => ['type' => 'string'],
            'orders_status' => ['type' => 'integer'],
            'date_from' => ['type' => 'string'],
            'date_to' => ['type' => 'string'],
            'limit' => ['type' => 'integer'],
        ]);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $svc = new OrderService();
        return ['orders' => $svc->searchOrders($args, (int) ($args['limit'] ?? 25))];
    }
}

final class OrderGetTool extends AbstractTool
{
    public function name(): string { return 'order.get'; }
    public function description(): string { return 'Get full order snapshot including lines, totals, and status history.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['orders_id' => ['type' => 'integer']], ['orders_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        return (new OrderService())->getOrder((int) $args['orders_id']);
    }
}

final class OrderCommentAddTool extends AbstractTool
{
    public function name(): string { return 'order.comment.add'; }
    public function description(): string { return 'Add an admin-visible comment to an order.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'comment' => ['type' => 'string'],
            'orders_status' => ['type' => 'integer'],
        ], ['orders_id', 'comment']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $svc = new OrderService();
        $svc->assertOrderEditable((int) $args['orders_id'], $ctx->scope, !empty($args['force']));
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_add_comment' => $args['comment']];
        }
        $svc->addComment((int) $args['orders_id'], (string) $args['comment'], (int) ($args['orders_status'] ?? 0));
        return ['ok' => true];
    }
}

final class OrderStatusSetTool extends AbstractTool
{
    public function name(): string { return 'order.status.set'; }
    public function description(): string { return 'Change order status with optional comment and customer notification.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'orders_status' => ['type' => 'integer'],
            'comment' => ['type' => 'string'],
            'notify_customer' => ['type' => 'boolean'],
            'force' => ['type' => 'boolean'],
        ], ['orders_id', 'orders_status']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $service = new OrderService();
        $service->assertOrderEditable((int) $args['orders_id'], $ctx->scope, !empty($args['force']));
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_set_status' => (int) $args['orders_status']];
        }
        $result = $service->setStatus(
            (int) $args['orders_id'],
            (int) $args['orders_status'],
            isset($args['comment']) ? (string) $args['comment'] : null,
            !empty($args['notify_customer']),
            !empty($args['force'])
        );
        return ['ok' => true] + $result;
    }
}

final class OrderLineAddTool extends AbstractTool
{
    public function name(): string { return 'order.line.add'; }
    public function description(): string { return 'Add a product line to an order and recalculate totals.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'products_id' => ['type' => 'integer'],
            'quantity' => ['type' => 'number'],
            'price' => ['type' => 'number'],
            'force' => ['type' => 'boolean'],
        ], ['orders_id', 'products_id', 'quantity']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $svc = new OrderService();
        $svc->assertOrderEditable((int) $args['orders_id'], $ctx->scope, !empty($args['force']));
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_add' => $args];
        }
        $opId = $svc->addLine((int) $args['orders_id'], (int) $args['products_id'], (float) $args['quantity'], isset($args['price']) ? (float) $args['price'] : null);
        return ['ok' => true, 'orders_products_id' => $opId];
    }
}

final class OrderLineUpdateTool extends AbstractTool
{
    public function name(): string { return 'order.line.update'; }
    public function description(): string { return 'Update quantity or price on an order line.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_products_id' => ['type' => 'integer'],
            'quantity' => ['type' => 'number'],
            'price' => ['type' => 'number'],
            'force' => ['type' => 'boolean'],
        ], ['orders_products_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        global $db;
        $row = $db->Execute(
            'SELECT orders_id FROM ' . TABLE_ORDERS_PRODUCTS . ' WHERE orders_products_id = ' . (int) $args['orders_products_id'] . ' LIMIT 1'
        );
        if ($row->EOF) {
            throw new ToolException('order_line_not_found', 404);
        }
        $force = !empty($args['force']);
        if ($force && $ctx->scope !== 'admin') {
            throw new ToolException('insufficient_scope', 403, ['required' => 'admin', 'actual' => $ctx->scope]);
        }
        $service = new OrderService();
        $service->assertOrderEditable((int) $row->fields['orders_id'], $ctx->scope, $force);
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_update' => $args];
        }
        $service->updateLine(
            (int) $args['orders_products_id'],
            isset($args['quantity']) ? (float) $args['quantity'] : null,
            isset($args['price']) ? (float) $args['price'] : null
        );
        return ['ok' => true];
    }
}

final class OrderLineRemoveTool extends AbstractTool
{
    public function name(): string { return 'order.line.remove'; }
    public function description(): string { return 'Remove a product line from an order.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_products_id' => ['type' => 'integer'],
            'confirm_token' => ['type' => 'string'],
            'force' => ['type' => 'boolean'],
        ], ['orders_products_id', 'confirm_token']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        global $db;
        $row = $db->Execute(
            'SELECT orders_id FROM ' . TABLE_ORDERS_PRODUCTS . ' WHERE orders_products_id = ' . (int) $args['orders_products_id'] . ' LIMIT 1'
        );
        if ($row->EOF) {
            throw new ToolException('order_line_not_found', 404);
        }
        $force = !empty($args['force']);
        if ($force && $ctx->scope !== 'admin') {
            throw new ToolException('insufficient_scope', 403, ['required' => 'admin', 'actual' => $ctx->scope]);
        }
        $service = new OrderService();
        $service->assertOrderEditable((int) $row->fields['orders_id'], $ctx->scope, $force);
        $payload = ['orders_products_id' => (int) $args['orders_products_id']];
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_remove' => $payload];
        }
        $ctx->requireConfirmToken($this->name(), $payload, $args['confirm_token'] ?? null);
        $service->removeLine((int) $args['orders_products_id']);
        return ['ok' => true];
    }
}

final class OrderTotalsRecalculateTool extends AbstractTool
{
    public function name(): string { return 'order.totals.recalculate'; }
    public function description(): string { return 'Recalculate order subtotal, tax, and total.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema(['orders_id' => ['type' => 'integer'], 'force' => ['type' => 'boolean']], ['orders_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $force = !empty($args['force']);
        if ($force && $ctx->scope !== 'admin') {
            throw new ToolException('insufficient_scope', 403, ['required' => 'admin', 'actual' => $ctx->scope]);
        }
        $service = new OrderService();
        $service->assertOrderEditable((int) $args['orders_id'], $ctx->scope, $force);
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_recalculate' => (int) $args['orders_id']];
        }
        $totals = $service->recalculateTotals((int) $args['orders_id']);
        return ['ok' => true, 'totals' => $totals];
    }
}

final class OrderAddressBillingUpdateTool extends AbstractTool
{
    public function name(): string { return 'order.address.billing.update'; }
    public function description(): string { return 'Update whitelisted billing address fields on an order.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'fields' => ['type' => 'object'],
            'force' => ['type' => 'boolean'],
        ], ['orders_id', 'fields']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $svc = new OrderService();
        $svc->assertOrderEditable((int) $args['orders_id'], $ctx->scope, !empty($args['force']));
        $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_update' => $fields];
        }
        $svc->updateBilling((int) $args['orders_id'], $fields);
        return ['ok' => true];
    }
}

final class OrderAddressShippingUpdateTool extends AbstractTool
{
    public function name(): string { return 'order.address.shipping.update'; }
    public function description(): string { return 'Update whitelisted shipping address fields on an order.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'fields' => ['type' => 'object'],
            'force' => ['type' => 'boolean'],
        ], ['orders_id', 'fields']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $svc = new OrderService();
        $svc->assertOrderEditable((int) $args['orders_id'], $ctx->scope, !empty($args['force']));
        $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_update' => $fields];
        }
        $svc->updateShipping((int) $args['orders_id'], $fields);
        return ['ok' => true];
    }
}

final class OrderContactUpdateTool extends AbstractTool
{
    public function name(): string { return 'order.contact.update'; }
    public function description(): string { return 'Update customer email, phone, or name on an order.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'fields' => ['type' => 'object'],
            'force' => ['type' => 'boolean'],
        ], ['orders_id', 'fields']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $service = new OrderService();
        $service->assertOrderEditable((int) $args['orders_id'], $ctx->scope, !empty($args['force']));
        $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_update' => $fields];
        }
        $service->updateContact((int) $args['orders_id'], $fields);
        return ['ok' => true];
    }
}

final class OrderShippingMethodSetTool extends AbstractTool
{
    public function name(): string { return 'order.shipping.method.set'; }
    public function description(): string { return 'Set shipping method and cost on an editable order.'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'module' => ['type' => 'string'],
            'title' => ['type' => 'string'],
            'cost' => ['type' => 'number'],
            'force' => ['type' => 'boolean'],
        ], ['orders_id', 'module', 'title', 'cost']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        $force = !empty($args['force']);
        if ($force && $ctx->scope !== 'admin') {
            throw new ToolException('insufficient_scope', 403, ['required' => 'admin', 'actual' => $ctx->scope]);
        }
        $service = new OrderService();
        $service->assertOrderEditable((int) $args['orders_id'], $ctx->scope, $force);
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_set' => $args];
        }
        $service->setShippingMethod(
            (int) $args['orders_id'],
            (string) $args['module'],
            (string) $args['title'],
            (float) $args['cost']
        );
        return ['ok' => true];
    }
}

final class OrderPaymentNoteAddTool extends AbstractTool
{
    public function name(): string { return 'order.payment.note.add'; }
    public function description(): string { return 'Add an admin payment note (never stores card data).'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'note' => ['type' => 'string'],
        ], ['orders_id', 'note']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed();
        if ($ctx->dryRun) {
            return ['dry_run' => true];
        }
        (new OrderService())->addComment((int) $args['orders_id'], '[Payment note] ' . (string) $args['note']);
        return ['ok' => true];
    }
}

final class OrderConfirmationResendTool extends AbstractTool
{
    public function name(): string { return 'order.confirmation.resend'; }
    public function description(): string { return 'Resend order confirmation email to the customer who owns the order.'; }
    public function requiredScope(): string { return 'chatbot'; }
    public function isMutating(): bool { return true; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'orders_id' => ['type' => 'integer'],
            'customers_id' => [
                'type' => 'integer',
                'description' => 'Owning customers_id (required for chatbot and operator calls)',
            ],
        ], ['orders_id', 'customers_id']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        $ordersId = (int) $args['orders_id'];
        $customersId = (int) $args['customers_id'];
        (new \ZenCartMcp\Services\ShippingUpgradeService())->assertOrderOwnedByCustomer($ordersId, $customersId);
        if ($ctx->dryRun) {
            return ['dry_run' => true, 'would_resend' => ['orders_id' => $ordersId]];
        }
        (new OrderService())->resendConfirmation($ordersId);
        return [
            'ok' => true,
            'orders_id' => $ordersId,
            'customer_summary' => 'Order confirmation email was resent to the address on the order.',
        ];
    }
}

final class OrderPreviewTool extends AbstractTool
{
    public function name(): string { return 'order.preview'; }
    public function description(): string { return 'Preview a planned order mutation and mint a confirm_token for destructive ops.'; }
    public function isMutating(): bool { return false; }
    public function inputSchema(): array
    {
        return $this->objectSchema([
            'action' => ['type' => 'string'],
            'payload' => ['type' => 'object'],
        ], ['action', 'payload']);
    }
    public function execute(ToolContext $ctx, array $args): array
    {
        $action = (string) $args['action'];
        $payload = is_array($args['payload'] ?? null) ? $args['payload'] : [];
        $confirmToken = null;
        if ($action === 'customer.password.temp') {
            if ((int) ($payload['customers_id'] ?? 0) <= 0 || !isset($payload['temp_password']) || (string) $payload['temp_password'] === '') {
                throw new ToolException('customer_password_temp_payload_required', 400);
            }
            $payload = [
                'customers_id' => (int) $payload['customers_id'],
                'temp_password_hash' => hash('sha256', (string) $payload['temp_password']),
            ];
        }
        if (in_array($action, ['order.line.remove', 'customer.address.delete', 'category.delete', 'customer.password.temp'], true)) {
            $confirmToken = $ctx->confirm->mint($action, $payload, $ctx->tokenPrefix());
        }
        return [
            'action' => $action,
            'payload' => $payload,
            'confirm_token' => $confirmToken,
            'expires_in_seconds' => $confirmToken ? 300 : null,
        ];
    }
}

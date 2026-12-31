<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

use ZenCartMcp\ToolException;

/**
 * Order cancel / hold / refund flows driven by ZEN_CART_MCP_CANCEL_MODE.
 */
final class OrderCancelService
{
    public function cancelMode(): string
    {
        $mode = defined('ZEN_CART_MCP_CANCEL_MODE') ? (string) ZEN_CART_MCP_CANCEL_MODE : 'hold_notify';
        if (!in_array($mode, ['hold_notify', 'cancel_refund_pending', 'cancel_refund_auto'], true)) {
            return 'hold_notify';
        }
        return $mode;
    }

    /** @return array<string, mixed> */
    public function capabilities(int $ordersId, int $customersId): array
    {
        $upgradeSvc = new ShippingUpgradeService();
        $upgradeSvc->assertOrderOwnedByCustomer($ordersId, $customersId);

        global $db;
        $order = $db->Execute(
            'SELECT orders_id, orders_status, order_total, payment_module_code
               FROM ' . TABLE_ORDERS . ' WHERE orders_id = ' . (int) $ordersId . ' LIMIT 1'
        );
        if ($order->EOF) {
            throw new ToolException('order_not_found', 404);
        }

        $statusId = (int) $order->fields['orders_status'];
        $shipped = $this->isShippedStatus($statusId);
        $mode = $this->cancelMode();
        $editable = !$shipped;

        $canFull = $editable;
        $canPartialAuto = $editable && $mode === 'cancel_refund_auto';
        $mustQueue = $shipped || !$editable;

        return [
            'ok' => true,
            'orders_id' => $ordersId,
            'orders_status' => $statusId,
            'shipped' => $shipped,
            'editable' => $editable,
            'cancel_mode' => $mode,
            'order_total' => (float) ($order->fields['order_total'] ?? 0),
            'payment_module_code' => (string) ($order->fields['payment_module_code'] ?? ''),
            'actions' => [
                'full_cancel' => $canFull,
                'partial_cancel_auto' => $canPartialAuto,
                'queue_only' => $mustQueue,
            ],
            'status_ids' => [
                'hold' => $this->configInt('ZEN_CART_MCP_CANCEL_HOLD_STATUS_ID'),
                'refund_pending' => $this->configInt('ZEN_CART_MCP_CANCEL_REFUND_PENDING_STATUS_ID'),
                'cancelled' => $this->configInt('ZEN_CART_MCP_CANCEL_CANCELLED_STATUS_ID'),
            ],
            'customer_summary' => $shipped
                ? 'This order is past the configured editable stage. Cancellation must be reviewed by the team.'
                : 'Pre-ship cancel is available under store cancel mode `' . $mode . '`.',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function request(int $ordersId, int $customersId, array $args, string $scope = 'chatbot'): array
    {
        $caps = $this->capabilities($ordersId, $customersId);
        $mode = $caps['cancel_mode'];
        $partial = !empty($args['partial']);
        $ordersProductsId = isset($args['orders_products_id']) ? (int) $args['orders_products_id'] : 0;
        $reason = trim((string) ($args['reason'] ?? $args['customer_reason'] ?? ''));
        $customerSummary = trim((string) ($args['customer_summary'] ?? ''));
        if ($customerSummary === '') {
            $customerSummary = $partial
                ? 'Customer requested partial cancel of a line item.'
                : 'Customer requested full order cancel.';
            if ($reason !== '') {
                $customerSummary .= ' Reason: ' . $reason;
            }
        }

        $orderService = new OrderService();
        $cs = new CsRequestService();

        // Shipped → queue only.
        if (!empty($caps['shipped']) || empty($caps['editable'])) {
            $queued = $cs->enqueue(
                $ordersId,
                $customersId,
                $partial ? 'cancel_partial_shipped' : 'cancel_shipped',
                $customerSummary,
                'Shipped/not editable — chatbot queued cancel request. Mode=' . $mode
                . ($ordersProductsId > 0 ? '; orders_products_id=' . $ordersProductsId : ''),
                [
                    'partial' => $partial,
                    'orders_products_id' => $ordersProductsId,
                    'reason' => $reason,
                    'mode' => $mode,
                ]
            );
            $orderService->addComment(
                $ordersId,
                '[MCP] Cancel request queued for admin (shipped/not editable). CS #' . $queued['request_id']
            );
            $this->notifyTeam($ordersId, $customerSummary, $queued['request_id']);

            return [
                'ok' => true,
                'action' => 'queued',
                'request_id' => $queued['request_id'],
                'customer_summary' => 'Your cancel request was sent to our team for review. We cannot auto-cancel shipped orders in chat.',
            ];
        }

        // Partial cancel
        if ($partial) {
            return $this->handlePartial(
                $ordersId,
                $customersId,
                $ordersProductsId,
                $mode,
                $customerSummary,
                $reason,
                $orderService,
                $cs
            );
        }

        // Full cancel by mode
        return match ($mode) {
            'cancel_refund_auto' => $this->handleFullAuto($ordersId, $customersId, $customerSummary, $reason, $orderService, $cs),
            'cancel_refund_pending' => $this->handleFullRefundPending($ordersId, $customersId, $customerSummary, $reason, $orderService, $cs),
            default => $this->handleFullHoldNotify($ordersId, $customersId, $customerSummary, $reason, $orderService, $cs),
        };
    }

    /** @return array<string, mixed> */
    private function handlePartial(
        int $ordersId,
        int $customersId,
        int $ordersProductsId,
        string $mode,
        string $customerSummary,
        string $reason,
        OrderService $orderService,
        CsRequestService $cs
    ): array {
        if ($mode !== 'cancel_refund_auto') {
            $queued = $cs->enqueue(
                $ordersId,
                $customersId,
                'cancel_partial',
                $customerSummary,
                'Partial cancel queued (mode=' . $mode . ').'
                . ($ordersProductsId > 0 ? ' Line orders_products_id=' . $ordersProductsId : ' Line not specified.')
                . ($reason !== '' ? ' Reason: ' . $reason : ''),
                ['orders_products_id' => $ordersProductsId, 'reason' => $reason, 'mode' => $mode]
            );
            $orderService->addComment($ordersId, '[MCP] Partial cancel queued. CS #' . $queued['request_id']);
            $this->notifyTeam($ordersId, $customerSummary, $queued['request_id']);
            return [
                'ok' => true,
                'action' => 'queued',
                'request_id' => $queued['request_id'],
                'customer_summary' => 'Your partial cancel request was sent to our team. We will follow up shortly.',
            ];
        }

        // cancel_refund_auto: try remove line, else queue
        if ($ordersProductsId < 1) {
            throw new ToolException('orders_products_id_required', 400, [
                'hint' => 'Partial cancel requires orders_products_id.',
            ]);
        }

        $lineAmount = 0.0;
        try {
            $line = $orderService->removeLine($ordersProductsId, $ordersId);
            $lineBase = ((float) $line['final_price'] * (float) $line['products_quantity'])
                + (float) ($line['onetime_charges'] ?? 0);
            $lineAmount = $lineBase;
            if (function_exists('zen_calculate_tax')) {
                $lineAmount += zen_calculate_tax($lineBase, (float) $line['products_tax']);
            }
        } catch (ToolException $e) {
            $queued = $cs->enqueue(
                $ordersId,
                $customersId,
                'cancel_partial',
                $customerSummary,
                'Partial auto-remove failed: ' . $e->getMessage()
                . '. Line=' . $ordersProductsId . '. Needs admin.',
                ['orders_products_id' => $ordersProductsId, 'error' => $e->getMessage()]
            );
            $this->notifyTeam($ordersId, $customerSummary, $queued['request_id']);
            return [
                'ok' => true,
                'action' => 'queued',
                'request_id' => $queued['request_id'],
                'customer_summary' => 'We could not auto-remove that line; our team will finish the partial cancel.',
            ];
        }

        $refund = (new PaymentRefundService())->refundOrder($ordersId, $lineAmount, 'Partial cancel line ' . $ordersProductsId);
        if (!$refund['ok']) {
            $pendingId = $this->configInt('ZEN_CART_MCP_CANCEL_REFUND_PENDING_STATUS_ID');
            if ($pendingId > 0) {
                $orderService->setStatus($ordersId, $pendingId, '[MCP] Partial cancel line removed; refund pending admin.', false);
            }
            $queued = $cs->enqueue(
                $ordersId,
                $customersId,
                'cancel_partial_refund',
                $customerSummary,
                'Line removed; refund adapter failed: ' . ($refund['message'] ?? 'unknown'),
                ['orders_products_id' => $ordersProductsId, 'refund' => $refund]
            );
            $this->notifyTeam($ordersId, $customerSummary, $queued['request_id']);
            return [
                'ok' => true,
                'action' => 'line_removed_refund_pending',
                'request_id' => $queued['request_id'],
                'refund' => $refund,
                'customer_summary' => 'The item was removed from your order. A refund will be processed by our team.',
            ];
        }

        $orderService->addComment($ordersId, '[MCP] Partial cancel: line ' . $ordersProductsId . ' removed; refund ok.');
        return [
            'ok' => true,
            'action' => 'partial_cancelled',
            'refund' => $refund,
            'customer_summary' => 'The item was removed and a refund was initiated.',
        ];
    }

    /** @return array<string, mixed> */
    private function handleFullHoldNotify(
        int $ordersId,
        int $customersId,
        string $customerSummary,
        string $reason,
        OrderService $orderService,
        CsRequestService $cs
    ): array {
        $holdId = $this->configInt('ZEN_CART_MCP_CANCEL_HOLD_STATUS_ID');
        if ($holdId > 0) {
            $orderService->setStatus(
                $ordersId,
                $holdId,
                '[MCP] Hold for cancel request. ' . ($reason !== '' ? $reason : $customerSummary),
                false
            );
        } else {
            $orderService->addComment($ordersId, '[MCP] Cancel hold requested (no hold status ID configured).');
        }

        $held = $holdId > 0;
        $queued = $cs->enqueue(
            $ordersId,
            $customersId,
            'cancel_hold',
            $customerSummary,
            ($held
                ? 'hold_notify mode. Order placed on hold for team review.'
                : 'hold_notify mode. No hold status is configured, so the request was passed to the team without changing the order status.')
            . ($reason !== '' ? ' Reason: ' . $reason : ''),
            ['mode' => 'hold_notify', 'reason' => $reason, 'held' => $held]
        );
        $notified = $this->notifyTeam($ordersId, $customerSummary, $queued['request_id']);

        return [
            'ok' => true,
            'action' => 'hold_notify',
            'request_id' => $queued['request_id'],
            'orders_status' => $held ? $holdId : null,
            'team_notified' => $notified,
            'customer_summary' => $held
                ? 'Your order was placed on hold.' . ($notified ? ' Our team was notified.' : '') . ' We have not issued a refund yet.'
                : 'Your cancel request was passed to our team for review. Your order status was not changed, and we have not issued a refund.',
        ];
    }

    /** @return array<string, mixed> */
    private function handleFullRefundPending(
        int $ordersId,
        int $customersId,
        string $customerSummary,
        string $reason,
        OrderService $orderService,
        CsRequestService $cs
    ): array {
        $pendingId = $this->configInt('ZEN_CART_MCP_CANCEL_REFUND_PENDING_STATUS_ID');
        if ($pendingId > 0) {
            $orderService->setStatus(
                $ordersId,
                $pendingId,
                '[MCP] Refund pending. ' . ($reason !== '' ? $reason : $customerSummary),
                false
            );
        }

        $queued = $cs->enqueue(
            $ordersId,
            $customersId,
            'cancel_refund_pending',
            $customerSummary,
            'cancel_refund_pending mode. Human refund required.'
            . ($reason !== '' ? ' Reason: ' . $reason : ''),
            ['mode' => 'cancel_refund_pending', 'reason' => $reason]
        );
        $notified = $this->notifyTeam($ordersId, $customerSummary, $queued['request_id']);
        $marked = $pendingId > 0;

        return [
            'ok' => true,
            'action' => 'refund_pending',
            'request_id' => $queued['request_id'],
            'orders_status' => $marked ? $pendingId : null,
            'team_notified' => $notified,
            'customer_summary' => $marked
                ? 'Your order is marked for refund. Our team will complete the refund; bank timing varies.'
                : 'Your refund request was passed to our team. Your order status was not changed, and no refund has been issued yet.',
        ];
    }

    /** @return array<string, mixed> */
    private function handleFullAuto(
        int $ordersId,
        int $customersId,
        string $customerSummary,
        string $reason,
        OrderService $orderService,
        CsRequestService $cs
    ): array {
        $refund = (new PaymentRefundService())->refundOrder($ordersId, null, $reason !== '' ? $reason : $customerSummary);
        if (!$refund['ok']) {
            return $this->handleFullRefundPending($ordersId, $customersId, $customerSummary, $reason . ' [auto refund failed: ' . ($refund['message'] ?? '') . ']', $orderService, $cs);
        }

        $cancelledId = $this->configInt('ZEN_CART_MCP_CANCEL_CANCELLED_STATUS_ID');
        if ($cancelledId > 0) {
            $orderService->setStatus(
                $ordersId,
                $cancelledId,
                '[MCP] Cancelled with auto refund. ' . ($reason !== '' ? $reason : $customerSummary),
                false
            );
        } else {
            $orderService->addComment($ordersId, '[MCP] Auto refund succeeded; cancelled status ID not configured.');
        }

        return [
            'ok' => true,
            'action' => 'cancelled_refunded',
            'refund' => $refund,
            'orders_status' => $cancelledId > 0 ? $cancelledId : null,
            'customer_summary' => 'Your order was cancelled and a refund was initiated. Bank timing may vary.',
        ];
    }

    private function notifyTeam(int $ordersId, string $summary, int $requestId): bool
    {
        $email = defined('ZEN_CART_MCP_CANCEL_NOTIFY_EMAIL') ? trim((string) ZEN_CART_MCP_CANCEL_NOTIFY_EMAIL) : '';
        if ($email === '' || !function_exists('zen_mail')) {
            return false;
        }
        $subject = 'MCP cancel/CS request #' . $requestId . ' for order #' . $ordersId;
        $body = "Order #{$ordersId}\nCS request #{$requestId}\n\n{$summary}\n";
        try {
            $sent = zen_mail(
                'Store Admin',
                $email,
                $subject,
                $body,
                defined('STORE_NAME') ? STORE_NAME : 'Store',
                defined('EMAIL_FROM') ? EMAIL_FROM : $email,
                [],
                'default'
            );
            return $sent === '' || $sent === true;
        } catch (\Throwable $e) {
            // Never fail the cancel flow on mail errors.
            return false;
        }
    }

    private function isShippedStatus(int $statusId): bool
    {
        // The public API field is still named "shipped" for compatibility, but
        // the decision is the store-configured non-editable status ID list.
        return in_array($statusId, (new OrderService())->nonEditableStatusIds(), true);
    }

    private function configInt(string $key): int
    {
        return defined($key) ? (int) constant($key) : 0;
    }
}

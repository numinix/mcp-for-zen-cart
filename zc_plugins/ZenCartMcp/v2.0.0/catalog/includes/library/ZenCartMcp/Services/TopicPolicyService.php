<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

/**
 * Customer-service topic policies for on-demand chatbot retrieval.
 *
 * Resolution order for store topics:
 *   1) DB (zen_cart_mcp_topics) — admin-editable with revisions
 *   2) PHP files under includes/zen_cart_mcp/topics/{id}.php — seed/fallback
 *   3) Built-in process topics (order-cancel, order-address-change, shipping-upgrade)
 *
 * See docs/extensions.md in the packaged plugin.
 */
final class TopicPolicyService
{
    /** @return list<array{id: string, title: string, summary: string}> */
    public function listTopics(): array
    {
        $topics = [
            [
                'id' => 'order-cancel',
                'title' => 'Order cancel / hold / refund',
                'summary' => 'How the chatbot should handle full or partial cancel requests based on store cancel mode.',
            ],
            [
                'id' => 'order-address-change',
                'title' => 'Order shipping address change',
                'summary' => 'Pre-dispatch address changes, shipping re-quotes, and fee checkout when shipping increases.',
            ],
            [
                'id' => 'shipping-upgrade',
                'title' => 'Shipping method upgrade',
                'summary' => 'Upgrade shipping on an editable order via a temporary fee product.',
            ],
        ];

        $seen = ['order-cancel' => true, 'order-address-change' => true, 'shipping-upgrade' => true];
        $store = new TopicStoreService();
        foreach ($store->listTopics(false) as $meta) {
            $id = (string) ($meta['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $topics[] = [
                'id' => $id,
                'title' => (string) ($meta['title'] ?? $id),
                'summary' => (string) ($meta['summary'] ?? ''),
            ];
        }
        foreach ($this->listStoreTopicFiles() as $meta) {
            $id = (string) ($meta['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $topics[] = $meta;
        }

        return $topics;
    }

    /**
     * @return array{ok: bool, topic_id: string, title: string, process: array<string, mixed>, customer_guidance: string, markdown: string}
     */
    public function getTopic(string $topicId): array
    {
        $topicId = trim($topicId);
        if ($topicId === '') {
            return $this->unknownTopic('');
        }

        $dbTopic = (new TopicStoreService())->getTopic($topicId);
        if ($dbTopic !== null) {
            return [
                'ok' => true,
                'topic_id' => (string) ($dbTopic['topic_id'] ?? $topicId),
                'title' => (string) ($dbTopic['title'] ?? $topicId),
                'process' => is_array($dbTopic['process'] ?? null) ? $dbTopic['process'] : [],
                'customer_guidance' => (string) ($dbTopic['customer_guidance'] ?? ''),
                'markdown' => (string) ($dbTopic['markdown'] ?? ''),
            ];
        }

        $store = $this->loadStoreTopic($topicId);
        if ($store !== null) {
            return $store;
        }

        return match ($topicId) {
            'order-cancel' => $this->orderCancelTopic(),
            'order-address-change' => $this->orderAddressChangeTopic(),
            'shipping-upgrade' => $this->shippingUpgradeTopic(),
            default => $this->unknownTopic($topicId),
        };
    }

    /** @return array<string, mixed> */
    private function orderCancelTopic(): array
    {
        $mode = $this->cancelMode();
        $holdId = $this->configInt('ZEN_CART_MCP_CANCEL_HOLD_STATUS_ID');
        $pendingId = $this->configInt('ZEN_CART_MCP_CANCEL_REFUND_PENDING_STATUS_ID');
        $cancelledId = $this->configInt('ZEN_CART_MCP_CANCEL_CANCELLED_STATUS_ID');
        $partialAuto = $mode === 'cancel_refund_auto';

        $process = [
            'cancel_mode' => $mode,
            'pre_ship_only_for_automation' => true,
            'shipped_action' => 'queue_admin_or_ticket',
            'partial_cancel_automated' => $partialAuto,
            'status_ids' => [
                'hold' => $holdId,
                'refund_pending' => $pendingId,
                'cancelled' => $cancelledId,
            ],
            'tools' => [
                'order.cancel.capabilities',
                'order.cancel.request',
            ],
            'steps' => $this->cancelSteps($mode, $partialAuto),
        ];

        $guidance = match ($mode) {
            'cancel_refund_auto' => 'Before an order ships, you can often cancel all or part of it in chat. We will not promise when money returns to your bank. If it has already shipped, or we cannot cancel it here, we will pass it to the team.',
            'cancel_refund_pending' => 'Before an order ships, we can start a cancel for you. A teammate then handles the refund - we will not say the refund has already been paid. Part-cancels and shipped orders go to the team.',
            default => 'Before an order ships, we can put a cancel request on hold for the team. We will not promise a refund in chat. Part-cancels and shipped orders need the team.',
        };

        $markdown = "# Order cancel\n\n"
            . $guidance . "\n\n"
            . "You will need to be logged in and have your order number. "
            . "We will check whether the order can still be changed, then either complete the request or pass it to support.\n";

        return [
            'ok' => true,
            'topic_id' => 'order-cancel',
            'title' => 'Order cancel / hold / refund',
            'process' => $process,
            'customer_guidance' => $guidance,
            'markdown' => $markdown,
        ];
    }

    /** @return array<string, mixed> */
    private function orderAddressChangeTopic(): array
    {
        $process = [
            'pre_ship_only' => true,
            'tools' => [
                'order.address.change.preview',
                'order.address.change.apply',
                'order.address.change.create',
                'order.address.change.status',
            ],
            'steps' => [
                'Call order.address.change.preview with the proposed address fields.',
                'If not editable, escalate to support ticket.',
                'If shipping_delta <= 0, call order.address.change.apply immediately.',
                'If shipping_delta > 0, call order.address.change.create, add fee to cart, share checkout_url; address applies after payment.',
                'Confirm with order.address.change.status after the shopper pays.',
            ],
        ];

        $guidance = 'Delivery address changes may be possible before your order is dispatched. '
            . 'You need to be logged in and have the order number. '
            . 'If the new address costs more to post, you may need to pay the postage difference before we update it. '
            . 'If postage is the same or less, we can often update it straight away. '
            . 'Once an order has shipped, address changes usually need the support team.';

        $markdown = "# Change delivery address\n\n" . $guidance . "\n";

        return [
            'ok' => true,
            'topic_id' => 'order-address-change',
            'title' => 'Order shipping address change',
            'process' => $process,
            'customer_guidance' => $guidance,
            'markdown' => $markdown,
        ];
    }

    /** @return array<string, mixed> */
    private function shippingUpgradeTopic(): array
    {
        $guidance = 'If your order has not shipped yet, you may be able to choose a faster delivery option. '
            . 'You need to be logged in. We will show any available upgrades and prices. '
            . 'If an upgrade costs extra, you pay that at checkout, then we confirm once it is applied. '
            . 'If nothing is available (often because it has already shipped), we can put you in touch with support.';

        return [
            'ok' => true,
            'topic_id' => 'shipping-upgrade',
            'title' => 'Shipping method upgrade',
            'process' => [
                'tools' => [
                    'order.shipping.upgrade.options',
                    'order.shipping.upgrade.create',
                    'order.shipping.upgrade.status',
                ],
                'steps' => [
                    'Call order.shipping.upgrade.options with the order id.',
                    'Present options with amounts in plain language (never say fee product / delta).',
                    'On choice, call order.shipping.upgrade.create and share checkout_url when a payment is needed.',
                    'After payment, confirm with order.shipping.upgrade.status.',
                ],
            ],
            'customer_guidance' => $guidance,
            'markdown' => "# Faster delivery\n\n" . $guidance . "\n",
        ];
    }

    /**
     * Store PHP topics are listed through TopicStoreService so the legacy
     * includes/numinix_mcp/topics fallback is supported in one place.
     *
     * @return list<array{id: string, title: string, summary: string}>
     */
    private function listStoreTopicFiles(): array
    {
        return (new TopicStoreService())->listPhpTopicMeta();
    }

    /**
     * @return array{ok: bool, topic_id: string, title: string, process: array<string, mixed>, customer_guidance: string, markdown: string}|null
     */
    private function loadStoreTopic(string $topicId): ?array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $topicId)) {
            return null;
        }
        $data = (new TopicStoreService())->loadPhpTopic($topicId);
        if ($data === null) {
            return null;
        }

        $title = (string) ($data['title'] ?? $topicId);
        $guidance = (string) ($data['customer_guidance'] ?? '');
        $markdown = (string) ($data['markdown'] ?? '');
        if ($markdown === '' && $guidance !== '') {
            $markdown = '# ' . $title . "

" . $guidance . "
";
        }
        $process = $data['process'] ?? [];
        if (!is_array($process)) {
            $process = [];
        }

        return [
            'ok' => true,
            'topic_id' => (string) ($data['id'] ?? $topicId),
            'title' => $title,
            'process' => $process,
            'customer_guidance' => $guidance,
            'markdown' => $markdown,
        ];
    }

    /** @return array<string, mixed>|null */
    private function includeTopicFile(string $file): ?array
    {
        try {
            /** @var mixed $data */
            $data = include $file;
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    private function storeTopicsDir(): string
    {
        if (!defined('DIR_FS_CATALOG') || DIR_FS_CATALOG === '') {
            return '';
        }
        return rtrim((string) DIR_FS_CATALOG, '/\\') . '/includes/zen_cart_mcp/topics';
    }

    /** @return array{ok: bool, topic_id: string, title: string, process: array<string, mixed>, customer_guidance: string, markdown: string} */
    private function unknownTopic(string $topicId): array
    {
        return [
            'ok' => false,
            'topic_id' => $topicId,
            'title' => 'Unknown topic',
            'process' => ['error' => 'topic_not_found'],
            'customer_guidance' => 'That topic is not available. Offer a support ticket.',
            'markdown' => "# Unknown topic\n\nTopic `{$topicId}` is not defined. Store policy topics belong in includes/zen_cart_mcp/topics/ (legacy: includes/numinix_mcp/topics/).",
        ];
    }

    /** @return list<string> */
    private function cancelSteps(string $mode, bool $partialAuto): array
    {
        $steps = [
            'Call order.cancel.capabilities.',
            'If shipped or not editable, create admin queue/ticket only.',
        ];
        if ($mode === 'hold_notify') {
            $steps[] = 'Full cancel: order.cancel.request → hold status + admin email + queue notes.';
            $steps[] = 'Partial cancel: queue for admin (no automated line removal).';
        } elseif ($mode === 'cancel_refund_pending') {
            $steps[] = 'Full cancel: set Refund Pending + queue for human refund.';
            $steps[] = 'Partial cancel: queue line details for admin.';
        } else {
            $steps[] = 'Full cancel: set Cancelled + attempt payment refund.';
            $steps[] = $partialAuto
                ? 'Partial cancel: remove/adjust lines + partial refund when payment adapter succeeds.'
                : 'Partial cancel: queue for admin.';
            $steps[] = 'If refund adapter fails, fall back to Refund Pending + queue.';
        }
        return $steps;
    }

    public function cancelMode(): string
    {
        $mode = defined('ZEN_CART_MCP_CANCEL_MODE') ? (string) ZEN_CART_MCP_CANCEL_MODE : 'hold_notify';
        if (!in_array($mode, ['hold_notify', 'cancel_refund_pending', 'cancel_refund_auto'], true)) {
            return 'hold_notify';
        }
        return $mode;
    }

    private function configInt(string $key): int
    {
        return defined($key) ? (int) constant($key) : 0;
    }
}

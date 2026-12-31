<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Support;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\CsRequestService;
use ZenCartMcp\Services\ShippingUpgradeService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Structured warranty claim intake for the shopper chatbot.
 * Queues a CS request — never auto-approves or refunds.
 */
final class SupportWarrantyCreateTool extends AbstractTool
{
    public function name(): string
    {
        return 'support.warranty.create';
    }

    public function description(): string
    {
        return 'Queue a warranty claim for humans. Captures contact and issue summary — never auto-approves or refunds.';
    }

    public function requiredScope(): string
    {
        return 'chatbot';
    }

    public function isMutating(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return $this->objectSchema([
            'contact_email' => [
                'type' => 'string',
                'description' => 'Shopper email for follow-up',
            ],
            'issue_summary' => [
                'type' => 'string',
                'description' => 'What is wrong / warranty claim description',
            ],
            'customers_id' => [
                'type' => 'integer',
                'description' => 'Logged-in customers_id (0 if guest)',
            ],
            'orders_id' => [
                'type' => 'integer',
                'description' => 'Optional related order number',
            ],
            'contact_name' => [
                'type' => 'string',
                'description' => 'Optional shopper name',
            ],
            'items' => [
                'type' => 'string',
                'description' => 'Optional product / line description',
            ],
            'customer_summary' => [
                'type' => 'string',
                'description' => 'Customer-safe confirmation summary',
            ],
        ], ['contact_email', 'issue_summary']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $email = strtolower(trim((string) ($args['contact_email'] ?? '')));
        $issue = trim((string) ($args['issue_summary'] ?? ''));
        if ($email === '' || $issue === '') {
            throw new ToolException('contact_email_issue_summary_required', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ToolException('invalid_email', 400);
        }

        $customersId = (int) ($args['customers_id'] ?? 0);
        $ordersId = (int) ($args['orders_id'] ?? 0);
        $name = trim((string) ($args['contact_name'] ?? ''));
        $items = trim((string) ($args['items'] ?? ''));

        if ($ordersId > 0 && $customersId > 0) {
            (new ShippingUpgradeService())->assertOrderOwnedByCustomer($ordersId, $customersId);
        }

        $summary = trim((string) ($args['customer_summary'] ?? ''));
        if ($summary === '') {
            $summary = 'Thanks — we have received your warranty enquiry'
                . ($ordersId > 0 ? ' about order #' . $ordersId : '')
                . '. Our team will review it and follow up by email. No repair, replacement, or refund has been approved yet.';
        }

        $payload = [
            'request_type' => 'warranty',
            'contact_email' => $email,
            'contact_name' => $name,
            'issue_summary' => $issue,
            'items' => $items,
            'auto_approval' => false,
            'auto_refund' => false,
        ];

        if ($ctx->dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'would_enqueue' => [
                    'request_type' => 'warranty',
                    'contact_email' => $email,
                    'orders_id' => $ordersId > 0 ? $ordersId : null,
                ],
                'customer_summary' => $summary,
            ];
        }

        $adminNotes = "Chatbot warranty intake.\nEmail: {$email}"
            . ($name !== '' ? "\nName: {$name}" : '')
            . "\nIssue: {$issue}"
            . ($items !== '' ? "\nItems: {$items}" : '')
            . "\n(Do not auto-approve or invent refunds.)";

        $queued = (new CsRequestService())->enqueue(
            $ordersId > 0 ? $ordersId : 0,
            $customersId > 0 ? $customersId : 0,
            'warranty',
            $summary,
            $adminNotes,
            $payload
        );

        return [
            'ok' => true,
            'request_id' => (int) ($queued['request_id'] ?? 0),
            'status' => (string) ($queued['status'] ?? 'queued'),
            'request_type' => 'warranty',
            'orders_id' => $ordersId > 0 ? $ordersId : null,
            'customer_summary' => $summary,
            'message' => $summary,
        ];
    }
}

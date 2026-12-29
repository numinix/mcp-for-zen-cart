<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Support;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\CsRequestService;
use ZenCartMcp\ToolContext;
use ZenCartMcp\ToolException;

/**
 * Structured bulk / logo / design-change intake for the shopper chatbot.
 * Queues a CS request — never quotes prices.
 */
final class SupportBulkCreateTool extends AbstractTool
{
    public function name(): string
    {
        return 'support.bulk.create';
    }

    public function description(): string
    {
        return 'Queue a bulk order, logo, or design-change request for humans. Collects quantity, notes, and contact — never quotes prices.';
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
            'customers_id' => [
                'type' => 'integer',
                'description' => 'Logged-in customers_id (0 if guest with email only)',
            ],
            'contact_email' => [
                'type' => 'string',
                'description' => 'Shopper email for follow-up',
            ],
            'contact_name' => [
                'type' => 'string',
                'description' => 'Optional shopper name',
            ],
            'quantity' => [
                'type' => 'string',
                'description' => 'Approximate quantity or volume needed',
            ],
            'logo_notes' => [
                'type' => 'string',
                'description' => 'Logo / artwork / file notes (no file upload — describe what they have)',
            ],
            'deadline' => [
                'type' => 'string',
                'description' => 'Optional needed-by date or event',
            ],
            'orders_id' => [
                'type' => 'integer',
                'description' => 'Optional related order number',
            ],
            'customer_summary' => [
                'type' => 'string',
                'description' => 'Customer-safe confirmation summary',
            ],
        ], ['contact_email', 'quantity', 'logo_notes']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());

        $email = strtolower(trim((string) ($args['contact_email'] ?? '')));
        $quantity = trim((string) ($args['quantity'] ?? ''));
        $logoNotes = trim((string) ($args['logo_notes'] ?? ''));
        if ($email === '' || $quantity === '' || $logoNotes === '') {
            throw new ToolException('contact_email_quantity_logo_notes_required', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ToolException('invalid_email', 400);
        }

        $customersId = (int) ($args['customers_id'] ?? 0);
        $ordersId = (int) ($args['orders_id'] ?? 0);
        $name = trim((string) ($args['contact_name'] ?? ''));
        $deadline = trim((string) ($args['deadline'] ?? ''));

        $summary = trim((string) ($args['customer_summary'] ?? ''));
        if ($summary === '') {
            $summary = 'Thanks — we have received your bulk / logo enquiry'
                . ($ordersId > 0 ? ' about order #' . $ordersId : '')
                . '. Our team will follow up by email. We cannot quote prices in chat.';
        }

        $payload = [
            'request_type' => 'bulk_logo',
            'contact_email' => $email,
            'contact_name' => $name,
            'quantity' => $quantity,
            'logo_notes' => $logoNotes,
            'deadline' => $deadline,
            'no_pricing' => true,
        ];

        if ($ctx->dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'would_enqueue' => [
                    'request_type' => 'bulk_logo',
                    'quantity' => $quantity,
                    'contact_email' => $email,
                ],
                'customer_summary' => $summary,
            ];
        }

        $adminNotes = "Chatbot bulk/logo intake.\nEmail: {$email}"
            . ($name !== '' ? "\nName: {$name}" : '')
            . "\nQuantity: {$quantity}"
            . "\nLogo/notes: {$logoNotes}"
            . ($deadline !== '' ? "\nDeadline: {$deadline}" : '')
            . "\n(Do not quote prices from chat.)";

        $queued = (new CsRequestService())->enqueue(
            $ordersId > 0 ? $ordersId : 0,
            $customersId > 0 ? $customersId : 0,
            'bulk_logo',
            $summary,
            $adminNotes,
            $payload
        );

        return [
            'ok' => true,
            'request_id' => (int) ($queued['request_id'] ?? 0),
            'status' => (string) ($queued['status'] ?? 'queued'),
            'request_type' => 'bulk_logo',
            'orders_id' => $ordersId > 0 ? $ordersId : null,
            'customer_summary' => $summary,
            'message' => $summary,
        ];
    }
}

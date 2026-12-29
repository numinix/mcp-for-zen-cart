<?php
declare(strict_types=1);

namespace ZenCartMcp\Tools\Email;

use ZenCartMcp\AbstractTool;
use ZenCartMcp\Services\EmailVerificationService;
use ZenCartMcp\ToolContext;

final class EmailVerificationSendTool extends AbstractTool
{
    public function name(): string
    {
        return 'email.verification.send';
    }

    public function description(): string
    {
        return 'Send a 6-digit email verification code to a shopper email address using the store Zen Cart email template. Returns verification_code to the caller for later comparison/verify. Do not display the code to the shopper — ask them to paste the code from their inbox.';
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
            'email' => [
                'type' => 'string',
                'description' => 'Shopper email address to verify',
            ],
            'name' => [
                'type' => 'string',
                'description' => 'Optional recipient display name',
            ],
        ], ['email']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        if ($ctx->dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'email' => strtolower(trim((string) ($args['email'] ?? ''))),
                'verification_code' => '000000',
                'sent' => false,
            ];
        }
        return (new EmailVerificationService())->sendCode(
            (string) ($args['email'] ?? ''),
            (string) ($args['name'] ?? '')
        );
    }
}

final class EmailVerificationVerifyTool extends AbstractTool
{
    public function name(): string
    {
        return 'email.verification.verify';
    }

    public function description(): string
    {
        return 'Confirm a shopper-provided 6-digit email verification code previously sent by email.verification.send. Returns verified=true on success.';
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
            'email' => [
                'type' => 'string',
                'description' => 'Email address that received the code',
            ],
            'code' => [
                'type' => 'string',
                'description' => '6-digit verification code pasted by the shopper',
            ],
        ], ['email', 'code']);
    }

    public function execute(ToolContext $ctx, array $args): array
    {
        $ctx->requireMutationAllowed($this->name());
        if ($ctx->dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'email' => strtolower(trim((string) ($args['email'] ?? ''))),
                'verified' => true,
            ];
        }
        return (new EmailVerificationService())->verifyCode(
            (string) ($args['email'] ?? ''),
            (string) ($args['code'] ?? '')
        );
    }
}

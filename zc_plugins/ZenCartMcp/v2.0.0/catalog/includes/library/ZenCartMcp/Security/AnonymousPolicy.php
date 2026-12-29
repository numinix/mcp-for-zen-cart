<?php
declare(strict_types=1);

namespace ZenCartMcp\Security;

use ZenCartMcp\ToolException;

/**
 * Explicit allowlist for anonymous/public MCP tools.
 */
final class AnonymousPolicy
{
    /** @var list<string> */
    private const ALLOWED_TOOLS = [
        'store.ping',
    ];

    public function isAllowed(string $toolName): bool
    {
        return in_array($toolName, self::ALLOWED_TOOLS, true);
    }

    /** @return list<string> */
    public function allowedTools(): array
    {
        return self::ALLOWED_TOOLS;
    }

    public function assertAllowed(string $toolName): void
    {
        if (!$this->isAllowed($toolName)) {
            throw new ToolException('anonymous_tool_forbidden', 403, ['tool' => $toolName]);
        }
    }
}

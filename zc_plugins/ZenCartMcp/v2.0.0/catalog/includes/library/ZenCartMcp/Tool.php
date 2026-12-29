<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Contract for every MCP tool (core and extensions).
 */
interface Tool
{
    public function name(): string;

    public function description(): string;

    public function inputSchema(): array;

    /** readonly | operator | admin */
    public function requiredScope(): string;

    public function isMutating(): bool;

    /** @param array<string, mixed> $args */
    public function execute(ToolContext $ctx, array $args): array;
}

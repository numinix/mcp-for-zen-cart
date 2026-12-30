<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Abstract base for MCP tools with common schema helpers.
 */
abstract class AbstractTool implements Tool
{
    public function requiredScope(): string
    {
        return $this->isMutating() ? 'operator' : 'readonly';
    }

    /** @param array<string, mixed> $properties */
    protected function objectSchema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
        ];
    }
}

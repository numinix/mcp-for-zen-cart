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

    /**
     * An empty properties list must be an object. The official MCP client
     * rejects "properties": [] and then discards the whole tool list.
     *
     * @param array<string, mixed> $properties
     */
    protected function objectSchema(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'required' => $required,
        ];
    }
}

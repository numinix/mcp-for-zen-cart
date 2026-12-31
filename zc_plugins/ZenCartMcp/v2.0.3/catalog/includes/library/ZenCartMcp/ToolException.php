<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * Structured failure for MCP tools and services.
 */
final class ToolException extends \RuntimeException
{
    /** @var int */
    private $httpStatus;

    /** @var array<string, mixed> */
    private $detail;

    /** @param array<string, mixed> $detail */
    public function __construct(string $reason, int $httpStatus = 400, array $detail = [])
    {
        parent::__construct($reason);
        $this->httpStatus = $httpStatus;
        $this->detail = $detail;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** @return array<string, mixed> */
    public function detail(): array
    {
        return $this->detail;
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Tool\LocalToolInterface;
use Ada\Cli\Tool\ToolCallException;

final class FakeTool implements LocalToolInterface
{
    /** @var (\Closure(array<string, mixed>): string)|null */
    private $handler;

    public function __construct(
        private readonly string $toolName,
        private readonly bool $readOnly,
        ?\Closure $handler = null,
    ) {
        $this->handler = $handler;
    }

    public function name(): string
    {
        return $this->toolName;
    }

    public function title(): string
    {
        return 'Fake';
    }

    public function description(): string
    {
        return 'A fake tool.';
    }

    public function readOnly(): bool
    {
        return $this->readOnly;
    }

    public function inputSchema(): array
    {
        return ['type' => 'object'];
    }

    public function call(array $arguments): string
    {
        if (null !== $this->handler) {
            return ($this->handler)($arguments);
        }

        if (isset($arguments['fail'])) {
            throw ToolCallException::because('forced failure');
        }

        return json_encode(['ok' => true, 'arguments' => $arguments], \JSON_THROW_ON_ERROR);
    }
}

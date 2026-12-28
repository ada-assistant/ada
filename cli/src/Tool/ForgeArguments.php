<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\GitTransport;

/**
 * The arguments of a forge tool call, read strictly: a number is a positive integer, a choice is one
 * of a closed list, a branch looks like one.
 */
final readonly class ForgeArguments
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(private array $arguments)
    {
    }

    public function id(string $key): int
    {
        return $this->optionalId($key) ?? throw ToolCallException::because(\sprintf('"%s" is required for this operation.', $key));
    }

    public function optionalId(string $key): ?int
    {
        $value = $this->arguments[$key] ?? null;
        if (null === $value) {
            return null;
        }

        if (\is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return \is_int($value) && $value > 0 ? $value : throw ToolCallException::because(\sprintf('"%s" must be a positive integer.', $key));
    }

    public function text(string $key, int $maxLength): string
    {
        return $this->optionalText($key, $maxLength) ?? throw ToolCallException::because(\sprintf('"%s" is required for this operation.', $key));
    }

    public function optionalText(string $key, int $maxLength): ?string
    {
        $value = $this->arguments[$key] ?? null;
        if (null === $value) {
            return null;
        }

        if (!\is_string($value) || '' === trim($value)) {
            throw ToolCallException::because(\sprintf('"%s" must be a non-empty string.', $key));
        }

        return mb_strlen($value) <= $maxLength ? $value : throw ToolCallException::because(\sprintf('"%s" is longer than %d characters.', $key, $maxLength));
    }

    /**
     * @template T of string
     *
     * @param non-empty-list<T> $allowed
     * @param T|null            $default
     *
     * @return T
     */
    public function choice(string $key, array $allowed, ?string $default = null): string
    {
        $value = $this->arguments[$key] ?? $default;

        return \is_string($value) && \in_array($value, $allowed, true)
            ? $value
            : throw ToolCallException::because(\sprintf('"%s" must be one of: %s.', $key, implode(', ', $allowed)));
    }

    public function flag(string $key): ?bool
    {
        $value = $this->arguments[$key] ?? null;

        return null === $value || \is_bool($value) ? $value : throw ToolCallException::because(\sprintf('"%s" must be true or false.', $key));
    }

    public function branch(string $key): ?string
    {
        $value = $this->arguments[$key] ?? null;
        if (null === $value) {
            return null;
        }

        try {
            return GitTransport::branch(\is_string($value) ? $value : '');
        } catch (ForgeException) {
            throw ToolCallException::because(\sprintf('"%s" is not a branch name.', $key));
        }
    }

    public function limit(int $default, int $max): int
    {
        return min($max, $this->optionalId('limit') ?? $default);
    }

    /**
     * @param non-empty-list<string> $allowed
     *
     * @return list<string>
     */
    public function choices(string $key, array $allowed): array
    {
        $values = $this->arguments[$key] ?? [];
        if (!\is_array($values) || [] !== array_diff($values, $allowed)) {
            throw ToolCallException::because(\sprintf('"%s" is a list of: %s.', $key, implode(', ', $allowed)));
        }

        return array_values($values);
    }
}

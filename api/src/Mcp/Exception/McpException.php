<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Mcp\Exception;

use App\Http\BlockedAddressException;
use App\Mcp\Http\McpHttpException;
use App\Mcp\RemoteToolSourceInterface;

/**
 * Everything that can go wrong talking to a remote tool source, translated from the SDK's own
 * exceptions (Mcp\Exception\ExceptionInterface) into one type carrying the source's own label — the
 * SDK's exceptions know nothing of which App\Entity\UserDevice, of which
 * user, they were thrown for.
 */
final class McpException extends \RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null, private readonly ?string $fixedReason = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function connectFailed(RemoteToolSourceInterface $source, \Throwable $previous): self
    {
        return new self(\sprintf('Could not connect to "%s": %s', self::label($source), $previous->getMessage()), $previous);
    }

    public static function requestFailed(RemoteToolSourceInterface $source, \Throwable $previous): self
    {
        return new self(\sprintf('"%s" request failed: %s', self::label($source), $previous->getMessage()), $previous);
    }

    public static function invalidToolName(RemoteToolSourceInterface $source, string $rawName, string $qualifiedName): self
    {
        return new self(\sprintf('Tool "%s" on "%s" produces an invalid or too long tool name "%s" once prefixed.', $rawName, self::label($source), $qualifiedName), fixedReason: 'invalid_tools');
    }

    public static function duplicateToolName(RemoteToolSourceInterface $source, string $qualifiedName): self
    {
        return new self(\sprintf('Duplicate tool name "%s" on "%s".', $qualifiedName, self::label($source)), fixedReason: 'invalid_tools');
    }

    public function isAuthRequired(): bool
    {
        for ($e = $this->getPrevious(); null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof McpHttpException && $e->isAuthRequired()) {
                return true;
            }
        }

        return false;
    }

    /** short stable code for the source's sync state, translated by the SPA */
    public function reason(): string
    {
        if (null !== $this->fixedReason) {
            return $this->fixedReason;
        }

        if ($this->isAuthRequired()) {
            return 'auth_required';
        }

        for ($e = $this->getPrevious(); null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof BlockedAddressException) {
                return 'blocked_address';
            }
            if ($e instanceof McpHttpException && 1 === preg_match('/HTTP (\d{3})/', $e->getMessage(), $m)) {
                return 'HTTP '.$m[1];
            }
        }

        return 'unreachable';
    }

    private static function label(RemoteToolSourceInterface $source): string
    {
        return $source->getLabel() ?? $source->getSlug() ?? (string) $source->getId();
    }
}

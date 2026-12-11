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

namespace App\Http;

/**
 * A calendar or feed that could not be read. The message is for logs and 422 details; the reason
 * is the short stable code stored on the source ("HTTP 404", "unreachable", "invalid_document",
 * "blocked_address").
 */
final class SourceFetchException extends \RuntimeException
{
    public function __construct(string $message, private readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public static function transport(string $message, \Throwable $cause): self
    {
        return new self($message, $cause instanceof BlockedAddressException ? 'blocked_address' : 'unreachable', $cause);
    }
}

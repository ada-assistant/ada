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

namespace App\Mcp\OAuth;

/** `code` is a short stable code the SPA translates; the message is for logs */
final class OAuthException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message = '', private readonly bool $invalidGrant = false, ?\Throwable $previous = null)
    {
        parent::__construct('' === $message ? $errorCode : $message, 0, $previous);
    }

    /** the refresh token was refused for good: the user has to sign in again */
    public function isInvalidGrant(): bool
    {
        return $this->invalidGrant;
    }
}

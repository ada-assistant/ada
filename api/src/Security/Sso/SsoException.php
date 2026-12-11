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

namespace App\Security\Sso;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * A failed SSO sign-in. The code is stable and ends up in `/login?sso_error=<code>`, where the SPA
 * translates it; the message is for the logs.
 */
final class SsoException extends AuthenticationException
{
    public const string DENIED = 'sso_denied';
    public const string INVALID_STATE = 'sso_invalid_state';
    public const string UNKNOWN_ACCOUNT = 'sso_unknown_account';
    public const string EMAIL_UNVERIFIED = 'sso_email_unverified';
    // an account has the address but can already be signed in to: its owner links the identity from the profile
    public const string LINK_REQUIRED = 'sso_link_required';
    public const string IDENTITY_TAKEN = 'sso_identity_taken';
    public const string BLOCKED = 'sso_blocked';
    public const string THROTTLED = 'sso_throttled';
    public const string FAILED = 'sso_failed';

    public const array CODES = [
        self::DENIED,
        self::INVALID_STATE,
        self::UNKNOWN_ACCOUNT,
        self::EMAIL_UNVERIFIED,
        self::LINK_REQUIRED,
        self::IDENTITY_TAKEN,
        self::BLOCKED,
        self::THROTTLED,
        self::FAILED,
    ];

    public function __construct(private readonly string $errorCode = self::FAILED, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct('' !== $message ? $message : $errorCode, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}

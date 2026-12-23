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

namespace App\User;

/**
 * A refusal of UserAdministration: the code is stable, the message is written for whoever asked.
 */
final class UserAdministrationException extends \DomainException
{
    public const string EMAIL_TAKEN = 'email_taken';
    public const string INVALID_EMAIL = 'invalid_email';
    public const string INVALID_QUOTA = 'invalid_quota';
    public const string LAST_ADMIN = 'last_admin';
    public const string SELF_ACTION = 'self_action';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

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

/**
 * How an identity that no account claims yet is treated, decided per provider by its operator.
 */
final readonly class SsoAccountPolicy
{
    public function __construct(
        // attach the identity to the account with the same e-mail address, if the provider verified it
        public bool $linkByEmail = true,
        // create the account on first sign-in: the provider acts as the directory
        public bool $autoCreate = false,
    ) {
    }
}

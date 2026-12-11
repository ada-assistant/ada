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

namespace App\Api\Resource;

use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * What an authenticator app needs: the `otpauth://` address to scan, or the secret to type.
 */
final readonly class TotpSetupResource
{
    public function __construct(
        public string $secret,
        #[SerializedName('otpauth_uri')]
        public string $otpauthUri,
    ) {
    }
}

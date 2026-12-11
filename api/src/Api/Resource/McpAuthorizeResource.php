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

final readonly class McpAuthorizeResource
{
    public function __construct(
        // the authorization server's page the browser is sent to
        #[SerializedName('authorization_url')]
        public string $authorizationUrl,
    ) {
    }
}

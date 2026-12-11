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

namespace App\Dto\Web;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/** Payload of `POST /api/web/connectors/{id}/authorize`: where in the SPA to land once signed in */
final readonly class McpAuthorizeRequest
{
    public function __construct(
        // an in-app path only, never "//host" or "/\host", nor a control character a browser would drop
        // to make one (same rule as the SPA's lib/redirect.ts)
        #[SerializedName('return_to')]
        #[Assert\Regex(pattern: '#^/(?![/\\\\])[^\\\\\x00-\x1f\x7f]*$#')]
        #[Assert\Length(max: 500)]
        public ?string $returnTo = null,
    ) {
    }
}

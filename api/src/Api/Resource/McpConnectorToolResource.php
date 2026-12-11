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

final readonly class McpConnectorToolResource
{
    /**
     * @param 'allow'|'ask_user'|'deny' $permission
     */
    public function __construct(
        public string $name,
        public ?string $title,
        public ?string $description,
        // the server's own hint: it decides the group the tool is listed in, never what is allowed
        #[SerializedName('read_only')]
        public bool $readOnly,
        public string $permission,
    ) {
    }
}

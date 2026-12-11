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

final readonly class McpConnectorDetailResource
{
    /**
     * @param list<McpConnectorToolResource> $tools
     * @param 'allow'|'ask_user'|'deny'      $readOnlyDefault
     * @param 'allow'|'ask_user'|'deny'      $writeDefault
     */
    public function __construct(
        public McpConnectorResource $connector,
        public ?string $instructions,
        public array $tools,
        #[SerializedName('read_only_default')]
        public string $readOnlyDefault,
        #[SerializedName('write_default')]
        public string $writeDefault,
    ) {
    }
}

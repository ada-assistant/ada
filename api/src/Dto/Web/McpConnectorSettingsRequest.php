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

/**
 * Payload of `PATCH /api/web/connectors/{id}/settings`: where the account owner lets a connector be used.
 */
final readonly class McpConnectorSettingsRequest
{
    public function __construct(
        #[SerializedName('allow_terminal')]
        public bool $allowTerminal,
    ) {
    }
}

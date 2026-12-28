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

namespace App\Api\Resource\Cli;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class CliConversationStartedResource
{
    public function __construct(
        public string $uuid,
        public int $id,
        public string $privacy,
        public CliMercureResource $mercure,
        #[SerializedName('awaiting_reply')]
        public bool $awaitingReply = true,
        // the tier the conversation runs on (the default one when none was asked for) and its reasoning mode
        public ?string $model = null,
        public ?string $reasoning = null,
    ) {
    }
}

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

final readonly class CliConversationResource
{
    /**
     * @param list<\App\Api\Resource\MessageResource>  $messages
     * @param list<\App\Api\Resource\ApprovalResource> $pendingApprovals
     */
    public function __construct(
        public string $uuid,
        public int $id,
        public ?string $title,
        public ?string $model,
        public ?string $reasoning,
        public string $privacy,
        public array $messages,
        #[SerializedName('pending_approvals')]
        public array $pendingApprovals,
        #[SerializedName('awaiting_reply')]
        public bool $awaitingReply,
        public CliMercureResource $mercure,
        #[SerializedName('context_tokens')]
        public ?int $contextTokens = null,
        // another live ada process holds this conversation's tools (they follow whoever writes last)
        #[SerializedName('open_elsewhere')]
        public bool $openElsewhere = false,
        // the hash of the folder it was started in, null for one older than this field
        public ?string $workspace = null,
        // whether its owner shared it with the web app (`/share`); a terminal conversation is not, until then
        #[SerializedName('web_visible')]
        public bool $webVisible = false,
    ) {
    }
}

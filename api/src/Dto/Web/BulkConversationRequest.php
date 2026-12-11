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

use App\Enum\ConversationBulkAction;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Payload of `POST /api/web/conversations/bulk`. `project_id` is read by `move` only, null detaches.
 */
final readonly class BulkConversationRequest
{
    public const int MAX_CONVERSATIONS = 100;

    /**
     * @param list<string> $uuids
     */
    public function __construct(
        public ConversationBulkAction $action,
        #[Assert\Count(min: 1, max: self::MAX_CONVERSATIONS)]
        #[Assert\All([new Assert\Type('string'), new Assert\Uuid()])]
        public array $uuids,
        #[SerializedName('project_id')]
        public ?int $projectId = null,
    ) {
    }
}

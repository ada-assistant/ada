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

final readonly class ProjectDetailResource
{
    /**
     * @param list<ConversationSummaryResource> $conversations
     * @param list<LibraryItemResource>         $files         the documents imported into the project, most recent first
     */
    public function __construct(
        public ProjectResource $project,
        public array $conversations,
        #[SerializedName('last_activity_at')]
        public ?string $lastActivityAt,
        public array $files = [],
    ) {
    }
}

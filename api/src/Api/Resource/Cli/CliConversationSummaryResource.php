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

final readonly class CliConversationSummaryResource
{
    public function __construct(
        public string $uuid,
        public int $id,
        public ?string $title,
        #[SerializedName('title_pending')]
        public bool $titlePending,
        public ?string $model,
        #[SerializedName('last_activity_at')]
        public ?string $lastActivityAt,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        // the hash of the folder it was started in, null for one older than this field
        public ?string $workspace = null,
        // whether its owner shared it with the web app (`/share`); a terminal conversation is not, until then
        #[SerializedName('web_visible')]
        public bool $webVisible = false,
    ) {
    }
}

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

final readonly class RunningTurnResource
{
    /**
     * @param list<StepResource> $steps
     */
    public function __construct(
        #[SerializedName('stream_id')]
        public string $streamId,
        public array $steps,
        // the message this turn goes on from after an approval: the running bubble stands for it
        #[SerializedName('resumes_message_id')]
        public ?int $resumesMessageId = null,
    ) {
    }
}

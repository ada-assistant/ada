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

/**
 * What the instance's models allow besides chatting: the composer and the answers show a control only for these.
 */
final readonly class VoiceFeaturesResource
{
    public function __construct(
        public bool $dictation,
        #[SerializedName('dictation_max_seconds')]
        public int $dictationMaxSeconds,
        // the transcription model is not private: the recording leaves the instance
        #[SerializedName('dictation_external')]
        public bool $dictationExternal,
        #[SerializedName('read_aloud')]
        public bool $readAloud,
        #[SerializedName('read_aloud_external')]
        public bool $readAloudExternal,
    ) {
    }
}

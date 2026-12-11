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

namespace App\Tool\Audio;

use App\Enum\MediaKind;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Media\AudioGenerator;
use App\Media\GeneratedMediaRecorder;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('audio_generate', description: 'Speak a text aloud, or compose music or sound effects, depending on the model. Played under your answer.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.audio_generate', 'lucide:audio-lines', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class AudioGenerateTool implements SetupAwareToolInterface
{
    use ToolArgumentGuards;

    public function __construct(
        private AudioGenerator $generator,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    public function setupKey(): string
    {
        return 'audio';
    }

    public function isSetUp(): bool
    {
        return $this->generator->isConfigured();
    }

    /**
     * @param string $text the exact words to speak, or for a music model a description of the piece (genre, mood, instruments)
     */
    public function __invoke(string $text): string
    {
        $text = $this->requireString(trim($text), 'text');

        $this->recorder->requireQuota();
        $result = $this->generator->generate($text);
        $this->recorder->record(MediaKind::Audio, $result, $text, $this->generator->model());

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'note' => 'The audio player is displayed under your answer: do not embed or link its address. Say briefly what it contains; do not repeat the spoken text.',
        ]);
    }
}

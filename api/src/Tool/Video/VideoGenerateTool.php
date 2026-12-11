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

namespace App\Tool\Video;

use App\Enum\MediaKind;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Media\GeneratedMediaRecorder;
use App\Media\VideoGenerator;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('video_generate', description: 'Make a short video from a detailed prompt (it can take minutes). Shown under your answer.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.video_generate', 'lucide:clapperboard', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class VideoGenerateTool implements SetupAwareToolInterface
{
    use ToolArgumentGuards;

    public function __construct(
        private VideoGenerator $generator,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    public function setupKey(): string
    {
        return 'video';
    }

    public function isSetUp(): bool
    {
        return $this->generator->isConfigured();
    }

    /**
     * @param string $prompt what to film, in English and purely visual: subject, action, camera movement, style, lighting
     */
    public function __invoke(string $prompt): string
    {
        $prompt = $this->requireString(trim($prompt), 'prompt');

        $this->recorder->requireQuota();
        $result = $this->generator->generate($prompt);
        $this->recorder->record(MediaKind::Video, $result, $prompt, $this->generator->model());

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'note' => 'The video is displayed under your answer: do not embed, link or describe its address. Say briefly what you filmed.',
        ]);
    }
}

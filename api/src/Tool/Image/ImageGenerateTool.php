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

namespace App\Tool\Image;

use App\Enum\MediaKind;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Media\GeneratedMediaRecorder;
use App\Media\ImageGenerator;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('image_generate', description: 'Draw an image from a detailed prompt. It is shown to the user under your answer.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.image_generate', 'lucide:image', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class ImageGenerateTool implements SetupAwareToolInterface
{
    use ToolArgumentGuards;

    public function __construct(
        private ImageGenerator $generator,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    public function setupKey(): string
    {
        return 'image';
    }

    public function isSetUp(): bool
    {
        return $this->generator->isConfigured();
    }

    /**
     * @param string $prompt what to draw, in English and purely visual: subject, setting, style, lighting
     * @param string $size   WIDTHxHEIGHT such as 1024x1024; omit unless the user asks for a format
     */
    public function __invoke(string $prompt, string $size = ''): string
    {
        $prompt = $this->requireString(trim($prompt), 'prompt');
        if ('' !== $size && 1 !== preg_match('/^\d{3,4}x\d{3,4}$/', $size)) {
            throw new \InvalidArgumentException('Parameter "size" must look like 1024x1024; omit it to use the default.');
        }

        $this->recorder->requireQuota();
        $result = $this->generator->generate($prompt, '' !== $size ? ['size' => $size] : []);
        $this->recorder->record(MediaKind::Image, $result, $prompt, $this->generator->model());

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'note' => 'The image is displayed under your answer: do not embed, link or describe its address. Say briefly what you drew.',
        ]);
    }
}

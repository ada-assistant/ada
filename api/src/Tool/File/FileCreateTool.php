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

namespace App\Tool\File;

use App\Enum\MediaKind;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\File\GeneratedFileBuilder;
use App\Media\GeneratedMediaRecorder;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('file_create', description: 'Create a downloadable text or code file (script, config, Markdown, JSON, HTML…) attached under your answer.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.file_create', 'lucide:file-code', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class FileCreateTool
{
    use ToolArgumentGuards;

    public function __construct(
        private GeneratedFileBuilder $builder,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    /**
     * @param string $filename the file name with its extension, e.g. "report.md" or "backup.sh"
     * @param string $content  the whole content of the file
     */
    public function __invoke(string $filename, string $content): string
    {
        $filename = $this->requireString(trim($filename), 'filename');
        $this->requireString(trim($content), 'content');

        $this->recorder->requireConversation();
        $file = $this->builder->text($filename, $content);
        $this->recorder->record(MediaKind::File, $file, $file['filename'], 'file_create', $file['filename']);

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'filename' => $file['filename'],
            'bytes' => \strlen($file['bytes']),
            'note' => 'The file is attached under your answer as a download: do not link it or paste its content again. Say briefly what it contains.',
        ]);
    }
}

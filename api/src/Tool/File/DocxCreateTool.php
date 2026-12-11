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
use App\File\OfficeFileBuilder;
use App\Media\GeneratedMediaRecorder;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('docx_create', description: 'Create a downloadable Word document (.docx) from Markdown, attached under your answer.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.docx_create', 'lucide:file-text', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class DocxCreateTool
{
    use ToolArgumentGuards;

    public function __construct(
        private OfficeFileBuilder $builder,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    /**
     * @param string $filename the file name, e.g. "letter.docx"
     * @param string $markdown the whole document as Markdown: headings, lists, tables, links, code blocks; no images, no HTML
     */
    public function __invoke(string $filename, string $markdown): string
    {
        $filename = $this->requireString(trim($filename), 'filename');
        $this->requireString(trim($markdown), 'markdown');

        $this->recorder->requireConversation();
        $file = $this->builder->docx($filename, $markdown);
        $this->recorder->record(MediaKind::File, $file, $file['filename'], 'docx_create', $file['filename']);

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'filename' => $file['filename'],
            'bytes' => \strlen($file['bytes']),
            'note' => 'The file is attached under your answer as a download: do not link it or paste its content again. Say briefly what it contains.',
        ]);
    }
}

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

#[AsTool('csv_create', description: 'Create a downloadable CSV (or TSV) table from rows, attached under your answer. Opens in Excel and Numbers.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.csv_create', 'lucide:table', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class CsvCreateTool
{
    use ToolArgumentGuards;

    public function __construct(
        private GeneratedFileBuilder $builder,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    /**
     * @param string                                 $filename  the file name, e.g. "cities.csv"; the extension follows the delimiter
     * @param list<list<string|float|int|bool|null>> $rows      the table, header row first, one list of cells per row
     * @param string                                 $delimiter "," (default), ";" (French Excel) or "tab"
     */
    public function __invoke(string $filename, array $rows, string $delimiter = ','): string
    {
        $filename = $this->requireString(trim($filename), 'filename');

        $this->recorder->requireConversation();
        $file = $this->builder->csv($filename, $rows, $delimiter);
        $this->recorder->record(MediaKind::File, $file, $file['filename'], 'csv_create', $file['filename']);

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'filename' => $file['filename'],
            'rows' => \count($rows),
            'note' => 'The file is attached under your answer as a download: do not link it or paste the table again. Say briefly what it contains.',
        ]);
    }
}

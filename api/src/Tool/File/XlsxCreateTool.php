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

#[AsTool('xlsx_create', description: 'Create a downloadable Excel workbook (.xlsx) from rows, one or several sheets, attached under your answer.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.xlsx_create', 'lucide:sheet', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class XlsxCreateTool
{
    use ToolArgumentGuards;

    public function __construct(
        private OfficeFileBuilder $builder,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    /**
     * @param string                                       $filename the file name, e.g. "budget.xlsx"
     * @param list<list<list<string|float|int|bool|null>>> $sheets   one list of rows per sheet, header row first, one list of cells per row
     * @param list<string>                                 $names    the name of each sheet, in the same order
     */
    public function __invoke(string $filename, array $sheets, array $names = []): string
    {
        $filename = $this->requireString(trim($filename), 'filename');

        $this->recorder->requireConversation();
        $file = $this->builder->xlsx($filename, $sheets, $names);
        $this->recorder->record(MediaKind::File, $file, $file['filename'], 'xlsx_create', $file['filename']);

        return ToolOutput::encode([
            'status' => 'shown_to_user',
            'filename' => $file['filename'],
            'sheets' => \count($sheets),
            'note' => 'The file is attached under your answer as a download: do not link it or paste the table again. Say briefly what it contains.',
        ]);
    }
}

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
use App\File\OfficeFileBuilder;
use App\Media\GeneratedMediaRecorder;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('csv_create', description: 'Create a downloadable CSV (or TSV) table from rows, attached under your answer. Opens in Excel and Numbers.', method: 'csv',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.csv_create', 'lucide:table', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
#[AsTool('docx_create', description: 'Create a downloadable Word document (.docx) from Markdown, attached under your answer.', method: 'docx',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.docx_create', 'lucide:file-text', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
#[AsTool('file_create', description: 'Create a downloadable text or data file (Markdown, JSON, log…) attached under your answer. Code and scripts are code artifacts instead.', method: 'text',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.file_create', 'lucide:file-code', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
#[AsTool('pdf_create', description: 'Create a downloadable PDF document from Markdown, attached under your answer.', method: 'pdf',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.pdf_create', 'lucide:file-text', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
#[AsTool('xlsx_create', description: 'Create a downloadable Excel workbook (.xlsx) from rows, one or several sheets, attached under your answer.', method: 'xlsx',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.xlsx_create', 'lucide:sheet', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, subagent: false)])]
final readonly class FileCreateTools
{
    use ToolArgumentGuards;

    private const string DOCUMENT_NOTE = 'The file is attached under your answer as a download: do not link it or paste its content again. Say briefly what it contains.';
    private const string TABLE_NOTE = 'The file is attached under your answer as a download: do not link it or paste the table again. Say briefly what it contains.';

    public function __construct(
        private GeneratedFileBuilder $files,
        private OfficeFileBuilder $office,
        private GeneratedMediaRecorder $recorder,
    ) {
    }

    /**
     * @param string                                 $filename  the file name, e.g. "cities.csv"; the extension follows the delimiter
     * @param list<list<string|float|int|bool|null>> $rows      the table, header row first, one list of cells per row
     * @param string                                 $delimiter "," (default), ";" (French Excel) or "tab"
     */
    public function csv(string $filename, array $rows, string $delimiter = ','): string
    {
        $filename = $this->requireString(trim($filename), 'filename');

        return $this->attach('csv_create', fn (): array => $this->files->csv($filename, $rows, $delimiter), ['rows' => \count($rows)], self::TABLE_NOTE);
    }

    /**
     * @param string $filename the file name, e.g. "letter.docx"
     * @param string $markdown the whole document as Markdown: headings, lists, tables, links, code blocks; no images, no HTML
     */
    public function docx(string $filename, string $markdown): string
    {
        $filename = $this->requireString(trim($filename), 'filename');
        $this->requireString(trim($markdown), 'markdown');

        return $this->attach('docx_create', fn (): array => $this->office->docx($filename, $markdown));
    }

    /**
     * @param string $filename the file name with its extension, e.g. "report.md" or "backup.sh"
     * @param string $content  the whole content of the file
     */
    public function text(string $filename, string $content): string
    {
        $filename = $this->requireString(trim($filename), 'filename');
        $this->requireString(trim($content), 'content');

        return $this->attach('file_create', fn (): array => $this->files->text($filename, $content));
    }

    /**
     * @param string $filename the file name, e.g. "report.pdf"
     * @param string $markdown the whole document as Markdown: headings, lists, tables, links, code blocks; no images, no HTML
     */
    public function pdf(string $filename, string $markdown): string
    {
        $filename = $this->requireString(trim($filename), 'filename');
        $this->requireString(trim($markdown), 'markdown');

        return $this->attach('pdf_create', fn (): array => $this->office->pdf($filename, $markdown));
    }

    /**
     * @param string                                       $filename the file name, e.g. "budget.xlsx"
     * @param list<list<list<string|float|int|bool|null>>> $sheets   one list of rows per sheet, header row first, one list of cells per row
     * @param list<string>                                 $names    the name of each sheet, in the same order
     */
    public function xlsx(string $filename, array $sheets, array $names = []): string
    {
        $filename = $this->requireString(trim($filename), 'filename');

        return $this->attach('xlsx_create', fn (): array => $this->office->xlsx($filename, $sheets, $names), ['sheets' => \count($sheets)], self::TABLE_NOTE);
    }

    /**
     * @param \Closure(): array{bytes: string, mime: string, filename: string} $build
     * @param array<string, int>|null                                          $size  what to say of its size; its bytes by default
     */
    private function attach(string $tool, \Closure $build, ?array $size = null, string $note = self::DOCUMENT_NOTE): string
    {
        $this->recorder->requireConversation();
        $file = $build();
        $this->recorder->record(MediaKind::File, $file, $file['filename'], $tool, $file['filename']);

        return ToolOutput::encode(['status' => 'shown_to_user', 'filename' => $file['filename']] + ($size ?? ['bytes' => \strlen($file['bytes'])]) + ['note' => $note]);
    }
}

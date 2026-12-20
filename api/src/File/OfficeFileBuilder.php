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

namespace App\File;

use Dompdf\Dompdf;
use Dompdf\Options as PdfOptions;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Builds the office documents the assistant may attach or an artifact exports to: a PDF or a Word file
 * from Markdown, a PDF from a slide deck, an Excel workbook from rows. The Markdown is the model's, so nothing in it may make the renderer read a file
 * or a URL: raw HTML is escaped and an image is reduced to its caption before any library sees it.
 */
final readonly class OfficeFileBuilder
{
    public const int MAX_MARKDOWN_CHARS = 200_000;
    public const int MAX_SHEETS = 20;

    private const string PDF_STYLE = <<<'CSS'
        @page { margin: 22mm 20mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; line-height: 1.45; color: #1a1a1a; }
        h1 { font-size: 20pt; margin: 0 0 10pt; }
        h2 { font-size: 15pt; margin: 16pt 0 6pt; }
        h3 { font-size: 12pt; margin: 12pt 0 4pt; }
        p, ul, ol, table, pre, blockquote { margin: 0 0 8pt; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 0.5pt solid #999; padding: 3pt 5pt; text-align: left; vertical-align: top; }
        th { background: #eee; }
        code, pre { font-family: "DejaVu Sans Mono", monospace; font-size: 9pt; }
        pre { background: #f4f4f4; padding: 6pt; white-space: pre-wrap; }
        blockquote { border-left: 2pt solid #bbb; padding-left: 8pt; color: #444; }
        a { color: #0f766e; }
        CSS;

    // 16:9 in points, the size of a PowerPoint slide
    private const int SLIDE_WIDTH = 960;
    private const int SLIDE_HEIGHT = 540;

    // background, text, accent
    public const array SLIDE_THEMES = [
        'light' => ['#ffffff', '#1a1a1a', '#0f766e'],
        'dark' => ['#15171a', '#f2f2f0', '#2dd4bf'],
        'brand' => ['#0f766e', '#ffffff', '#b6e8e0'],
    ];

    // the three placeholders are the theme's background, text and accent; dompdf sizes a box by its content, so
    // the padding is taken off the 960 x 540 pt of the page by hand
    private const string SLIDE_STYLE = <<<'CSS'
        @page { margin: 0; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 17pt; line-height: 1.4; background: %1$s; color: %2$s; }
        .slide { width: 840pt; height: 448pt; padding: 46pt 60pt; overflow: hidden; page-break-after: always; }
        .slide:last-child { page-break-after: auto; }
        .slide.title { height: 324pt; padding-top: 170pt; text-align: center; }
        h1 { font-size: 38pt; margin: 0 0 14pt; }
        h2 { font-size: 28pt; margin: 0 0 18pt; color: %3$s; }
        h3 { font-size: 20pt; margin: 0 0 10pt; }
        p, ul, ol, table, pre, blockquote { margin: 0 0 10pt; }
        li { margin-bottom: 5pt; }
        table { border-collapse: collapse; width: 100%%; font-size: 14pt; }
        th, td { border: 0.5pt solid %3$s; padding: 5pt 8pt; text-align: left; vertical-align: top; }
        code, pre { font-family: "DejaVu Sans Mono", monospace; font-size: 12pt; }
        pre { white-space: pre-wrap; border-left: 2pt solid %3$s; padding-left: 10pt; }
        a { color: %3$s; }
        CSS;

    private const array HEADING_SIZES = [1 => 20, 2 => 16, 3 => 13, 4 => 12, 5 => 11, 6 => 11];

    public function __construct(
        private GeneratedFileBuilder $files,
        #[Autowire('%kernel.cache_dir%/office')]
        private string $workDir,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function pdf(string $filename, string $markdown): array
    {
        return $this->render($filename, self::PDF_STYLE, $this->html($markdown), 'A4');
    }

    /**
     * One landscape page per slide, in the colours of the deck's theme.
     *
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function slidesPdf(string $filename, SlideDeck $deck): array
    {
        if ([] === $deck->slides || \count($deck->slides) > SlideDeck::MAX_SLIDES) {
            throw new \InvalidArgumentException(\sprintf('A presentation holds 1 to %d slides.', SlideDeck::MAX_SLIDES));
        }

        [$background, $ink, $accent] = self::SLIDE_THEMES[$deck->theme];
        $pages = '';
        foreach ($deck->slides as $index => $slide) {
            $pages .= \sprintf('<div class="slide%s">%s</div>', 0 === $index ? ' title' : '', $this->html($slide['markdown']));
        }

        return $this->render($filename, \sprintf(self::SLIDE_STYLE, $background, $ink, $accent), $pages, [0, 0, self::SLIDE_WIDTH, self::SLIDE_HEIGHT]);
    }

    /**
     * @param string|array{0: int, 1: int, 2: int, 3: int} $paper
     *
     * @return array{bytes: string, mime: string, filename: string}
     */
    private function render(string $filename, string $style, string $body, string|array $paper): array
    {
        // no remote fetch, no embedded PHP or script, and a chroot with nothing in it: the document can name no file
        $options = new PdfOptions();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols([]);
        $options->setChroot([$this->dir('empty')]);
        $options->setFontCache($this->dir('fonts'));
        $options->setTempDir($this->dir('tmp'));

        $pdf = new Dompdf($options);
        $pdf->setPaper($paper);
        $pdf->loadHtml(\sprintf('<!DOCTYPE html><html><head><meta charset="utf-8"><style>%s</style></head><body>%s</body></html>', $style, $body), 'UTF-8');
        $pdf->render();

        return $this->files->binary($this->name($filename, 'pdf'), (string) $pdf->output(), 'application/pdf');
    }

    /**
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function docx(string $filename, string $markdown): array
    {
        // PhpWord drops every line end of the HTML it is given: a code block keeps its lines as <br/>
        $html = (string) preg_replace_callback(
            '#<pre><code[^>]*>(.*?)</code></pre>#s',
            static fn (array $match): string => '<p><span style="font-family: \'Courier New\'; font-size: 9pt;">'.str_replace("\n", '<br/>', rtrim($match[1], "\n")).'</span></p>',
            $this->html($markdown),
        );

        // without it PhpWord writes "&" and "<" as they are, and Word refuses the file
        Settings::setOutputEscapingEnabled(true);
        $word = new PhpWord();
        foreach (self::HEADING_SIZES as $depth => $size) {
            $word->addTitleStyle($depth, ['size' => $size, 'bold' => true], ['spaceBefore' => 240, 'spaceAfter' => 120]);
        }
        Html::addHtml($word->addSection(), $html, false, false);

        $path = $this->filesystem->tempnam($this->dir('tmp'), 'docx');
        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);

            return $this->files->binary($this->name($filename, 'docx'), (string) file_get_contents($path), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        } finally {
            $this->filesystem->remove($path);
        }
    }

    /**
     * @param array<mixed> $sheets each sheet a list of rows, each row a list of scalar cells
     * @param array<mixed> $names  the sheet names, in the same order; a missing or unusable one is replaced
     *
     * @return array{bytes: string, mime: string, filename: string}
     */
    public function xlsx(string $filename, array $sheets, array $names = []): array
    {
        if ([] === $sheets || \count($sheets) > self::MAX_SHEETS) {
            throw new \InvalidArgumentException(\sprintf('Parameter "sheets" must hold 1 to %d sheets.', self::MAX_SHEETS));
        }

        $path = $this->filesystem->tempnam($this->dir('tmp'), 'xlsx');
        $writer = new XlsxWriter(new XlsxOptions(tempFolder: $this->dir('tmp')));
        $header = new Style(fontBold: true);
        try {
            $writer->openToFile($path);
            $names = array_values($names);
            $taken = [];
            foreach (array_values($sheets) as $index => $rows) {
                if (!\is_array($rows) || [] === $rows) {
                    throw new \InvalidArgumentException(\sprintf('Sheet %d of "sheets" must be a list of rows, with at least one row.', $index + 1));
                }

                $taken[] = $name = $this->sheetName($names[$index] ?? null, $index + 1, $taken);
                (0 === $index ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent())->setName($name);
                foreach (array_values($rows) as $r => $row) {
                    if (!\is_array($row)) {
                        throw new \InvalidArgumentException(\sprintf('Row %d of sheet "%s" must be a list of cells.', $r + 1, $name));
                    }
                    $writer->addRow(new Row(array_map(fn (mixed $cell): Cell => $this->cell($cell, $r + 1, 0 === $r ? $header : null), array_values($row))));
                }
            }
            $writer->close();

            return $this->files->binary($this->name($filename, 'xlsx'), (string) file_get_contents($path), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        } finally {
            // closing is also what removes the writer's working folder when a row was refused
            $writer->close();
            $this->filesystem->remove($path);
        }
    }

    // every cell is given its type here: a text is never handed over as a formula, whatever it starts with
    private function cell(mixed $cell, int $row, ?Style $style): Cell
    {
        return match (true) {
            null === $cell, '' === $cell => new Cell\EmptyCell(null, $style),
            \is_bool($cell) => new Cell\BooleanCell($cell, $style),
            \is_int($cell), \is_float($cell) => new Cell\NumericCell($cell, $style),
            \is_string($cell) => new Cell\StringCell(GeneratedFileBuilder::inertCell($cell), $style),
            default => throw new \InvalidArgumentException(\sprintf('Row %d holds a cell that is not a string, a number or a boolean.', $row)),
        };
    }

    /**
     * Excel refuses a blank, long or duplicate sheet name and a handful of characters.
     *
     * @param list<string> $taken
     */
    private function sheetName(mixed $name, int $position, array $taken): string
    {
        $name = \is_string($name) ? trim((string) preg_replace('#[\\\\/?*:\[\]\x00-\x1F]+#u', ' ', $name), " '") : '';
        $name = mb_substr('' === $name ? \sprintf('Sheet%d', $position) : $name, 0, 31);
        $lower = array_map(mb_strtolower(...), $taken);
        for ($suffix = 2, $unique = $name; \in_array(mb_strtolower($unique), $lower, true); ++$suffix) {
            $unique = mb_substr($name, 0, 31 - \strlen((string) $suffix) - 1).' '.$suffix;
        }

        return $unique;
    }

    private function html(string $markdown): string
    {
        if ('' === trim($markdown)) {
            throw new \InvalidArgumentException('The file would be empty.');
        }
        if (mb_strlen($markdown) > self::MAX_MARKDOWN_CHARS) {
            throw new \InvalidArgumentException(\sprintf('Parameter "markdown" exceeds %d characters: split the document.', self::MAX_MARKDOWN_CHARS));
        }
        if (!mb_check_encoding($markdown, 'UTF-8')) {
            throw new \InvalidArgumentException('The content must be valid UTF-8 text.');
        }

        $environment = new Environment(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 50, 'renderer' => ['soft_break' => ' ']]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new AutolinkExtension());
        // an <img> is what makes a renderer open a path or a URL: only its caption is kept
        $environment->addRenderer(Image::class, new class implements NodeRendererInterface {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                return $childRenderer->renderNodes($node->children());
            }
        }, 100);

        return (new MarkdownConverter($environment))->convert($markdown)->getContent();
    }

    private function name(string $filename, string $extension): string
    {
        $base = pathinfo(basename(str_replace('\\', '/', trim($filename))), \PATHINFO_FILENAME);

        return \sprintf('%s.%s', '' === $base ? 'document' : $base, $extension);
    }

    private function dir(string $name): string
    {
        $dir = $this->workDir.'/'.$name;
        $this->filesystem->mkdir($dir);

        return $dir;
    }
}

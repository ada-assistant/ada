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

use PhpOffice\PhpPresentation\DocumentLayout;
use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Shape\RichText;
use PhpOffice\PhpPresentation\Shape\RichText\Paragraph;
use PhpOffice\PhpPresentation\Slide;
use PhpOffice\PhpPresentation\Slide\Background\Color as BackgroundColor;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Bullet;
use PhpOffice\PhpPresentation\Style\Color;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Turns a slide deck into a PowerPoint file the user can go on editing: every slide is real text (a title,
 * paragraphs, bullets, a table), never a picture of it. Only text ever reaches the library: an image or a
 * link of the Markdown is reduced to its words, so the file names nothing outside itself.
 */
final readonly class PresentationFileBuilder
{
    private const string MIME = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    private const int WIDTH = 960;
    private const int MARGIN = 60;
    // per slide; what goes past them is left out, like every mark this file cannot hold
    private const int MAX_BLOCKS = 60;
    private const int MAX_ROWS = 40;
    private const int MAX_COLUMNS = 20;
    private const string FONT = 'Arial';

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
    public function pptx(string $filename, SlideDeck $deck): array
    {
        if ([] === $deck->slides || \count($deck->slides) > SlideDeck::MAX_SLIDES) {
            throw new \InvalidArgumentException(\sprintf('A presentation holds 1 to %d slides.', SlideDeck::MAX_SLIDES));
        }

        [$background, $ink, $accent] = array_map(static fn (string $hex): string => 'FF'.strtoupper(ltrim($hex, '#')), OfficeFileBuilder::SLIDE_THEMES[$deck->theme]);

        $presentation = new PhpPresentation();
        $presentation->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);
        $presentation->removeSlideByIndex(0);

        foreach ($deck->slides as $index => $content) {
            $slide = $presentation->createSlide();
            $slide->setBackground(new BackgroundColor()->setColor(new Color($background)));
            $this->fill($slide, $content['markdown'], 0 === $index, $ink, $accent);
            if ('' !== $content['notes']) {
                $slide->getNote()->createRichTextShape()->setWidth(600)->setHeight(300)->createTextRun(self::plain($content['notes']));
            }
        }

        $this->filesystem->mkdir($this->workDir.'/tmp');
        $path = $this->filesystem->tempnam($this->workDir.'/tmp', 'pptx');
        try {
            IOFactory::createWriter($presentation, 'PowerPoint2007')->save($path);
            $base = pathinfo(basename(str_replace('\\', '/', trim($filename))), \PATHINFO_FILENAME);

            return $this->files->binary(('' === $base ? 'presentation' : $base).'.pptx', (string) file_get_contents($path), self::MIME);
        } finally {
            $this->filesystem->remove($path);
        }
    }

    private function fill(Slide $slide, string $markdown, bool $isTitle, string $ink, string $accent): void
    {
        $lines = explode("\n", $markdown);
        $heading = null;
        if (1 === preg_match('/^#{1,6}\s+(.*)$/', $lines[0], $match)) {
            $heading = self::plain($match[1]);
            array_shift($lines);
        }

        if (null !== $heading) {
            $title = $slide->createRichTextShape()->setOffsetX(self::MARGIN)->setOffsetY($isTitle ? 170 : 36)->setWidth(self::WIDTH - 2 * self::MARGIN)->setHeight($isTitle ? 110 : 80);
            $title->getActiveParagraph()->getAlignment()->setHorizontal($isTitle ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER);
            $title->createTextRun($heading)->getFont()->setName(self::FONT)->setSize($isTitle ? 40 : 30)->setBold(true)->setColor(new Color($isTitle ? $ink : $accent));
        }

        [$rows, $text] = self::split($lines);
        $top = null === $heading ? 40 : ($isTitle ? 290 : 130);
        if ([] !== $text) {
            $body = $slide->createRichTextShape()->setOffsetX(self::MARGIN)->setOffsetY($top)->setWidth(self::WIDTH - 2 * self::MARGIN)->setHeight([] === $rows ? 540 - $top - 30 : 150);
            $body->setAutoFit(RichText::AUTOFIT_NORMAL);
            $first = true;
            foreach ($text as [$kind, $level, $value]) {
                $paragraph = $first ? $body->getActiveParagraph() : $body->createParagraph();
                $first = false;
                $this->paragraph($paragraph, $kind, $level, $value, $isTitle, $ink);
            }
            $top += 160;
        }

        if ([] !== $rows) {
            $columns = max(array_map(\count(...), $rows));
            $table = $slide->createTableShape($columns);
            $table->setOffsetX(self::MARGIN)->setOffsetY($top)->setWidth(self::WIDTH - 2 * self::MARGIN);
            foreach ($rows as $r => $cells) {
                $row = $table->createRow();
                for ($c = 0; $c < $columns; ++$c) {
                    $row->getCell($c)->createTextRun($cells[$c] ?? '')->getFont()->setName(self::FONT)->setSize(14)->setBold(0 === $r)->setColor(new Color('FF1A1A1A'));
                }
            }
        }
    }

    private function paragraph(Paragraph $paragraph, string $kind, int $level, string $value, bool $centered, string $ink): void
    {
        $paragraph->getAlignment()->setHorizontal($centered ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT);
        if ('bullet' === $kind || 'number' === $kind) {
            $paragraph->getAlignment()->setLevel($level)->setMarginLeft(28 + 24 * $level)->setIndent(-22);
            $paragraph->getBulletStyle()?->setBulletType('number' === $kind ? Bullet::TYPE_NUMERIC : Bullet::TYPE_BULLET)->setBulletColor(new Color($ink));
        }

        // **bold** survives as a bold run; every other mark is dropped with its text kept
        foreach (preg_split('/(\*\*.+?\*\*)/', $value, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $bold = str_starts_with($part, '**') && str_ends_with($part, '**') && \strlen($part) > 4;
            // a run keeps its own spaces: they are what separates it from the next one
            $paragraph->createTextRun(self::unmarked($bold ? substr($part, 2, -2) : $part))->getFont()
                ->setName('code' === $kind ? 'Courier New' : self::FONT)->setSize('code' === $kind ? 14 : 20)->setBold($bold)->setColor(new Color($ink));
        }
    }

    /**
     * The lines of a slide as table rows and text blocks. Markdown is read line by line: a slide holds a
     * few bullets, a table or a code block, never a document.
     *
     * @param list<string> $lines
     *
     * @return array{0: list<list<string>>, 1: list<array{0: string, 1: int, 2: string}>}
     */
    private static function split(array $lines): array
    {
        $rows = $text = [];
        $fenced = false;
        foreach ($lines as $line) {
            if (1 === preg_match('/^\s*(`{3,}|~{3,})/', $line)) {
                $fenced = !$fenced;
                continue;
            }
            if ($fenced) {
                if (\count($text) < self::MAX_BLOCKS) {
                    $text[] = ['code', 0, $line];
                }
                continue;
            }
            if ('' === trim($line)) {
                continue;
            }
            if (\count($text) >= self::MAX_BLOCKS && 1 !== preg_match('/^\s*\|/', $line)) {
                continue;
            }
            if (1 === preg_match('/^\s*\|(.+)\|\s*$/', $line, $match)) {
                // the rule under the header row carries no cell
                if (1 !== preg_match('/^[\s|:-]+$/', $match[1]) && \count($rows) < self::MAX_ROWS) {
                    $rows[] = array_map(static fn (string $cell): string => self::plain($cell), \array_slice(explode('|', $match[1]), 0, self::MAX_COLUMNS));
                }
                continue;
            }
            if (1 === preg_match('/^(\s*)(?:[-*+]|(\d+)[.)])\s+(.*)$/', $line, $match)) {
                $text[] = ['' === $match[2] ? 'bullet' : 'number', min(4, intdiv(\strlen(str_replace("\t", '  ', $match[1])), 2)), $match[3]];
                continue;
            }
            $text[] = ['text', 0, (string) preg_replace('/^(#{1,6}|>)\s+/', '', trim($line))];
        }

        return [$rows, $text];
    }

    // what is left of inline Markdown once its marks are gone: the words, and a link's text rather than its address
    private static function plain(string $text): string
    {
        return trim(self::unmarked($text));
    }

    private static function unmarked(string $text): string
    {
        $text = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text);

        return (string) preg_replace('/(\*\*|__|\*|_|~~|`)(.+?)\1/', '$2', $text);
    }
}

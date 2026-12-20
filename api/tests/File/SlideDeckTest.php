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

namespace App\Tests\File;

use App\File\GeneratedFileBuilder;
use App\File\OfficeFileBuilder;
use App\File\PresentationFileBuilder;
use App\File\SlideDeck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SlideDeckTest extends TestCase
{
    private const string DECK = "---\ntheme: dark\n---\n# Kickoff\n\nProject **Ada**\n\n---\n\n## Goals\n\n- Documents\n- [Pages](https://example.com/x)\n  - nested\n\nNote:\nSay hello first.\n\n---\n\n## Code\n\n```yaml\na: 1\n---\nb: 2\n```\n\n---\n\n## Table\n\n| Phase | Weeks |\n|---|---|\n| Design | 2 |\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_slides_'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testADeckIsCutOnRulesWithItsSettingsAndNotesApart(): void
    {
        $deck = SlideDeck::parse(self::DECK);

        self::assertSame('dark', $deck->theme);
        self::assertCount(4, $deck->slides);
        self::assertSame("# Kickoff\n\nProject **Ada**", $deck->slides[0]['markdown']);
        self::assertSame('Say hello first.', $deck->slides[1]['notes']);
        self::assertStringNotContainsString('Say hello', $deck->slides[1]['markdown']);
        // a rule inside a code block does not end the slide
        self::assertStringContainsString("a: 1\n---\nb: 2", $deck->slides[2]['markdown']);
    }

    public function testADeckWithoutSettingsIsLightAndAFirstSlideIsNotMistakenForSettings(): void
    {
        self::assertSame('light', SlideDeck::parse("# One\n---\n# Two")->theme);
        self::assertCount(2, SlideDeck::parse("# One\n---\n# Two")->slides);

        $notSettings = SlideDeck::parse("---\n# A real slide\n---\n# Two");
        self::assertCount(2, $notSettings->slides);
        self::assertSame('light', SlideDeck::parse("---\ntheme: neon\n---\n# One")->theme);
    }

    public function testEmptySlidesAreDropped(): void
    {
        self::assertCount(1, SlideDeck::parse("---\n\n---\n# Only\n---\n   \n")->slides);
        self::assertSame([], SlideDeck::parse('')->slides);
    }

    public function testNotesAreFoundHoweverTheEditorWroteTheirMark(): void
    {
        self::assertSame('Say it.', SlideDeck::parse("# One\n\nNote\\:\n\nSay it.")->slides[0]['notes']);
        self::assertSame('Say it.', SlideDeck::parse("# One\n\nnotes:\nSay it.")->slides[0]['notes']);
    }

    public function testADeckExportsToAPdfWithOnePagePerSlide(): void
    {
        $pdf = new OfficeFileBuilder(new GeneratedFileBuilder(), $this->dir)->slidesPdf('kickoff', SlideDeck::parse(self::DECK));

        self::assertSame('kickoff.pdf', $pdf['filename']);
        self::assertStringStartsWith('%PDF-', $pdf['bytes']);
        self::assertSame(4, preg_match_all('#/Type\s*/Page[^s]#', $pdf['bytes']));
        // landscape 16:9
        self::assertMatchesRegularExpression('#/MediaBox\s*\[\s*0(\.0+)?\s+0(\.0+)?\s+960(\.0+)?\s+540(\.0+)?\s*\]#', $pdf['bytes']);
    }

    public function testADeckExportsToAPowerPointFileOfRealText(): void
    {
        $pptx = new PresentationFileBuilder(new GeneratedFileBuilder(), $this->dir)->pptx('Kick off.md', SlideDeck::parse(self::DECK));

        self::assertSame('Kick off.pptx', $pptx['filename']);
        self::assertSame('application/vnd.openxmlformats-officedocument.presentationml.presentation', $pptx['mime']);

        $path = $this->dir.'/out.pptx';
        new Filesystem()->dumpFile($path, $pptx['bytes']);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $slides = [];
        for ($i = 1; false !== $xml = $zip->getFromName("ppt/slides/slide{$i}.xml"); ++$i) {
            $slides[] = $xml;
        }
        $notes = (string) $zip->getFromName('ppt/notesSlides/notesSlide2.xml');
        $zip->close();

        self::assertCount(4, $slides);
        self::assertStringContainsString('Kickoff', $slides[0]);
        // two runs, the space between them kept
        self::assertMatchesRegularExpression('#<a:t><!\[CDATA\[Project \]\]></a:t>.*<a:t><!\[CDATA\[Ada\]\]></a:t>#s', $slides[0]);
        self::assertStringContainsString('Documents', $slides[1]);
        // a link keeps its words, never its address
        self::assertStringContainsString('Pages', $slides[1]);
        self::assertStringNotContainsString('example.com', implode('', $slides));
        self::assertStringContainsString('b: 2', $slides[2]);
        self::assertStringContainsString('Design', $slides[3]);
        self::assertStringContainsString('Say hello first.', $notes);
    }

    public function testADeckWithNoSlideIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PresentationFileBuilder(new GeneratedFileBuilder(), $this->dir)->pptx('x', SlideDeck::parse(" \n"));
    }
}

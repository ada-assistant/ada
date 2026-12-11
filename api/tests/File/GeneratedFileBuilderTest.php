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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeneratedFileBuilderTest extends TestCase
{
    public function testATextFileKeepsItsContentAndIsServedAsPlainText(): void
    {
        $file = new GeneratedFileBuilder()->text('deploy.sh', "#!/bin/sh\necho hi\n");

        self::assertSame(['bytes' => "#!/bin/sh\necho hi\n", 'mime' => 'text/plain', 'filename' => 'deploy.sh'], $file);
    }

    #[DataProvider('names')]
    public function testTheNameIsCleaned(string $given, string $expected): void
    {
        self::assertSame($expected, new GeneratedFileBuilder()->text($given, 'x')['filename']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'path traversal' => ['../../etc/passwd.txt', 'passwd.txt'];
        yield 'windows path' => ['C:\\temp\\notes.md', 'notes.md'];
        yield 'accents kept' => ['Résumé final.md', 'Résumé final.md'];
        yield 'odd characters' => ['a<b>"c".txt', 'a_b_c_.txt'];
        yield 'leading dots' => ['..hidden.txt', 'hidden.txt'];
        yield 'extension case' => ['README.MD', 'README.MD'];
    }

    #[DataProvider('refusedNames')]
    public function testAnUnknownExtensionIsRefused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new GeneratedFileBuilder()->text($name, 'x');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedNames(): iterable
    {
        yield 'executable' => ['setup.exe'];
        yield 'none' => ['Makefile'];
        yield 'env file' => ['.env'];
        yield 'svg' => ['logo.svg'];
        yield 'double' => ['a.txt.exe'];
    }

    public function testAnEmptyOrBinaryContentIsRefused(): void
    {
        $builder = new GeneratedFileBuilder();

        try {
            $builder->text('a.txt', " \n");
            self::fail('empty');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('empty', $e->getMessage());
        }

        $this->expectExceptionMessage('UTF-8');
        $builder->text('a.txt', "\xff\xfe\x00");
    }

    public function testAFileOverTheLimitIsRefused(): void
    {
        $this->expectExceptionMessage('5 MB');

        new GeneratedFileBuilder()->text('big.txt', str_repeat('a', 5 * 1024 * 1024 + 1));
    }

    public function testABinaryFileIsKeptAsIsUnderACleanName(): void
    {
        $builder = new GeneratedFileBuilder();

        self::assertSame(['bytes' => "PK\x03\x04", 'mime' => 'application/zip', 'filename' => 'q1.xlsx'], $builder->binary('../q1.xlsx', "PK\x03\x04", 'application/zip'));

        $this->expectExceptionMessage('5 MB');
        $builder->binary('big.bin', str_repeat("\0", 5 * 1024 * 1024 + 1), 'application/octet-stream');
    }

    public function testACsvIsQuotedAndStartsWithABomForExcel(): void
    {
        $file = new GeneratedFileBuilder()->csv('villes.csv', [['ville', 'note'], ['Paris, FR', 'a "b"'], ['Lyon', 3.5], ['x', null], ['y', true]]);

        self::assertSame("\xEF\xBB\xBFville,note\r\n\"Paris, FR\",\"a \"\"b\"\"\"\r\nLyon,3.5\r\nx,\r\ny,true\r\n", $file['bytes']);
        self::assertSame('text/csv', $file['mime']);
        self::assertSame('villes.csv', $file['filename']);
    }

    public function testTheExtensionFollowsTheDelimiter(): void
    {
        $builder = new GeneratedFileBuilder();

        self::assertSame('a.csv', $builder->csv('a.txt', [['x', 'y']], ';')['filename']);
        self::assertStringContainsString("x;y\r\n", $builder->csv('a', [['x', 'y']], ';')['bytes']);

        $tsv = $builder->csv('data.csv', [['x', 'y']], 'tab');
        self::assertSame('data.tsv', $tsv['filename']);
        self::assertSame('text/plain', $tsv['mime']);
        self::assertStringContainsString("x\ty\r\n", $tsv['bytes']);
    }

    public function testACellCannotStartAFormula(): void
    {
        $csv = new GeneratedFileBuilder()->csv('a.csv', [['=1+1', '+cmd|x', '@SUM(A1)', '-2+3', "\t=x"], ['-5', '+33612345678', 'normal', -5, '']])['bytes'];

        self::assertStringContainsString("'=1+1,'+cmd|x,'@SUM(A1),'-2+3,\"'\t=x\"\r\n", $csv);
        self::assertStringContainsString("-5,+33612345678,normal,-5,\r\n", $csv);
    }

    /**
     * @param list<mixed> $rows
     */
    #[DataProvider('badTables')]
    public function testABadTableIsRefused(array $rows, string $delimiter = ','): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new GeneratedFileBuilder()->csv('a.csv', $rows, $delimiter);
    }

    /**
     * @return iterable<string, array{0: list<mixed>, 1?: string}>
     */
    public static function badTables(): iterable
    {
        yield 'no rows' => [[]];
        yield 'a row that is not a list' => [['text']];
        yield 'a nested cell' => [[['a', ['b']]]];
        yield 'an unknown delimiter' => [[['a']], '|'];
        yield 'only blanks' => [[[''], [null]]];
    }
}

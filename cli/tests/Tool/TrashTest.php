<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Tool\ToolCallException;
use Ada\Cli\Tool\Trash;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class TrashTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/ada-trash-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/work', 0777, true);
    }

    #[After]
    protected function cleanUp(): void
    {
        if (isset($this->base)) {
            exec('rm -rf '.escapeshellarg($this->base));
        }
    }

    public function testAnItemMovesIntoTheFolderAndComesBackByARename(): void
    {
        $trash = $this->xdg();
        file_put_contents($this->base.'/work/a.txt', 'a');

        $trashed = $trash->put($this->base.'/work/a.txt');

        self::assertSame($this->base.'/Trash/files/a.txt', $trashed);
        self::assertFileDoesNotExist($this->base.'/work/a.txt');
        self::assertTrue($trash->owns($trashed));
        self::assertFalse($trash->owns($this->base.'/work/a.txt'));
        self::assertFalse($trash->owns($this->base.'/Trash/files/sub/a.txt'));
    }

    public function testTheXdgInfoFileSaysWhereItCameFromAndWhen(): void
    {
        $trash = $this->xdg();
        file_put_contents($this->base.'/work/my file é.txt', 'a');

        $trashed = $trash->put($this->base.'/work/my file é.txt');
        $info = (string) file_get_contents($this->base.'/Trash/info/my file é.txt.trashinfo');

        self::assertMatchesRegularExpression('#^\[Trash Info\]\nPath='.preg_quote($this->base, '#').'/work/my%20file%20%C3%A9\.txt\nDeletionDate=\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\n$#', $info);

        $trash->forget($trashed);
        self::assertFileDoesNotExist($this->base.'/Trash/info/my file é.txt.trashinfo');
    }

    public function testANameAlreadyInTheTrashIsNeverReplaced(): void
    {
        foreach ([$this->xdg(), $this->flat()] as $i => $trash) {
            $dir = $this->base.'/work'.$i;
            mkdir($dir);
            foreach (['a', 'b', 'c'] as $content) {
                file_put_contents($dir.'/doc.txt', $content);
                $trash->put($dir.'/doc.txt');
            }

            $files = $i ? $this->base.'/Flat' : $this->base.'/Trash/files';
            self::assertSame(['doc 2.txt', 'doc 3.txt', 'doc.txt'], array_values(array_diff(scandir($files) ?: [], ['.', '..'])));
            self::assertSame('a', file_get_contents($files.'/doc.txt'));
            self::assertSame('c', file_get_contents($files.'/doc 3.txt'));
        }
    }

    public function testAPlanNamesTheDestinationsPutWillPickInOrder(): void
    {
        $trash = $this->xdg();
        mkdir($this->base.'/work/x');
        mkdir($this->base.'/work/y');
        file_put_contents($this->base.'/work/x/a.txt', 'x');
        file_put_contents($this->base.'/work/y/a.txt', 'y');

        $planned = $trash->plan([$this->base.'/work/x/a.txt', $this->base.'/work/y/a.txt']);
        $actual = [$trash->put($this->base.'/work/x/a.txt'), $trash->put($this->base.'/work/y/a.txt')];

        self::assertSame($planned, $actual);
    }

    public function testADirectoryTravelsWhole(): void
    {
        $trash = $this->flat();
        mkdir($this->base.'/work/dir/sub', 0777, true);
        file_put_contents($this->base.'/work/dir/sub/a.txt', 'a');

        $trashed = $trash->put($this->base.'/work/dir');

        self::assertSame('a', file_get_contents($trashed.'/sub/a.txt'));
    }

    public function testASymlinkTravelsAsALink(): void
    {
        $trash = $this->flat();
        file_put_contents($this->base.'/real.txt', 'r');
        symlink($this->base.'/real.txt', $this->base.'/work/link');

        $trashed = $trash->put($this->base.'/work/link');

        self::assertTrue(is_link($trashed));
        self::assertFileExists($this->base.'/real.txt');
    }

    public function testNothingIsDetectedWhereThereIsNoTrash(): void
    {
        self::assertNull(Trash::detect('', 'Linux'));
        self::assertNull(Trash::detect($this->base, 'Windows'));
        self::assertNull(Trash::detect($this->base.'/no-home', 'Darwin'));
    }

    public function testDetectFindsTheMacTrashAndBuildsTheXdgOne(): void
    {
        mkdir($this->base.'/home/.Trash', 0777, true);

        self::assertInstanceOf(Trash::class, Trash::detect($this->base.'/home', 'Darwin'));
        self::assertInstanceOf(Trash::class, Trash::detect($this->base.'/home', 'Linux'));
        self::assertDirectoryExists($this->base.'/home/.local/share/Trash/info');
        self::assertInstanceOf(Trash::class, Trash::detect($this->base.'/home', 'Linux', $this->base.'/data'));
        self::assertDirectoryExists($this->base.'/data/Trash/files');
    }

    public function testAMissingItemIsReportedAndLeavesNoInfoFile(): void
    {
        $trash = $this->xdg();

        try {
            $trash->put($this->base.'/work/nope.txt');
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException) {
            self::assertSame([], array_values(array_diff(scandir($this->base.'/Trash/info') ?: [], ['.', '..'])));
        }
    }

    private function xdg(): Trash
    {
        return Trash::at($this->base.'/Trash/files', $this->base.'/Trash/info') ?? throw new \LogicException('no trash');
    }

    private function flat(): Trash
    {
        return Trash::at($this->base.'/Flat') ?? throw new \LogicException('no trash');
    }
}

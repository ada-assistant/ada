<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsInfo;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class FsInfoTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function testDescribesTheRealTypeSizeDatesAndDimensionsOfAFile(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/photo.txt', (string) base64_decode(self::PNG, true));
        file_put_contents($this->root.'/doc.dat', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        file_put_contents($this->root.'/notes.pdf', "just text\n");
        touch($this->root.'/notes.pdf', strtotime('2023-06-01 12:00:00 UTC'));

        $files = json_decode($tool->call(['paths' => ['photo.txt', 'doc.dat', 'notes.pdf']]), true)['files'];

        self::assertSame('image/png', $files[0]['mime']);
        self::assertSame([1, 1], [$files[0]['width'], $files[0]['height']]);
        self::assertSame('application/pdf', $files[1]['mime']);
        self::assertSame('text/plain', $files[2]['mime']);
        self::assertSame(10, $files[2]['size']);
        self::assertStringStartsWith('2023-06-01T', $files[2]['mtime']);
        self::assertArrayNotHasKey('sha256', $files[0]);
        self::assertArrayNotHasKey('width', $files[2]);
    }

    public function testHashesOnRequest(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/a.txt', 'abc');

        $files = json_decode($tool->call(['paths' => ['a.txt'], 'hash' => true]), true)['files'];

        self::assertSame('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', $files[0]['sha256']);
    }

    public function testTheHashBudgetStopsTheHashingAndSaysSo(): void
    {
        $this->createWorkspace();
        $tool = new FsInfo(new PathGuard(Workspace::open($this->root), new DenyList()), hashBytes: 10);
        file_put_contents($this->root.'/small.txt', 'abcdef');
        file_put_contents($this->root.'/other.txt', 'abcdef');

        $files = json_decode($tool->call(['paths' => ['small.txt', 'other.txt'], 'hash' => true]), true)['files'];

        self::assertNotNull($files[0]['sha256']);
        self::assertNull($files[1]['sha256']);
        self::assertSame('hash budget reached', $files[1]['error']);
    }

    public function testADeniedPathIsRefusedForThatEntryOnlyAndAMissingOneIsAnotherError(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/.env', 'SECRET=1');
        file_put_contents($this->root.'/ok.txt', 'ok');

        $files = json_decode($tool->call(['paths' => ['.env', '../outside', 'ok.txt', 'nope.txt']]), true)['files'];

        self::assertSame('refused by local policy', $files[0]['error']);
        self::assertSame('refused by local policy', $files[1]['error']);
        self::assertSame('file', $files[2]['type']);
        self::assertSame('does not exist', $files[3]['error']);
        self::assertStringNotContainsString('SECRET', json_encode($files, \JSON_THROW_ON_ERROR));
    }

    public function testADeniedFileAndAMissingDeniedNameLookTheSame(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/.env', 'x');

        $existing = json_decode($tool->call(['paths' => ['.env']]), true)['files'][0];
        $missing = json_decode($tool->call(['paths' => ['sub/.env']]), true)['files'][0];

        self::assertSame($existing['error'], $missing['error']);
    }

    public function testALinkIsDescribedAsALinkAndNeverFollowed(): void
    {
        $tool = $this->tool();
        file_put_contents($this->root.'/real.txt', 'r');
        symlink($this->root.'/real.txt', $this->root.'/link');
        mkdir($this->root.'/dir');

        $files = json_decode($tool->call(['paths' => ['link', 'dir'], 'hash' => true]), true)['files'];

        self::assertSame('link', $files[0]['type']);
        self::assertArrayNotHasKey('sha256', $files[0]);
        self::assertArrayNotHasKey('mime', $files[0]);
        self::assertSame('directory', $files[1]['type']);
    }

    public function testAFileNotDownloadedYetIsDescribedByItsSizeAloneAndNeverOpened(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/cloud.pdf', '%PDF-1.4 content');
        $tool = new FsInfo(new PathGuard(Workspace::open($this->root), new DenyList()), isPlaceholder: static fn (): bool => true);

        $file = json_decode($tool->call(['paths' => ['cloud.pdf'], 'hash' => true]), true)['files'][0];

        self::assertSame(16, $file['size']);
        self::assertNull($file['mime']);
        self::assertNull($file['sha256']);
        self::assertSame('not downloaded', $file['error']);
    }

    public function testRefusesAMalformedList(): void
    {
        $tool = $this->tool();

        foreach ([[], ['paths' => []], ['paths' => 'a'], ['paths' => array_fill(0, FsInfo::MAX_PATHS + 1, 'a')], ['paths' => [1]]] as $arguments) {
            try {
                $tool->call($arguments);
                self::fail('The call must be refused.');
            } catch (ToolCallException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertTrue($tool->readOnly());
    }

    private function tool(): FsInfo
    {
        $this->createWorkspace();

        return new FsInfo(new PathGuard(Workspace::open($this->root), new DenyList()));
    }
}

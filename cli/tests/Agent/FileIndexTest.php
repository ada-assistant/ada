<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\FileIndex;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tests\Support\SteppingClock;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class FileIndexTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private PathGuard $guard;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->createWorkspace();
        $this->clock = new FrozenClock();
        mkdir($this->root.'/src/Tui', recursive: true);
        mkdir($this->root.'/vendor');
        file_put_contents($this->root.'/.gitignore', "vendor/\n");
        file_put_contents($this->root.'/vendor/lib.php', '');
        file_put_contents($this->root.'/.env', 'SECRET=1');
        file_put_contents($this->root.'/key.pem', 'x');
        file_put_contents($this->root.'/README.md', '');
        file_put_contents($this->root.'/src/Foo.php', '');
        file_put_contents($this->root.'/src/Tui/ChatScreen.php', '');
        symlink('/etc/hosts', $this->root.'/link');
        $this->guard = new PathGuard(Workspace::open($this->root), new DenyList());
    }

    public function testListsWhatTheWalkerAllowsAndNothingElse(): void
    {
        $paths = $this->paths((new FileIndex($this->guard, $this->clock))->search('', 50));

        self::assertContains('README.md', $paths);
        self::assertContains('src', $paths);
        self::assertNotContains('src/Foo.php', $paths);
        $all = $this->paths((new FileIndex($this->guard, $this->clock))->search('e', 50));
        foreach (['.env', 'key.pem', 'link', 'vendor/lib.php'] as $hidden) {
            self::assertNotContains($hidden, $all);
        }
    }

    public function testRanksTheBaseNameBeforeAScatteredMatch(): void
    {
        $paths = $this->paths((new FileIndex($this->guard, $this->clock))->search('chat'));

        self::assertSame(['src/Tui/ChatScreen.php'], $paths);
        self::assertSame(['src/Foo.php'], $this->paths((new FileIndex($this->guard, $this->clock))->search('sfp')));
    }

    public function testADirectoryTypedInFullListsItsContentNotItself(): void
    {
        $paths = $this->paths((new FileIndex($this->guard, $this->clock))->search('src/'));

        self::assertNotContains('src', $paths);
        self::assertContains('src/Foo.php', $paths);
        self::assertContains('src/Tui', $paths);
    }

    public function testTheListIsRefreshedOnlyAfterTheDelay(): void
    {
        $index = new FileIndex($this->guard, $this->clock);
        $index->search('');
        file_put_contents($this->root.'/new.txt', '');

        self::assertNotContains('new.txt', $this->paths($index->search('')));

        $this->clock->advance(6);
        self::assertContains('new.txt', $this->paths($index->search('')));
    }

    public function testPastTheCapAQueryNamingADirectoryIsSearchedThere(): void
    {
        $index = new FileIndex($this->guard, $this->clock, cap: 2);

        self::assertTrue($index->isTruncated());
        self::assertContains('src/Tui/ChatScreen.php', $this->paths($index->search('src/Tui/')));
    }

    public function testTheWalkStopsWhenItsTimeIsUpAndTheTopLevelIsStillThere(): void
    {
        mkdir($this->root.'/aaa/deep', recursive: true);
        for ($i = 0; $i < 30; ++$i) {
            file_put_contents($this->root.'/aaa/deep/file'.$i.'.txt', '');
        }
        file_put_contents($this->root.'/zzz.txt', '');

        $index = new FileIndex($this->guard, new SteppingClock(0.1));

        self::assertContains('zzz.txt', $this->paths($index->search('zzz')), 'a top-level entry sorted after a big directory is not lost');
        self::assertTrue($index->isTruncated(), 'the list is incomplete, so a query naming a directory searches there');
        self::assertNotContains('aaa/deep/file29.txt', $this->paths($index->search('file29')));
    }

    public function testAFastWalkIsNotTruncated(): void
    {
        $index = new FileIndex($this->guard, $this->clock);

        self::assertFalse($index->isTruncated());
    }

    public function testAPrefixThatEscapesTheRootFindsNothing(): void
    {
        $index = new FileIndex($this->guard, $this->clock, cap: 1);

        self::assertSame([], $index->search('../'));
    }

    /**
     * @param list<array{path: string, directory: bool}> $entries
     *
     * @return list<string>
     */
    private function paths(array $entries): array
    {
        return array_column($entries, 'path');
    }
}

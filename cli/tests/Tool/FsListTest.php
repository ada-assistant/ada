<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\FsList;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class FsListTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testListsTopLevelEntries(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', 'x');
        mkdir($this->root.'/dir');

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call([]), true);

        $names = array_column($result['entries'], 'name');
        sort($names);
        self::assertSame(['a.txt', 'dir'], $names);
    }

    public function testHidesDotfilesByDefault(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/.hidden', 'x');
        file_put_contents($this->root.'/visible.txt', 'x');

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call([]), true);

        self::assertSame(['visible.txt'], array_column($result['entries'], 'name'));
    }

    public function testSkipsVendorUnlessExplicitlyRequested(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/vendor');
        file_put_contents($this->root.'/vendor/autoload.php', '<?php');
        file_put_contents($this->root.'/app.php', '<?php');

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));

        $default = json_decode($tool->call([]), true);
        self::assertSame(['app.php'], $this->sortedNames($default));

        $explicit = json_decode($tool->call(['path' => 'vendor']), true);
        self::assertSame(['autoload.php'], $this->sortedNames($explicit));
    }

    public function testHonoursGitignoreUnlessAskedNotTo(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/var');
        file_put_contents($this->root.'/.gitignore', "var/\n");
        file_put_contents($this->root.'/app.php', '<?php');
        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));

        $default = json_decode($tool->call([]), true);
        $all = json_decode($tool->call(['include_ignored' => true]), true);

        self::assertSame(['app.php'], $this->sortedNames($default));
        self::assertSame(1, $default['ignored_skipped']);
        self::assertSame(['app.php', 'var'], $this->sortedNames($all));
    }

    public function testRefusesToListANonDirectory(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/file.txt', 'x');

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));

        $this->expectException(ToolCallException::class);
        $tool->call(['path' => 'file.txt']);
    }

    public function testNeverListsADenyListedFileEvenWithHiddenIncluded(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/.env', 'SECRET=x');
        file_put_contents($this->root.'/visible.txt', 'x');

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['include_hidden' => true]), true);

        self::assertSame(['visible.txt'], $this->sortedNames($result));
    }

    public function testNeverDescendsIntoADenyListedDirectory(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/.ssh');
        file_put_contents($this->root.'/.ssh/id_rsa', 'PRIVATE KEY');

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['include_hidden' => true, 'depth' => 5]), true);

        self::assertSame([], $this->sortedNames($result));
    }

    public function testNeverFollowsASymlinkOutOfTheWorkspace(): void
    {
        $this->createWorkspace();
        $outside = sys_get_temp_dir().'/ada-cli-outside-'.bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside.'/secret.txt', 'x');
        symlink($outside, $this->root.'/link-to-outside');

        try {
            $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
            $result = json_decode($tool->call(['depth' => 5]), true);

            self::assertSame([], $this->sortedNames($result));
        } finally {
            $this->removeRecursively($outside);
        }
    }

    public function testPagesWithOffsetLimitAndNextOffset(): void
    {
        $tool = $this->populated(5);

        $first = json_decode($tool->call(['limit' => 2]), true);
        self::assertSame(['f0.txt', 'f1.txt'], array_column($first['entries'], 'name'));
        self::assertSame(5, $first['total']);
        self::assertTrue($first['truncated']);
        self::assertSame(2, $first['next_offset']);

        $last = json_decode($tool->call(['limit' => 2, 'offset' => 4]), true);
        self::assertSame(['f4.txt'], array_column($last['entries'], 'name'));
        self::assertFalse($last['truncated']);
        self::assertNull($last['next_offset']);
    }

    public function testSortsByModificationTimeAndSize(): void
    {
        $tool = $this->populated(3);
        touch($this->root.'/f0.txt', 3000);
        touch($this->root.'/f1.txt', 1000);
        touch($this->root.'/f2.txt', 2000);
        file_put_contents($this->root.'/f2.txt', str_repeat('x', 50));
        touch($this->root.'/f2.txt', 2000);

        $byDate = json_decode($tool->call(['sort' => 'mtime']), true);
        self::assertSame(['f1.txt', 'f2.txt', 'f0.txt'], array_column($byDate['entries'], 'name'));

        $bySize = json_decode($tool->call(['sort' => 'size', 'descending' => true]), true);
        self::assertSame('f2.txt', $bySize['entries'][0]['name']);
    }

    public function testFiltersByExtensionDateAndSizeAndLeavesDirectoriesOut(): void
    {
        $tool = $this->populated(0);
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/a.PDF', 'xxxx');
        file_put_contents($this->root.'/b.jpg', 'x');
        file_put_contents($this->root.'/c.pdf', 'xxxxxxxx');
        touch($this->root.'/a.PDF', strtotime('2023-06-01'));
        touch($this->root.'/c.pdf', strtotime('2024-06-01'));

        self::assertSame(['a.PDF', 'c.pdf'], array_column(json_decode($tool->call(['extensions' => ['pdf']]), true)['entries'], 'name'));
        self::assertSame(['c.pdf'], array_column(json_decode($tool->call(['extensions' => ['.pdf'], 'modified_after' => '2024-01-01']), true)['entries'], 'name'));
        self::assertSame(['a.PDF'], array_column(json_decode($tool->call(['modified_before' => '2023-06-01']), true)['entries'], 'name'));
        self::assertSame(['c.pdf'], array_column(json_decode($tool->call(['min_size' => 5]), true)['entries'], 'name'));
        self::assertSame(['b.jpg'], array_column(json_decode($tool->call(['max_size' => 1]), true)['entries'], 'name'));
    }

    public function testASummaryCountsByExtensionAndYearInsteadOfListing(): void
    {
        $tool = $this->populated(0);
        mkdir($this->root.'/dir');
        file_put_contents($this->root.'/a.pdf', 'xxxx');
        file_put_contents($this->root.'/b.pdf', 'xx');
        file_put_contents($this->root.'/c.jpg', 'x');
        touch($this->root.'/a.pdf', strtotime('2023-06-01'));
        touch($this->root.'/b.pdf', strtotime('2024-06-01'));
        touch($this->root.'/c.jpg', strtotime('2024-07-01'));

        $result = json_decode($tool->call(['summary' => true]), true);

        self::assertArrayNotHasKey('entries', $result);
        self::assertSame(3, $result['total_files']);
        self::assertSame(1, $result['total_dirs']);
        self::assertSame(7, $result['total_size']);
        self::assertSame(['ext' => 'pdf', 'count' => 2, 'size' => 6], $result['by_extension'][0]);
        self::assertSame([['year' => 2023, 'count' => 1], ['year' => 2024, 'count' => 2]], $result['by_year']);
        self::assertSame('a.pdf', $result['largest'][0]['name']);
        self::assertSame('a.pdf', $result['oldest']['name']);
        self::assertSame('c.jpg', $result['newest']['name']);
    }

    public function testACharacterBudgetCutsAPageEarlyAndSaysWhereToResume(): void
    {
        $this->createWorkspace();
        for ($i = 0; $i < 300; ++$i) {
            file_put_contents($this->root.\sprintf('/%s%03d.txt', str_repeat('n', 120), $i), 'x');
        }

        $tool = new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
        $result = json_decode($tool->call(['limit' => 500]), true);

        self::assertLessThan(300, \count($result['entries']));
        self::assertTrue($result['truncated']);
        self::assertSame(\count($result['entries']), $result['next_offset']);
        self::assertLessThan(17_000, \strlen(json_encode($result['entries'], \JSON_UNESCAPED_SLASHES)));

        $seen = \count($result['entries']);
        while (null !== $result['next_offset']) {
            $result = json_decode($tool->call(['limit' => 500, 'offset' => $result['next_offset']]), true);
            $seen += \count($result['entries']);
        }

        self::assertSame(300, $seen);
    }

    public function testAnInvalidDateOrSortIsRefused(): void
    {
        $tool = $this->populated(1);

        foreach ([['modified_after' => 'not a date'], ['modified_before' => 'x'], ['sort' => 'color']] as $arguments) {
            try {
                $tool->call($arguments);
                self::fail('Expected a ToolCallException.');
            } catch (ToolCallException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function populated(int $count): FsList
    {
        $this->createWorkspace();
        for ($i = 0; $i < $count; ++$i) {
            file_put_contents($this->root.'/f'.$i.'.txt', 'x');
        }

        return new FsList(new PathGuard(Workspace::open($this->root), new DenyList()));
    }

    /**
     * @param array{entries: list<array{name: string}>} $decoded
     *
     * @return list<string>
     */
    private function sortedNames(array $decoded): array
    {
        $names = array_column($decoded['entries'], 'name');
        sort($names);

        return $names;
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Policy\PermissionStore;
use PHPUnit\Framework\TestCase;

final class PermissionStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/ada-perm-store-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->directory.'/*/*') ?: [], glob($this->directory.'/*') ?: []) as $file) {
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }
        @rmdir($this->directory);
    }

    public function testRulesAreKeptPerWorkspaceInAPrivateFile(): void
    {
        $store = new PermissionStore($this->directory.'/state/permissions.json');
        $store->add('/a', new PermissionRule('shell_run', ['npm', 'test'], false, true));
        $store->add('/b', new PermissionRule('shell_run', ['make', 'check'], true, true));

        $reloaded = new PermissionStore($this->directory.'/state/permissions.json');

        self::assertSame(['npm', 'test'], $reloaded->load('/a')[0]->prefix);
        self::assertCount(1, $reloaded->load('/a'));
        self::assertTrue($reloaded->load('/b')[0]->network);
        self::assertSame(0o600, fileperms($this->directory.'/state/permissions.json') & 0o777);
        self::assertSame(0o700, fileperms($this->directory.'/state') & 0o777);
    }

    public function testAMalformedFileIsAnEmptyStoreAndSaysSo(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory.'/p.json', '{not json');
        $store = new PermissionStore($this->directory.'/p.json');

        self::assertSame([], $store->load('/a'));
        self::assertStringContainsString('not valid JSON', (string) $store->loadError());
    }

    public function testMalformedEntriesAreDroppedNotTrusted(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory.'/p.json', json_encode(['/a' => [
            ['tool' => 'shell_run', 'prefix' => ['npm', 'test']],
            ['tool' => 'shell_run', 'prefix' => []],
            ['tool' => 'shell_run', 'prefix' => [1, 2]],
            ['tool' => 'fs_write', 'prefix' => []],
            'garbage',
        ]]));

        $rules = (new PermissionStore($this->directory.'/p.json'))->load('/a');

        self::assertCount(1, $rules);
        self::assertSame(['npm', 'test'], $rules[0]->prefix);
        self::assertTrue($rules[0]->persistent);
    }

    public function testAStoreWithoutAPathKeepsNothing(): void
    {
        $store = new PermissionStore(null);
        $store->add('/a', new PermissionRule('shell_run', ['a', 'b'], false, true));

        self::assertSame([], $store->load('/a'));
        self::assertNull($store->loadError());
    }

    public function testTwoProcessesKeepEachOthersRulesInTheSameWorkspace(): void
    {
        $path = $this->directory.'/p.json';
        $first = new PermissionStore($path);
        $second = new PermissionStore($path);

        $first->add('/a', new PermissionRule('shell_run', ['npm', 'test'], false, true));
        $second->add('/a', new PermissionRule('shell_run', ['make', 'check'], false, true));
        $second->add('/a', new PermissionRule('shell_run', ['make', 'check'], false, true));
        $second->add('/b', new PermissionRule('shell_run', ['ls', 'x'], false, true));

        $reloaded = new PermissionStore($path);
        self::assertSame([['npm', 'test'], ['make', 'check']], array_map(static fn (PermissionRule $r): array => $r->prefix, $reloaded->load('/a')));
        self::assertCount(1, $reloaded->load('/b'));
    }

    public function testRemovingARuleLeavesTheOthersAndDropsAnEmptyWorkspace(): void
    {
        $path = $this->directory.'/p.json';
        $store = new PermissionStore($path);
        $keep = new PermissionRule('shell_run', ['npm', 'test'], false, true);
        $drop = new PermissionRule('shell_run', ['make', 'check'], false, true);
        $store->add('/a', $keep);
        $store->add('/a', $drop);
        (new PermissionStore($path))->add('/a', new PermissionRule('shell_run', ['git', 'log'], false, true));

        $store->remove('/a', $drop);
        self::assertSame([['npm', 'test'], ['git', 'log']], array_map(static fn (PermissionRule $r): array => $r->prefix, $store->load('/a')));

        $store->remove('/a', $keep);
        $store->remove('/a', new PermissionRule('shell_run', ['git', 'log'], false, true));
        self::assertSame([], $store->load('/a'));
    }
}

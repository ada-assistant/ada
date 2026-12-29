<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Policy\PermissionRules;
use Ada\Cli\Policy\PermissionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PermissionRulesTest extends TestCase
{
    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('suggestions')]
    public function testSuggestsTheWordsWorthRemembering(string $command, ?array $expected): void
    {
        self::assertSame($expected, $this->rules()->suggestPrefix($command));
    }

    /**
     * @return iterable<string, array{string, list<string>|null}>
     */
    public static function suggestions(): iterable
    {
        yield 'subcommand' => ['npm test -- --watch=false', ['npm', 'test']];
        yield 'git commit' => ['git commit -m "x"', ['git', 'commit']];
        yield 'read-only command with a path' => ['ls src/', ['ls']];
        yield 'read-only with flags' => ['grep -rn foo .', ['grep']];
        yield 'bare unknown command' => ['make', null];
        yield 'flags only on an unknown command' => ['make -j4', null];
        yield 'rm' => ['rm -rf build', null];
        yield 'a named script of the package' => ['npm run build -- --watch', ['npm', 'run', 'build']];
        yield 'a script runner alone' => ['npm run', null];
        yield 'a runner with a flag' => ['npm run --silent build', null];
        yield 'a runner of anything' => ['uv run script.py', null];
        yield 'a command wrapper' => ['timeout 10 npm test', null];
        yield 'git config' => ['git config core.hooksPath x', null];
        yield 'a copy' => ['cp a b', null];
        yield 'rm even with a subword' => ['rm build', null];
        yield 'curl' => ['curl https://example.com', null];
        yield 'a console of the project and its command' => ['php bin/console cache:clear --env=test', ['php', 'bin/console', 'cache:clear']];
        yield 'a script in the working directory' => ['php artisan migrate', ['php', 'artisan', 'migrate']];
        yield 'node script' => ['node build.js', ['node', 'build.js']];
        yield 'an interpreter running inline code' => ['php -r "unlink(1);"', null];
        yield 'an interpreter on a file outside the project' => ['php /tmp/x.php', null];
        yield 'an interpreter climbing out of the project' => ['node ../x.js', null];
        yield 'a tool of the project' => ['vendor/bin/phpunit --filter Foo tests/A.php', ['vendor/bin/phpunit']];
        yield 'a tool outside the project' => ['/usr/local/bin/tool run', null];
        yield 'docker compose on the services' => ['docker compose exec php bin/console about', ['docker', 'compose', 'exec']];
        yield 'docker compose mounting at will' => ['docker compose run -v /:/host x', null];
        yield 'docker compose creating from the file' => ['docker compose up -d', null];
        yield 'docker compose building from the file' => ['docker compose build php', null];
        yield 'docker alone' => ['docker run --rm x', null];
        yield 'git push' => ['git push origin main', null];
        yield 'git reset' => ['git reset --hard', null];
        yield 'path command' => ['./scripts/deploy.sh now', ['./scripts/deploy.sh', 'now']];
        yield 'env assignment' => ['FOO=1 npm test', null];
        yield 'second word is a path' => ['composer ./x', null];
        yield 'chain' => ['npm test && npm run build', null];
        yield 'redirect' => ['npm test > out.txt', null];
        yield 'forbidden' => ['sudo make install', null];
    }

    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('prefixes')]
    public function testAHandWrittenPrefixIsAcceptedOnlyIfAClickCouldHaveRememberedIt(string $prefix, ?array $expected): void
    {
        self::assertSame($expected, $this->rules()->validatePrefix($prefix));
    }

    /**
     * @return iterable<string, array{string, list<string>|null}>
     */
    public static function prefixes(): iterable
    {
        yield 'a subcommand' => ['composer test', ['composer', 'test']];
        yield 'extra blanks' => ['  npm   test ', ['npm', 'test']];
        yield 'a read-only command alone' => ['ls', ['ls']];
        yield 'a command that needs a subcommand' => ['composer', null];
        yield 'a named script' => ['npm run build', ['npm', 'run', 'build']];
        yield 'a console command' => ['php bin/console cache:clear', ['php', 'bin/console', 'cache:clear']];
        yield 'four words' => ['php bin/console cache:clear now', null];
        yield 'a flag' => ['npm test --watch', null];
        yield 'empty' => ['   ', null];
        yield 'rm' => ['rm build', null];
        yield 'git push' => ['git push', null];
        yield 'a chain' => ['npm test && npm run build', null];
        yield 'a path' => ['./deploy.sh now', ['./deploy.sh', 'now']];
    }

    public function testARuleCoversEveryCommandStartingWithItsWords(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['npm', 'test'], false, false));

        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm test']));
        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm test --silent']));
        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm test && npm test -- x']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm tests']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm install']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm testing']));
    }

    public function testARememberedRuleNeverCoversACommandLeftRunningInTheBackground(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['npm', 'test'], false, false));

        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm test', 'background' => false]));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm test', 'background' => true]));
        self::assertNull($rules->coveringRule('shell_kill', ['task_id' => 'abc']));
    }

    public function testEverySegmentOfACompoundCommandMustBeCovered(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['npm', 'test'], false, false));

        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm test && rm -rf build']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm test; curl x']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'echo hi | npm test']));
    }

    public function testAOneWordRuleOnlyCoversTheReadOnlyFormsOfItsCommand(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['rg'], false, false));
        $rules->add(new PermissionRule('shell_run', ['sort'], false, false));

        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'rg TODO src']));
        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'rg TODO src | sort -r']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'rg --pre=sh x .']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'sort --compress-program=sh big.txt']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'sort -o out.txt in.txt']));
    }

    public function testNothingThatCanSmuggleACommandIsCovered(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['npm', 'test'], false, false));

        foreach (['npm test > /etc/x', 'npm test $(rm -rf x)', 'npm test `id`', 'npm test &', 'npm test <(ls)', "npm test\nrm x", 'FOO=1 npm test'] as $command) {
            self::assertNull($rules->coveringRule('shell_run', ['command' => $command]), $command);
        }
    }

    public function testARuleWithoutNetworkNeverCoversANetworkedCall(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['npm', 'ci'], false, false));
        $rules->add(new PermissionRule('shell_run', ['npm', 'install'], true, false));

        self::assertNull($rules->coveringRule('shell_run', ['command' => 'npm ci', 'network' => true]));
        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm ci']));
        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm install', 'network' => true]));
        self::assertNotNull($rules->coveringRule('shell_run', ['command' => 'npm install']));
    }

    public function testAForbiddenCommandIsNeverCoveredWhateverTheRules(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('shell_run', ['sudo'], true, false));

        self::assertTrue($rules->forbids('shell_run', ['command' => 'sudo ls']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'sudo ls']));
        self::assertFalse($rules->forbids('fs_write', ['command' => 'sudo ls']));
    }

    public function testAFileEditRuleCoversFsWriteAndFsEditOnly(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('fs_write', [], false, false));

        self::assertNotNull($rules->coveringRule('fs_write', ['path' => 'a', 'content' => 'b']));
        self::assertNotNull($rules->coveringRule('fs_edit', ['path' => 'a', 'old_string' => 'b', 'new_string' => 'c']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'ls']));
        self::assertNull($rules->coveringRule('fs_read', ['path' => 'a']));
    }

    public function testNoRuleCoversWhatTheProjectAttachesToAda(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('fs_write', [], false, false));
        $rules->add(new PermissionRule(PermissionRule::FS_MOVE, [], false, false));

        self::assertNull($rules->coveringRule('fs_write', ['path' => '.agents/hooks.json', 'content' => '{}']));
        self::assertNull($rules->coveringRule('fs_edit', ['files' => [['path' => 'a.php'], ['path' => './.Agents/mcp.json']]]));
        self::assertNull($rules->coveringRule('fs_move', ['from' => '.agents', 'to' => 'x']));
        self::assertNull($rules->coveringRule('fs_move', ['moves' => [['from' => 'x.json', 'to' => 'sub/.agents/hooks.json']]]));
        self::assertNotNull($rules->coveringRule('fs_write', ['path' => 'docs/.agents.md', 'content' => 'b']));
    }

    public function testAMoveRuleCoversMovesThatOverwriteNothingAndNothingElse(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule(PermissionRule::FS_MOVE, [], false, false));

        self::assertNotNull($rules->coveringRule('fs_move', ['from' => 'a', 'to' => 'b']));
        self::assertNotNull($rules->coveringRule('fs_move', ['moves' => [['from' => 'a', 'into' => 'd']], 'create_dirs' => true]));
        self::assertNull($rules->coveringRule('fs_move', ['from' => 'a', 'to' => 'b', 'overwrite' => true]));
        self::assertNull($rules->coveringRule('fs_delete', ['path' => 'a']));
        self::assertNull($rules->coveringRule('fs_write', ['path' => 'a', 'content' => 'b']));
        self::assertSame('all moves that overwrite nothing', (new PermissionRule(PermissionRule::FS_MOVE, [], false, false))->describe());
    }

    public function testAServerToolRuleCoversThatOneToolForTheSessionOnly(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('x_db_query', [], false, false));

        self::assertNotNull($rules->coveringRule('x_db_query', ['sql' => 'select 1']));
        self::assertNull($rules->coveringRule('x_db_execute', ['sql' => 'drop table a']));
        self::assertNull($rules->coveringRule('shell_run', ['command' => 'x_db_query']));
        self::assertSame('all calls of `x_db_query`', (new PermissionRule('x_db_query', [], false, false))->describe());
        self::assertNull(PermissionRule::fromArray(['tool' => 'x_db_query', 'prefix' => ['x'], 'network' => false]), 'never loaded from the disk');
    }

    public function testAMoveRuleIsNeverLoadedFromTheDisk(): void
    {
        self::assertNull(PermissionRule::fromArray(['tool' => 'fs_move', 'prefix' => ['x'], 'network' => false]));
    }

    public function testNoMoveRuleMeansNothingIsCovered(): void
    {
        $rules = $this->rules();
        $rules->add(new PermissionRule('fs_write', [], false, false));

        self::assertNull($rules->coveringRule('fs_move', ['from' => 'a', 'to' => 'b']));
    }

    public function testOnlyPersistentRulesReachTheStoreAndRevokingForgetsThem(): void
    {
        $path = sys_get_temp_dir().'/ada-perm-'.bin2hex(random_bytes(4)).'.json';
        $store = new PermissionStore($path);

        try {
            $rules = new PermissionRules('/work', $store);
            $rules->add(new PermissionRule('shell_run', ['make', 'check'], false, true));
            $rules->add(new PermissionRule('shell_run', ['make', 'lint'], false, false));

            self::assertCount(1, (new PermissionStore($path))->load('/work'));
            self::assertCount(0, (new PermissionStore($path))->load('/elsewhere'));

            $rules->revoke(0);
            self::assertSame([], (new PermissionStore($path))->load('/work'));
            self::assertCount(1, $rules->all());
        } finally {
            @unlink($path);
        }
    }

    private function rules(): PermissionRules
    {
        return new PermissionRules('/work', new PermissionStore(null));
    }
}

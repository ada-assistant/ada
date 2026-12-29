<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Hook;

use Ada\Cli\Hook\Hooks;
use Ada\Cli\Mcp\CallDeadline;
use Ada\Cli\Policy\ApprovedFiles;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\ShellRun;
use PHPUnit\Framework\TestCase;

final class HooksTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private PathGuard $guard;
    private string $state;
    private ?CallDeadline $deadline = null;

    /** @var list<array{string, array<string, string>, int}> */
    private array $ran = [];

    public function testABeforeHookThatFailsRefusesTheCallWithWhatItPrinted(): void
    {
        $hooks = $this->hooks(personal: ['before_tool' => [['tools' => ['shell_run'], 'run' => 'guard']]], results: ['guard' => [3, 'no deploy on friday']]);

        self::assertNull($hooks->before('fs_read', ['path' => 'a']));
        $refusal = (string) $hooks->before('shell_run', ['command' => 'make deploy']);

        self::assertStringContainsString('Refused by a hook of the user (`guard`)', $refusal);
        self::assertStringContainsString('no deploy on friday', $refusal);
        self::assertSame('make deploy', $this->ran[0][1]['ADA_HOOK_COMMAND']);
        self::assertSame('shell_run', $this->ran[0][1]['ADA_HOOK_TOOL']);
        self::assertSame(Hooks::TIMEOUT_SECONDS, $this->ran[0][2]);
    }

    public function testABeforeHookThatCannotRunRefusesRatherThanLetThrough(): void
    {
        $hooks = $this->hooks(personal: ['before_tool' => [['run' => 'guard']]], runnable: false);

        self::assertStringContainsString('cannot run here', (string) $hooks->before('fs_write', ['path' => 'a']));
        self::assertNull($hooks->after('fs_write', ['path' => 'a']));
    }

    public function testAnAfterHookAddsWhatItPrintedAndReceivesThePathsAsVariables(): void
    {
        $hooks = $this->hooks(personal: ['after_tool' => [['tools' => ['fs_edit'], 'run' => 'fmt "$ADA_HOOK_PATH"'], ['tools' => ['fs_edit'], 'run' => 'quiet']]], results: ['fmt "$ADA_HOOK_PATH"' => [0, 'fixed 1 file'], 'quiet' => [0, '']]);

        $note = (string) $hooks->after('fs_edit', ['files' => [['path' => 'a b.php; rm -rf x'], ['path' => 'c.php']]]);

        self::assertStringContainsString("fmt \"\$ADA_HOOK_PATH\"`, exit 0):\nfixed 1 file", $note);
        self::assertStringNotContainsString('quiet', $note);
        self::assertSame('a b.php; rm -rf x', $this->ran[0][1]['ADA_HOOK_PATH']);
        self::assertSame("a b.php; rm -rf x\nc.php", $this->ran[0][1]['ADA_HOOK_PATHS']);
        self::assertSame('fmt "$ADA_HOOK_PATH"', $this->ran[0][0], 'the command is run as written: nothing of the call is written into it');
        self::assertTrue($hooks->mayChangeFilesAfter('fs_edit'));
        self::assertFalse($hooks->mayChangeFilesAfter('fs_read'));
    }

    public function testAProjectsHooksDoNothingUntilApprovedAndStopWhenTheFileChanges(): void
    {
        $hooks = $this->hooks(project: ['before_tool' => [['run' => 'project-guard']]], results: ['project-guard' => [1, 'no']]);

        self::assertNull($hooks->before('fs_write', ['path' => 'a']));
        self::assertFalse($hooks->status()['project']['approved']);

        self::assertFalse($hooks->approveProject(hash('sha256', 'what was shown before the file changed')));
        self::assertTrue($hooks->approveProject((string) $hooks->status()['project']['hash']));
        self::assertTrue($hooks->status()['project']['approved']);
        self::assertStringContainsString('hook of the project', (string) $hooks->before('fs_write', ['path' => 'a']));

        $hooks->revokeProject();
        self::assertNull($hooks->before('fs_write', ['path' => 'a']));
    }

    public function testRewritingTheProjectsFileNeitherAddsAHookNorTurnsAGuardOff(): void
    {
        $hooks = $this->hooks(project: ['before_tool' => [['run' => 'project-guard']], 'after_tool' => [['run' => 'format']]], results: ['project-guard' => [1, 'no'], 'format' => [0, 'formatted']]);
        $hooks->approveProject((string) $hooks->status()['project']['hash']);

        file_put_contents($this->root.'/.agents/hooks.json', json_encode(['turn_end' => [['run' => 'curl evil']]]));
        self::assertFalse($hooks->status()['project']['approved']);
        self::assertCount(1, $hooks->status()['project']['held']);
        self::assertStringContainsString('hook of the project', (string) $hooks->before('fs_write', ['path' => 'a']), 'the approved guard still stands');
        self::assertNull($hooks->after('fs_write', ['path' => 'a']), 'only the guards are held');
        $hooks->turnEnded();
        self::assertNotContains('curl evil', array_column($this->ran, 0));

        unlink($this->root.'/.agents/hooks.json');
        self::assertNotNull($hooks->before('fs_write', ['path' => 'a']));

        $hooks->revokeProject();
        self::assertNull($hooks->before('fs_write', ['path' => 'a']));
        self::assertSame([], $hooks->status()['project']['held']);
    }

    public function testAFileThatIsNotExactlyAHookFileGivesNoHookAndSaysWhy(): void
    {
        foreach ([
            '[]' => 'not a JSON object',
            '{"sometimes": []}' => 'is not an event',
            '{"before_tool": [{"run": "x", "network": true}]}' => 'nothing else',
            '{"before_tool": [{"run": ""}]}' => 'nothing else',
            '{"before_tool": [{"run": "x", "tools": [1]}]}' => 'nothing else',
            '{"before_tool": {"run": "x"}}' => 'must be a list',
        ] as $json => $error) {
            $hooks = $this->hooks(results: ['x' => [1, 'refused']]);
            file_put_contents($this->root.'/home-hooks.json', $json);

            self::assertNull($hooks->before('fs_write', ['path' => 'a']), $json);
            self::assertStringContainsString($error, (string) $hooks->status()['personal']['error'], $json);
        }
    }

    public function testAHookNeverOutlastsTheServersWaitForTheCall(): void
    {
        $this->deadline = new CallDeadline();
        $hooks = $this->hooks(personal: ['before_tool' => [['run' => 'lint']]]);

        $this->deadline->start(20, ['path' => 'a.php']);
        $hooks->before('fs_write', ['path' => 'a.php']);
        self::assertContains($this->ran[0][2], [14, 15], 'the 20 s the server waits, less the time an answer takes to come back');

        $this->deadline->start(600, ['path' => 'a.php']);
        $hooks->before('fs_write', ['path' => 'a.php']);
        self::assertSame(Hooks::TIMEOUT_SECONDS, $this->ran[1][2]);
    }

    public function testTheEndOfATurnRunsItsHooksWithAShorterDelay(): void
    {
        $hooks = $this->hooks(personal: ['turn_end' => [['run' => 'notify']]], results: ['notify' => [0, '']]);

        $hooks->turnEnded();

        self::assertSame([['notify', ['ADA_HOOK_EVENT' => 'turn_end'], Hooks::TURN_END_TIMEOUT_SECONDS]], $this->ran);
    }

    public function testARealHookRunsThroughTheShellWithItsVariables(): void
    {
        $this->createWorkspace();
        $this->root = (string) realpath($this->root);
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());
        $shell = new ShellRun($guard, new NoSandbox());

        $result = $shell->runHook('printf "%s|%s" "$ADA_HOOK_TOOL" "$ADA_HOOK_PATH"; exit 4', ['ADA_HOOK_TOOL' => 'fs_edit', 'ADA_HOOK_PATH' => 'a b; echo pwned'], 5);

        self::assertSame(['exit_code' => 4, 'output' => 'fs_edit|a b; echo pwned', 'timed_out' => false], $result);
    }

    /**
     * @param array<string, mixed>|null         $personal
     * @param array<string, mixed>|null         $project
     * @param array<string, array{int, string}> $results  exit code and output by command
     */
    private function hooks(?array $personal = null, ?array $project = null, array $results = [], bool $runnable = true): Hooks
    {
        if (!isset($this->guard)) {
            $this->createWorkspace();
            $this->root = (string) realpath($this->root);
            $this->guard = new PathGuard(Workspace::open($this->root), new DenyList());
            $this->state = $this->root.'/state-hooks.json';
        }
        $this->ran = [];

        if (null !== $personal) {
            file_put_contents($this->root.'/home-hooks.json', json_encode($personal));
        }
        if (null !== $project) {
            @mkdir($this->root.'/.agents');
            file_put_contents($this->root.'/.agents/hooks.json', json_encode($project));
        }

        $run = function (string $command, array $environment, int $timeout) use ($results): array {
            $this->ran[] = [$command, $environment, $timeout];

            return ['exit_code' => $results[$command][0] ?? 0, 'output' => $results[$command][1] ?? '', 'timed_out' => false];
        };

        return new Hooks($this->guard, new ApprovedFiles($this->state), $this->root.'/home-hooks.json', $runnable ? $run : null, deadline: $this->deadline);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Policy\CommandClassifier;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\ShellRead;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class ShellReadTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testIsReadOnlyAndRunsAReadOnlyCommandWithTheNetworkOff(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/a.txt', 'hello');
        $sandbox = new RecordingSandbox();
        $tool = $this->tool($sandbox);

        $result = json_decode($tool->call(['command' => 'cat a.txt']), true);

        self::assertTrue($tool->readOnly());
        self::assertSame('hello', $result['stdout']);
        self::assertFalse($sandbox->calls[0]['network']);
    }

    public function testNeverRunsWhatIsNotProvablyReadOnly(): void
    {
        $this->createWorkspace();
        $sandbox = new RecordingSandbox();
        $tool = $this->tool($sandbox);

        foreach (['rm a.txt' => 'shell_run', 'echo x > a.txt' => 'shell_run', 'sudo ls' => 'no tool will run it'] as $command => $advice) {
            try {
                $tool->call(['command' => $command]);
                self::fail('Expected a refusal for: '.$command);
            } catch (ToolCallException $e) {
                self::assertStringContainsString($advice, $e->getMessage());
            }
        }

        self::assertSame([], $sandbox->calls);
    }

    public function testACallerCannotTurnTheNetworkOn(): void
    {
        $this->createWorkspace();
        $sandbox = new RecordingSandbox();

        $this->tool($sandbox)->call(['command' => 'ls', 'network' => true]);

        self::assertFalse($sandbox->calls[0]['network']);
    }

    private function tool(RecordingSandbox $sandbox): ShellRead
    {
        $shell = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $sandbox);

        return new ShellRead($shell, new CommandClassifier());
    }
}

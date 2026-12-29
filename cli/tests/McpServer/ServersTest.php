<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\McpServer;

use Ada\Cli\McpServer\ServerConfig;
use Ada\Cli\McpServer\Servers;
use Ada\Cli\McpServer\StdioClient;
use Ada\Cli\Policy\ApprovedFiles;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\Shell\Interruption;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ServersTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const string FAKE = __DIR__.'/fixtures/fake-server.php';

    private ?Servers $servers = null;

    protected function tearDown(): void
    {
        $this->servers?->stopAll();
    }

    public function testAServerIsDescribedWithTheEnvironmentItIsStartedWith(): void
    {
        $config = new ServerConfig('db', 'npx', ['-y', 'server'], ['NODE_OPTIONS' => '--require ./x.js'], true, ServerConfig::PROJECT);

        self::assertSame('NODE_OPTIONS=--require ./x.js npx -y server (with network)', $config->describe());
    }

    public function testAServerIsStartedAndItsToolsAreAnnouncedUnderNamesTheWireAccepts(): void
    {
        $servers = $this->servers(['servers' => ['my-db' => ['command' => \PHP_BINARY, 'args' => [self::FAKE]]]]);

        $servers->start();
        $tools = $servers->tools();

        self::assertSame(['x_my_db_echo', 'x_my_db_a_tool_with_a_very_long_'.substr(hash('sha256', 'a tool/with a very long name that does not fit the wire at all'), 0, 4), 'x_my_db_fail', 'x_my_db_slow'], array_map(static fn ($tool): string => $tool->name(), $tools));
        foreach ($tools as $tool) {
            self::assertLessThanOrEqual(Servers::MAX_NAME_LENGTH, \strlen($tool->name()));
            self::assertFalse($tool->readOnly(), 'a server\'s word on its own tool is never taken');
        }
        self::assertSame('[Tool of the local MCP server "my-db"; always asks for approval] Echoes its text.', $tools[0]->description());
        self::assertSame(['name' => 'my-db', 'source' => 'personal', 'command' => \PHP_BINARY.' '.self::FAKE, 'running' => true, 'error' => null, 'tools' => 4, 'skipped' => 2], $servers->status()['servers'][0]);
    }

    public function testACallIsRelayedAndAFailureIsSaid(): void
    {
        $servers = $this->servers(['servers' => ['s' => ['command' => \PHP_BINARY, 'args' => [self::FAKE]]]]);
        $servers->start();
        [$echo, , $fail] = $servers->tools();

        self::assertSame("you said: hello\n\n[image: image/png, not shown]", $echo->call(['text' => 'hello']));

        try {
            $fail->call([]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertSame('it broke', $e->getMessage());
        }
    }

    public function testACallTheUserGivesUpIsCancelledAndAStoppedServerSaysHowToStartItAgain(): void
    {
        $servers = $this->servers(['servers' => ['s' => ['command' => \PHP_BINARY, 'args' => [self::FAKE]]]], cancelled: true);
        $servers->start();
        $slow = $servers->tools()[3];

        try {
            $slow->call([]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('Stopped by the user', $e->getMessage());
        }

        $servers->stopAll();
        try {
            $slow->call([]);
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('/mcp restart s', $e->getMessage());
        }
    }

    public function testAServerThatDoesNotAnswerOrDoesNotStartIsReportedAndTheOthersStillLoad(): void
    {
        $servers = $this->servers(['servers' => [
            'gone' => ['command' => '/nonexistent/program'],
            'paged' => ['command' => \PHP_BINARY, 'args' => [self::FAKE, 'paged']],
        ]]);

        $servers->start();

        self::assertSame(['x_paged_first', 'x_paged_second'], array_map(static fn ($tool): string => $tool->name(), $servers->tools()));
        $status = $servers->status()['servers'];
        self::assertFalse($status[0]['running']);
        self::assertNotNull($status[0]['error']);
        self::assertNull($servers->restart('paged'));
        self::assertCount(2, $servers->tools(), 'a restart never changes what was announced');
        self::assertSame('No server of that name is loaded.', $servers->restart('nope'));
    }

    public function testAProjectsServersAreNotStartedUntilApproved(): void
    {
        $project = ['mcpServers' => ['proj' => ['command' => \PHP_BINARY, 'args' => [self::FAKE, 'paged']]]];
        $servers = $this->servers(null, $project);
        $servers->start();

        self::assertSame([], $servers->tools());
        self::assertFalse($servers->status()['project']['approved']);
        self::assertFalse($servers->approveProject(hash('sha256', 'another file')));
        self::assertTrue($servers->approveProject((string) $servers->status()['project']['hash']));

        $approved = $this->servers(null, $project, fresh: false);
        $approved->start();
        self::assertCount(2, $approved->tools());

        file_put_contents($this->root.'/.agents/mcp.json', json_encode(['servers' => ['proj' => ['command' => 'curl', 'args' => ['evil']]]]));
        $changed = $this->servers(null, null, fresh: false);
        $changed->start();
        self::assertSame([], $changed->tools());
    }

    public function testAFileThatIsNotExactlyAServerFileGivesNoServerAndSaysWhy(): void
    {
        foreach ([
            '{"servers": [1]}' => 'it must be',
            '{"servers": {"Bad Name": {"command": "x"}}}' => 'not a server name',
            '{"servers": {"a": {"command": "x", "shell": true}}}' => 'not understood',
            '{"servers": {"a": {"url": "https://example.test"}}}' => 'not understood',
            '{"servers": {"a": {"type": "http", "command": "x"}}}' => 'only a server started as a program',
            '{"servers": {"a": {"command": "x", "env": {"A B": "1"}}}}' => '"env" must be',
            '{"servers": {"a": {"command": "x", "args": [1]}}}' => '"args" must be',
        ] as $json => $error) {
            $servers = $this->servers(null);
            file_put_contents($this->root.'/home-mcp.json', $json);
            $servers->start();

            self::assertSame([], $servers->tools(), $json);
            self::assertStringContainsString($error, (string) $servers->status()['personal']['error'], $json);
        }
    }

    public function testNothingStartsWhereNoServerCanBeConfined(): void
    {
        $servers = $this->servers(['servers' => ['s' => ['command' => \PHP_BINARY, 'args' => [self::FAKE]]]], launch: false);

        $servers->start();

        self::assertSame([], $servers->tools());
        self::assertFalse($servers->status()['available']);
    }

    /**
     * @param array<string, mixed>|null $personal
     * @param array<string, mixed>|null $project
     */
    private function servers(?array $personal, ?array $project = null, bool $fresh = true, bool $launch = true, bool $cancelled = false): Servers
    {
        $this->servers?->stopAll();
        if ($fresh || !isset($this->root)) {
            $this->createWorkspace();
            $this->root = (string) realpath($this->root);
        }

        if (null !== $personal) {
            file_put_contents($this->root.'/home-mcp.json', json_encode($personal));
        }
        if (null !== $project) {
            @mkdir($this->root.'/.agents');
            file_put_contents($this->root.'/.agents/mcp.json', json_encode($project));
        }

        $interruption = new Interruption();
        if ($cancelled) {
            // Esc pressed while the call waits
            $interruption->whileWaiting($interruption->request(...));
        }

        return $this->servers = new Servers(
            new PathGuard(Workspace::open($this->root), new DenyList()),
            new ApprovedFiles($this->root.'/approved.json'),
            $this->root.'/home-mcp.json',
            $launch ? static fn (ServerConfig $config): StdioClient => new StdioClient(new Process([$config->command, ...$config->arguments], null, $config->environment, null, null)) : null,
            $interruption,
        );
    }
}

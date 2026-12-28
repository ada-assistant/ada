<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\GitHubAdapter;
use Ada\Cli\Tests\Forge\FakeForgeClient;
use Ada\Cli\Tests\Forge\ForgeFixtures;
use Ada\Cli\Tool\ForgeRead;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForgeReadTest extends TestCase
{
    private const array PULL = ['number' => 7, 'title' => 'T', 'state' => 'open', 'head' => ['ref' => 'feat/x', 'sha' => 'abc'], 'base' => ['ref' => 'main']];

    /** @var list<int> */
    private array $slept = [];

    public function testIsReadOnlyAndNamesTheRepositoryItReads(): void
    {
        $tool = $this->tool(new FakeForgeClient());

        self::assertSame('forge_read', $tool->name());
        self::assertTrue($tool->readOnly());
        self::assertStringContainsString('GitHub acme/app', $tool->description());
        self::assertSame(ForgeRead::OPERATIONS, $tool->inputSchema()['properties']['operation']['enum']);
    }

    public function testListsAndViews(): void
    {
        $client = new FakeForgeClient([
            'GET repos/acme/app/pulls' => [self::PULL],
            'GET repos/acme/app/pulls/7' => self::PULL,
            'GET repos/acme/app/actions/jobs/11/logs' => "boom\n",
        ]);
        $tool = $this->tool($client);

        self::assertSame([7], array_column(self::decode($tool->call(['operation' => 'pr_list', 'limit' => 500]))['pull_requests'], 'number'));
        self::assertSame(50, $client->requests[0]['query']['per_page']);

        $view = self::decode($tool->call(['operation' => 'pr_view', 'number' => 7, 'include' => ['comments']]));
        self::assertSame([], $view['comments']);
        self::assertArrayNotHasKey('diff', $view);

        self::assertSame(['job_id' => 11, 'log' => "boom\n"], self::decode($tool->call(['operation' => 'job_log', 'job_id' => '11'])));
    }

    public function testWithoutANumberItReadsThePullRequestOfTheCurrentBranch(): void
    {
        $client = new FakeForgeClient(['GET repos/acme/app/pulls' => [self::PULL], 'GET repos/acme/app/pulls/7' => self::PULL]);

        $checks = self::decode($this->tool($client)->call(['operation' => 'pr_checks']));

        self::assertSame('acme:feat/x', $client->requests[0]['query']['head']);
        self::assertSame(['number' => 7, 'state' => 'none', 'finished' => true, 'checks' => []], $checks);
    }

    public function testABranchWithoutAPullRequestIsPointedAtItsRuns(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No pull request for the current branch `feat/x`');

        $this->tool(new FakeForgeClient())->call(['operation' => 'pr_view']);
    }

    public function testWaitingPollsUntilTheChecksAreFinished(): void
    {
        $polls = 0;
        $client = new FakeForgeClient([
            'GET repos/acme/app/pulls/7' => self::PULL,
            'GET repos/acme/app/commits/abc/check-runs' => static function () use (&$polls): array {
                return ['check_runs' => [['id' => 1, 'name' => 'tests', 'status' => ++$polls < 3 ? 'in_progress' : 'completed', 'conclusion' => 'success']]];
            },
        ]);
        $progress = [];

        $checks = self::decode($this->tool($client)->callStreaming(['operation' => 'pr_checks', 'number' => 7, 'wait' => true], static function (array $lines) use (&$progress): void {
            $progress[] = $lines[0];
        }));

        self::assertSame('passing', $checks['state']);
        self::assertTrue($checks['finished']);
        self::assertSame([10, 10], $this->slept);
        self::assertSame(['1 of 1 checks still running…', '1 of 1 checks still running…'], $progress);
    }

    public function testWaitingGivesTheHandBackBeforeTheServerGivesUpOnTheCall(): void
    {
        $client = new FakeForgeClient([
            'GET repos/acme/app/pulls/7' => self::PULL,
            'GET repos/acme/app/commits/abc/check-runs' => ['check_runs' => [['id' => 1, 'name' => 'tests', 'status' => 'queued']]],
        ]);

        $checks = self::decode($this->tool($client)->call(['operation' => 'pr_checks', 'number' => 7, 'wait' => true]));

        self::assertFalse($checks['finished']);
        self::assertSame('pending', $checks['state']);
        self::assertLessThanOrEqual(45, array_sum($this->slept));

        $this->slept = [];
        $this->tool($client)->call(['operation' => 'pr_checks', 'number' => 7]);
        self::assertSame([], $this->slept);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('refusedArguments')]
    public function testArgumentsAreReadStrictlyBeforeAnythingIsSent(array $arguments): void
    {
        $client = new FakeForgeClient();

        try {
            $this->tool($client)->call($arguments);
            self::fail('Expected a refusal.');
        } catch (ToolCallException) {
            self::assertSame([], $client->requests);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedArguments(): iterable
    {
        yield 'no operation' => [[]];
        yield 'a write operation' => [['operation' => 'pr_merge', 'number' => 7]];
        yield 'a number that is a path' => [['operation' => 'pr_view', 'number' => '7/merge']];
        yield 'a negative number' => [['operation' => 'issue_view', 'number' => -1]];
        yield 'a missing run' => [['operation' => 'run_view']];
        yield 'a branch that is an option' => [['operation' => 'run_list', 'branch' => '--repo=x']];
        yield 'an unknown state' => [['operation' => 'pr_list', 'state' => 'draft']];
        yield 'an unknown include' => [['operation' => 'pr_view', 'number' => 7, 'include' => ['files']]];
        yield 'a wait that is not a flag' => [['operation' => 'pr_checks', 'number' => 7, 'wait' => 'yes']];
    }

    public function testAFailureOfTheForgeIsAToolError(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('GitHub: Not Found');

        $this->tool(new FakeForgeClient(['GET repos/acme/app/issues/9' => new ForgeException('GitHub: Not Found')]))->call(['operation' => 'issue_view', 'number' => 9]);
    }

    private function tool(FakeForgeClient $client): ForgeRead
    {
        $commands = [];

        return new ForgeRead(ForgeFixtures::github(), new GitHubAdapter($client, ForgeFixtures::github()), ForgeFixtures::transport($commands), function (int $seconds): void {
            $this->slept[] = $seconds;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        return json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    }
}

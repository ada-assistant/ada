<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\GitHubAdapter;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Policy\PlanMode;
use Ada\Cli\Tests\Forge\FakeForgeClient;
use Ada\Cli\Tests\Forge\ForgeFixtures;
use Ada\Cli\Tool\ForgeWrite;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForgeWriteTest extends TestCase
{
    /** @var list<list<string>> */
    private array $git = [];

    public function testAlwaysNeedsAnApproval(): void
    {
        $tool = $this->tool(new FakeForgeClient());

        self::assertSame('forge_write', $tool->name());
        self::assertFalse($tool->readOnly());
        self::assertSame(ForgeWrite::OPERATIONS, $tool->inputSchema()['properties']['operation']['enum']);
    }

    public function testOpensAPullRequestFromTheCurrentBranch(): void
    {
        $client = new FakeForgeClient(['POST repos/acme/app/pulls' => ['number' => 8, 'title' => '--title', 'state' => 'open', 'html_url' => 'https://x/8']]);

        $pull = json_decode($this->tool($client)->call(['operation' => 'pr_create', 'title' => '--title', 'body' => '-F /etc/passwd', 'base' => 'main', 'draft' => true]), true);

        self::assertSame(8, $pull['number']);
        self::assertSame(['title' => '--title', 'body' => '-F /etc/passwd', 'head' => 'feat/x', 'base' => 'main', 'draft' => true], $client->requests[0]['body']);
    }

    public function testARefusedPullRequestSuggestsPushingFirst(): void
    {
        $client = new FakeForgeClient(['POST repos/acme/app/pulls' => new ForgeException('GitHub: Validation Failed (HTTP 422)')]);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('If `feat/x` is not on the remote yet, run the push operation first.');
        $this->tool($client)->call(['operation' => 'pr_create', 'title' => 'T', 'base' => 'main']);
    }

    public function testPushFetchAndPullGoThroughTheGitTransport(): void
    {
        $tool = $this->tool(new FakeForgeClient());

        self::assertSame(['pushed' => 'feat/x', 'remote' => 'origin', 'output' => 'done'], json_decode($tool->call(['operation' => 'push']), true));
        $tool->call(['operation' => 'fetch']);
        $tool->call(['operation' => 'pull']);

        $transfers = array_values(array_filter($this->git, static fn (array $command): bool => \in_array($command[0], ['push', 'fetch', 'pull'], true)));
        self::assertSame(['push', 'fetch', 'pull'], array_column($transfers, 0));
    }

    public function testCommentsMergesAndReruns(): void
    {
        $client = new FakeForgeClient();
        $tool = $this->tool($client);

        $tool->call(['operation' => 'pr_comment', 'number' => 7, 'body' => 'Done']);
        $tool->call(['operation' => 'pr_merge', 'number' => 7]);
        $tool->call(['operation' => 'issue_create', 'title' => 'Bug']);
        $tool->call(['operation' => 'ci_rerun', 'run_id' => 900]);
        $tool->call(['operation' => 'ci_rerun', 'run_id' => 900, 'failed_only' => false]);

        self::assertSame([
            'POST repos/acme/app/issues/7/comments',
            'PUT repos/acme/app/pulls/7/merge',
            'POST repos/acme/app/issues',
            'POST repos/acme/app/actions/runs/900/rerun-failed-jobs',
            'POST repos/acme/app/actions/runs/900/rerun',
        ], $client->calls());
        self::assertSame(['merge_method' => 'merge'], $client->requests[1]['body']);
        self::assertSame(['title' => 'Bug', 'body' => ''], $client->requests[2]['body']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('refusedArguments')]
    public function testNothingIsSentOnArgumentsItCannotRead(array $arguments): void
    {
        $client = new FakeForgeClient();

        try {
            $this->tool($client)->call($arguments);
            self::fail('Expected a refusal.');
        } catch (ToolCallException) {
            self::assertSame([], $client->requests);
            self::assertSame([], array_filter($this->git, static fn (array $command): bool => \in_array($command[0], ['push', 'fetch', 'pull'], true)));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedArguments(): iterable
    {
        yield 'a read operation' => [['operation' => 'pr_view', 'number' => 7]];
        yield 'a forced push' => [['operation' => 'push --force']];
        yield 'a pull request without a title' => [['operation' => 'pr_create', 'body' => 'x']];
        yield 'a base that is an option' => [['operation' => 'pr_create', 'title' => 'T', 'base' => '--head=evil']];
        yield 'a merge without a number' => [['operation' => 'pr_merge']];
        yield 'an unknown merge method' => [['operation' => 'pr_merge', 'number' => 7, 'method' => 'force']];
        yield 'an empty comment' => [['operation' => 'pr_comment', 'number' => 7, 'body' => ' ']];
        yield 'a title that is too long' => [['operation' => 'issue_create', 'title' => str_repeat('a', 301)]];
        yield 'a rerun without a run' => [['operation' => 'ci_rerun']];
    }

    public function testPlanModeAndAMissingApprovalBothRefuseIt(): void
    {
        $arguments = ['operation' => 'push'];
        $plan = new PlanMode();
        $policy = new LocalPolicy(new ApprovalLedger(), new CommandPolicy(), planMode: $plan);

        self::assertStringContainsString('no matching human approval', (string) $policy->authorize('c1', ForgeWrite::NAME, false, $arguments)?->message);

        $plan->enter();
        self::assertStringContainsString('plan mode', (string) $policy->authorize('c1', ForgeWrite::NAME, false, $arguments)?->message);
    }

    private function tool(FakeForgeClient $client): ForgeWrite
    {
        return new ForgeWrite(ForgeFixtures::github(), new GitHubAdapter($client, ForgeFixtures::github()), ForgeFixtures::transport($this->git));
    }
}

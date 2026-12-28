<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\CheckState;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Forge\GitHubAdapter;
use PHPUnit\Framework\TestCase;

final class GitHubAdapterTest extends TestCase
{
    private const array PULL = [
        'number' => 7, 'title' => 'Add forge tools', 'state' => 'open', 'draft' => false, 'node_id' => 'PR_x',
        'user' => ['login' => 'ada'], 'head' => ['ref' => 'feat/x', 'sha' => 'abc123def456'], 'base' => ['ref' => 'main'],
        'updated_at' => '2026-01-02T10:00:00Z', 'html_url' => 'https://github.com/acme/app/pull/7',
        'body' => 'The body', 'mergeable_state' => 'clean', 'changed_files' => 2, 'additions' => 10, 'deletions' => 1,
    ];

    public function testListsPullRequestsAndKeepsOnlyTheMergedOnesWhenAsked(): void
    {
        $client = new FakeForgeClient(['GET repos/acme/app/pulls' => [
            self::PULL,
            ['number' => 6, 'state' => 'closed', 'merged_at' => '2026-01-01T00:00:00Z'] + self::PULL,
            ['number' => 5, 'state' => 'closed', 'merged_at' => null] + self::PULL,
        ]]);
        $adapter = $this->adapter($client);

        self::assertSame([7, 6, 5], array_column($adapter->pullRequests('all', 20), 'number'));
        self::assertSame([6], array_column($adapter->pullRequests('merged', 20), 'number'));
        self::assertSame([5], array_column($adapter->pullRequests('closed', 20), 'number'));
        self::assertSame('all', $client->requests[0]['query']['state']);
        self::assertSame('closed', $client->requests[1]['query']['state']);
    }

    public function testFindsThePullRequestOfABranchAnOpenOneFirst(): void
    {
        $client = new FakeForgeClient(['GET repos/acme/app/pulls' => [
            ['number' => 3, 'state' => 'closed'] + self::PULL,
            ['number' => 7] + self::PULL,
        ]]);

        self::assertSame(7, $this->adapter($client)->pullRequestOf('feat/x'));
        self::assertSame('acme:feat/x', $client->requests[0]['query']['head']);
        self::assertNull($this->adapter(new FakeForgeClient())->pullRequestOf('feat/y'));
    }

    public function testReadsAPullRequestWithItsCommentsReviewsAndDiff(): void
    {
        $client = new FakeForgeClient([
            'GET repos/acme/app/pulls/7' => self::PULL,
            'GET repos/acme/app/issues/7/comments' => [['user' => ['login' => 'bob'], 'created_at' => '2026-01-03T00:00:00Z', 'body' => str_repeat('é', 2000)]],
            'GET repos/acme/app/pulls/7/comments' => [['user' => ['login' => 'eve'], 'created_at' => '2026-01-01T00:00:00Z', 'body' => 'inline', 'path' => 'src/A.php', 'line' => 12]],
            'GET repos/acme/app/pulls/7/reviews' => [
                ['user' => ['login' => 'eve'], 'submitted_at' => '2026-01-02T00:00:00Z', 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix'],
                ['user' => ['login' => 'eve'], 'submitted_at' => '2026-01-02T00:00:00Z', 'state' => 'COMMENTED', 'body' => ''],
            ],
        ]);

        $pull = $this->adapter($client)->pullRequest(7, true, true);

        self::assertSame('open', $pull['state']);
        self::assertSame('feat/x', $pull['head']);
        self::assertSame('clean', $pull['merge_status']);
        self::assertSame(['eve', 'eve', 'bob'], array_column($pull['comments'], 'author'));
        self::assertSame(['author' => 'eve', 'created_at' => '2026-01-01T00:00:00Z', 'path' => 'src/A.php', 'line' => 12, 'body' => 'inline'], $pull['comments'][0]);
        self::assertSame('changes_requested', $pull['comments'][1]['review']);
        self::assertStringEndsWith('[truncated: 500 more characters]', $pull['comments'][2]['body']);
        self::assertSame('application/vnd.github.diff', $client->requests[\count($client->requests) - 1]['accept']);
    }

    public function testChecksAreJobsAndStatusesOfTheHeadCommit(): void
    {
        $client = new FakeForgeClient([
            'GET repos/acme/app/pulls/7' => self::PULL,
            'GET repos/acme/app/commits/abc123def456/check-runs' => ['check_runs' => [
                ['id' => 11, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions'], 'details_url' => 'https://github.com/acme/app/actions/runs/900/job/11', 'html_url' => 'https://x/11'],
                ['id' => 12, 'name' => 'lint', 'status' => 'in_progress', 'conclusion' => null, 'app' => ['slug' => 'github-actions']],
                ['id' => 13, 'name' => 'review', 'status' => 'completed', 'conclusion' => 'neutral', 'app' => ['slug' => 'other']],
            ]],
            'GET repos/acme/app/commits/abc123def456/status' => ['statuses' => [['context' => 'deploy/preview', 'state' => 'success', 'target_url' => 'https://preview']]],
        ]);

        $checks = $this->adapter($client)->checks(7);

        self::assertSame(['name' => 'tests', 'state' => 'failure', 'job_id' => 11, 'run_id' => 900, 'url' => 'https://x/11'], $checks[0]);
        self::assertSame(['failure', 'pending', 'skipped', 'success'], array_column($checks, 'state'));
        self::assertArrayNotHasKey('job_id', $checks[2]);
        self::assertSame('failing', CheckState::overall($checks));
        self::assertSame('pending', CheckState::overall([$checks[1], $checks[3]]));
        self::assertSame('passing', CheckState::overall([$checks[2], $checks[3]]));
        self::assertSame('none', CheckState::overall([]));
    }

    public function testReadsRunsJobsAndTheEndOfALog(): void
    {
        $run = ['id' => 900, 'name' => 'CI', 'status' => 'completed', 'conclusion' => 'failure', 'head_branch' => 'feat/x', 'head_sha' => 'abc123def456', 'event' => 'push', 'created_at' => 'now', 'html_url' => 'https://x/900'];
        $client = new FakeForgeClient([
            'GET repos/acme/app/actions/runs' => ['workflow_runs' => [$run]],
            'GET repos/acme/app/actions/runs/900' => $run,
            'GET repos/acme/app/actions/runs/900/jobs' => ['jobs' => [['id' => 11, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'steps' => [
                ['name' => 'checkout', 'status' => 'completed', 'conclusion' => 'success'],
                ['name' => 'phpunit', 'status' => 'completed', 'conclusion' => 'failure'],
            ]]]],
            'GET repos/acme/app/actions/jobs/11/logs' => str_repeat('x', 13000)."\e[31mFAILED\e[0m\r\n",
        ]);
        $adapter = $this->adapter($client);

        self::assertSame(['run_id' => 900, 'name' => 'CI', 'state' => 'failure', 'branch' => 'feat/x', 'sha' => 'abc123de', 'event' => 'push', 'created_at' => 'now', 'url' => 'https://x/900'], $adapter->runs('feat/x', 5)[0]);
        self::assertSame(['branch' => 'feat/x', 'per_page' => 5], $client->requests[0]['query']);
        self::assertSame([['job_id' => 11, 'name' => 'tests', 'state' => 'failure', 'failed_steps' => ['phpunit']]], $adapter->run(900)['jobs']);

        $log = $adapter->jobLog(11);
        self::assertStringStartsWith('[truncated: ', $log);
        self::assertStringEndsWith("FAILED\n", $log);
    }

    public function testIssuesNeverIncludePullRequests(): void
    {
        $issue = ['number' => 4, 'title' => 'Bug', 'state' => 'open', 'user' => ['login' => 'bob'], 'labels' => [['name' => 'bug']], 'updated_at' => 'now', 'html_url' => 'https://x/4', 'body' => 'It breaks'];
        $client = new FakeForgeClient([
            'GET repos/acme/app/issues' => [$issue, ['number' => 7, 'pull_request' => []] + $issue],
            'GET repos/acme/app/issues/4' => $issue,
            'GET repos/acme/app/issues/7' => ['pull_request' => []] + $issue,
        ]);
        $adapter = $this->adapter($client);

        self::assertSame([['number' => 4, 'title' => 'Bug', 'state' => 'open', 'author' => 'bob', 'labels' => ['bug'], 'updated_at' => 'now', 'url' => 'https://x/4']], $adapter->issues('open', 20));
        self::assertSame('It breaks', $adapter->issue(4, false)['body']);

        $this->expectException(ForgeException::class);
        $this->expectExceptionMessage('pr_view');
        $adapter->issue(7, false);
    }

    public function testOpensAPullRequestOnTheDefaultBranch(): void
    {
        $client = new FakeForgeClient(['GET repos/acme/app' => ['default_branch' => 'main'], 'POST repos/acme/app/pulls' => self::PULL]);

        $pull = $this->adapter($client)->createPullRequest('Add forge tools', 'Why', 'feat/x', null, true);

        self::assertSame(7, $pull['number']);
        self::assertSame(['title' => 'Add forge tools', 'body' => 'Why', 'head' => 'feat/x', 'base' => 'main', 'draft' => true], $client->requests[1]['body']);
    }

    public function testUpdatesMergesCommentsAndReruns(): void
    {
        $client = new FakeForgeClient([
            'PATCH repos/acme/app/pulls/7' => ['draft' => true] + self::PULL,
            'PUT repos/acme/app/pulls/7/merge' => ['merged' => true, 'sha' => 'fff'],
            'POST repos/acme/app/issues/7/comments' => ['html_url' => 'https://x/c1'],
            'POST repos/acme/app/actions/runs/900/rerun-failed-jobs' => '',
        ]);
        $adapter = $this->adapter($client);

        self::assertFalse($adapter->updatePullRequest(7, 'New title', null, null, false)['draft']);
        self::assertSame(['title' => 'New title'], $client->requests[0]['body']);
        self::assertSame('graphql', $client->requests[1]['path']);
        self::assertStringContainsString('markPullRequestReadyForReview', $client->requests[1]['body']['query']);
        self::assertSame(['id' => 'PR_x'], $client->requests[1]['body']['variables']);

        self::assertSame(['number' => 7, 'merged' => true, 'sha' => 'fff'], $adapter->mergePullRequest(7, 'squash'));
        self::assertSame(['merge_method' => 'squash'], $client->requests[2]['body']);
        self::assertSame(['number' => 7, 'url' => 'https://x/c1'], $adapter->commentPullRequest(7, 'Done'));
        self::assertSame(['run_id' => 900, 'rerun' => 'failed jobs'], $adapter->rerun(900, true));
        self::assertNull($client->requests[4]['body']);
    }

    public function testEveryReadIsAGetOnTheRepositoryOfTheWorkspace(): void
    {
        $client = new FakeForgeClient(['GET repos/acme/app/pulls/7' => self::PULL]);
        $adapter = $this->adapter($client);

        $adapter->pullRequests('open', 5);
        $adapter->pullRequestOf('feat/x');
        $adapter->pullRequest(7, true, true);
        $adapter->checks(7);
        $adapter->runs(null, 5);
        $adapter->run(900);
        $adapter->jobLog(11);
        $adapter->issues('open', 5);
        $adapter->issue(4, true);

        foreach ($client->requests as $request) {
            self::assertSame('GET', $request['method']);
            self::assertStringStartsWith('repos/acme/app/', $request['path']);
        }
    }

    private function adapter(FakeForgeClient $client): GitHubAdapter
    {
        return new GitHubAdapter($client, new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh'));
    }
}

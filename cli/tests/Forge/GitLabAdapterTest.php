<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Forge;

use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Forge\GitLabAdapter;
use PHPUnit\Framework\TestCase;

final class GitLabAdapterTest extends TestCase
{
    private const string PROJECT = 'projects/group%2Fsub%2Fapp';

    private const array REQUEST = [
        'iid' => 7, 'title' => 'Draft: Add forge tools', 'state' => 'opened', 'draft' => true,
        'author' => ['username' => 'ada'], 'source_branch' => 'feat/x', 'target_branch' => 'main',
        'updated_at' => '2026-01-02T10:00:00Z', 'web_url' => 'https://gitlab.com/group/sub/app/-/merge_requests/7',
        'description' => 'The body', 'detailed_merge_status' => 'ci_still_running',
    ];

    public function testAMergeRequestReadsLikeAPullRequest(): void
    {
        $client = new FakeForgeClient([
            'GET '.self::PROJECT.'/merge_requests' => [self::REQUEST],
            'GET '.self::PROJECT.'/merge_requests/7' => self::REQUEST,
            'GET '.self::PROJECT.'/merge_requests/7/notes' => [
                ['system' => true, 'body' => 'added 1 commit', 'author' => ['username' => 'ada'], 'created_at' => '2026-01-01'],
                ['system' => false, 'body' => 'Looks wrong', 'author' => ['username' => 'eve'], 'created_at' => '2026-01-02', 'position' => ['new_path' => 'src/A.php', 'new_line' => 3]],
            ],
            'GET '.self::PROJECT.'/merge_requests/7/diffs' => [['old_path' => 'a.txt', 'new_path' => 'a.txt', 'diff' => "@@ -1 +1 @@\n-a\n+b\n"]],
        ]);
        $adapter = $this->adapter($client);

        self::assertSame([['number' => 7, 'title' => 'Draft: Add forge tools', 'state' => 'open', 'draft' => true, 'author' => 'ada', 'head' => 'feat/x', 'base' => 'main', 'updated_at' => '2026-01-02T10:00:00Z', 'url' => 'https://gitlab.com/group/sub/app/-/merge_requests/7']], $adapter->pullRequests('open', 20));
        self::assertSame('opened', $client->requests[0]['query']['state']);
        self::assertSame(7, $adapter->pullRequestOf('feat/x'));
        self::assertSame('feat/x', $client->requests[1]['query']['source_branch']);

        $request = $adapter->pullRequest(7, true, true);
        self::assertSame('ci_still_running', $request['merge_status']);
        self::assertSame([['author' => 'eve', 'created_at' => '2026-01-02', 'path' => 'src/A.php', 'line' => 3, 'body' => 'Looks wrong']], $request['comments']);
        self::assertSame("--- a/a.txt\n+++ b/a.txt\n@@ -1 +1 @@\n-a\n+b\n", $request['diff']);
    }

    public function testChecksAreTheJobsOfTheLatestPipeline(): void
    {
        $client = new FakeForgeClient([
            'GET '.self::PROJECT.'/merge_requests/7/pipelines' => [['id' => 900]],
            'GET '.self::PROJECT.'/pipelines/900' => ['id' => 900, 'status' => 'running', 'ref' => 'feat/x', 'sha' => 'abc123def456', 'source' => 'push'],
            'GET '.self::PROJECT.'/pipelines/900/jobs' => [
                ['id' => 11, 'name' => 'phpunit', 'stage' => 'test', 'status' => 'failed', 'web_url' => 'https://x/11'],
                ['id' => 12, 'name' => 'deploy', 'stage' => 'deploy', 'status' => 'manual'],
                ['id' => 13, 'name' => 'lint', 'stage' => 'test', 'status' => 'running'],
                ['id' => 14, 'name' => 'old', 'stage' => 'test', 'status' => 'canceled'],
            ],
            'GET '.self::PROJECT.'/jobs/11/trace' => "ok\n\e[0KFAILED\n",
        ]);
        $adapter = $this->adapter($client);

        $checks = $adapter->checks(7);
        self::assertSame(['job_id' => 11, 'name' => 'phpunit', 'stage' => 'test', 'state' => 'failure', 'url' => 'https://x/11', 'run_id' => 900], $checks[0]);
        self::assertSame(['failure', 'skipped', 'pending', 'cancelled'], array_column($checks, 'state'));
        self::assertSame([], $this->adapter(new FakeForgeClient())->checks(7));

        $run = $adapter->run(900);
        self::assertSame('pending', $run['state']);
        self::assertSame('abc123de', $run['sha']);
        self::assertCount(4, $run['jobs']);
        self::assertSame("ok\nFAILED\n", $adapter->jobLog(11));
    }

    public function testADraftIsAPrefixOfTheTitle(): void
    {
        $client = new FakeForgeClient([
            'GET '.self::PROJECT => ['default_branch' => 'develop'],
            'GET '.self::PROJECT.'/merge_requests/7' => self::REQUEST,
        ]);
        $adapter = $this->adapter($client);

        $adapter->createPullRequest('Add forge tools', 'Why', 'feat/x', null, true);
        self::assertSame(['source_branch' => 'feat/x', 'target_branch' => 'develop', 'title' => 'Draft: Add forge tools', 'description' => 'Why'], $client->requests[1]['body']);

        $adapter->updatePullRequest(7, null, null, null, false);
        self::assertSame('PUT', $client->requests[3]['method']);
        self::assertSame(['title' => 'Add forge tools'], $client->requests[3]['body']);

        $adapter->updatePullRequest(7, null, 'New body', 'main', null);
        self::assertSame(['description' => 'New body', 'target_branch' => 'main'], $client->requests[4]['body']);
    }

    public function testMergesCommentsOpensIssuesAndRetries(): void
    {
        $client = new FakeForgeClient([
            'PUT '.self::PROJECT.'/merge_requests/7/merge' => ['state' => 'merged', 'squash_commit_sha' => 'fff'],
            'POST '.self::PROJECT.'/issues' => ['iid' => 4, 'title' => 'Bug', 'state' => 'opened', 'labels' => ['bug'], 'author' => ['username' => 'ada']],
        ]);
        $adapter = $this->adapter($client);

        self::assertSame(['number' => 7, 'merged' => true, 'sha' => 'fff'], $adapter->mergePullRequest(7, 'squash'));
        self::assertSame(['squash' => true], $client->requests[0]['body']);
        self::assertSame(['number' => 7, 'commented' => true], $adapter->commentPullRequest(7, 'Done'));
        self::assertSame(self::PROJECT.'/merge_requests/7/notes', $client->requests[1]['path']);

        $issue = $adapter->createIssue('Bug', 'It breaks');
        self::assertSame(['number' => 4, 'state' => 'open', 'labels' => ['bug']], ['number' => $issue['number'], 'state' => $issue['state'], 'labels' => $issue['labels']]);
        self::assertSame(['title' => 'Bug', 'description' => 'It breaks'], $client->requests[2]['body']);

        self::assertSame(['run_id' => 900, 'rerun' => 'failed jobs'], $adapter->rerun(900, false));
        self::assertSame('POST '.self::PROJECT.'/pipelines/900/retry', $client->calls()[3]);

        $this->expectException(ForgeException::class);
        $adapter->mergePullRequest(7, 'rebase');
    }

    private function adapter(FakeForgeClient $client): GitLabAdapter
    {
        return new GitLabAdapter($client, new Forge(ForgeType::GitLab, 'gitlab.com', 'group/sub/app', 'origin', '/bin/glab'));
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

final readonly class GitLabAdapter extends AbstractForgeAdapter
{
    private const string DRAFT_PREFIX = '/^\s*(?:\[draft\]|\(draft\)|draft:)\s*/i';

    public function pullRequests(string $state, int $limit): array
    {
        $requests = $this->get($this->path('merge_requests'), [
            'state' => 'open' === $state ? 'opened' : $state,
            'order_by' => 'updated_at',
            'per_page' => $limit,
        ]);

        return array_map(self::summary(...), array_values(array_filter($requests, '\is_array')));
    }

    public function pullRequestOf(string $branch): ?int
    {
        $requests = array_map(self::summary(...), array_values(array_filter($this->get($this->path('merge_requests'), [
            'source_branch' => $branch,
            'order_by' => 'updated_at',
            'per_page' => 10,
        ]), '\is_array')));

        foreach ($requests as $request) {
            if ('open' === $request['state']) {
                return $request['number'];
            }
        }

        return $requests[0]['number'] ?? null;
    }

    public function pullRequest(int $number, bool $comments, bool $diff): array
    {
        $request = $this->get($this->path('merge_requests/'.$number));
        $result = self::summary($request) + [
            'body' => self::clip($request['description'] ?? '', self::MAX_BODY_CHARS),
            'merge_status' => \is_string($request['detailed_merge_status'] ?? null) ? $request['detailed_merge_status'] : 'unknown',
        ];

        if ($comments) {
            $result['comments'] = self::latest($this->notes('merge_requests/'.$number.'/notes'));
        }
        if ($diff) {
            $patch = '';
            foreach ($this->get($this->path('merge_requests/'.$number.'/diffs'), ['per_page' => self::PAGE]) as $file) {
                if (\is_array($file)) {
                    $patch .= \sprintf("--- a/%s\n+++ b/%s\n%s\n", $file['old_path'] ?? '', $file['new_path'] ?? '', rtrim((string) ($file['diff'] ?? '')));
                }
            }
            $result['diff'] = self::diff($patch);
        }

        return $result;
    }

    public function checks(int $number): array
    {
        $pipeline = $this->get($this->path('merge_requests/'.$number.'/pipelines'), ['per_page' => 1])[0] ?? null;
        if (!\is_array($pipeline) || !isset($pipeline['id'])) {
            return [];
        }

        return array_map(
            static fn (array $job): array => $job + ['run_id' => $pipeline['id']],
            $this->jobs((int) $pipeline['id']),
        );
    }

    public function runs(?string $branch, int $limit): array
    {
        $pipelines = $this->get($this->path('pipelines'), array_filter(['ref' => $branch, 'per_page' => $limit], static fn (mixed $value): bool => null !== $value));

        return array_map(self::runSummary(...), array_values(array_filter($pipelines, '\is_array')));
    }

    public function run(int $runId): array
    {
        return self::runSummary($this->get($this->path('pipelines/'.$runId))) + ['jobs' => $this->jobs($runId)];
    }

    public function jobLog(int $jobId): string
    {
        return self::tail($this->client->request('GET', $this->path('jobs/'.$jobId.'/trace')), self::MAX_LOG_CHARS);
    }

    public function issues(string $state, int $limit): array
    {
        $issues = $this->get($this->path('issues'), [
            'state' => match ($state) {
                'closed' => 'closed',
                'all' => 'all',
                default => 'opened',
            },
            'order_by' => 'updated_at',
            'per_page' => $limit,
        ]);

        return array_map(self::issueSummary(...), array_values(array_filter($issues, '\is_array')));
    }

    public function issue(int $number, bool $comments): array
    {
        $issue = $this->get($this->path('issues/'.$number));
        $result = self::issueSummary($issue) + ['body' => self::clip($issue['description'] ?? '', self::MAX_BODY_CHARS)];
        if ($comments) {
            $result['comments'] = self::latest($this->notes('issues/'.$number.'/notes'));
        }

        return $result;
    }

    public function createPullRequest(string $title, string $body, string $head, ?string $base, bool $draft): array
    {
        $base ??= \is_string($default = $this->get(rtrim($this->path(''), '/'))['default_branch'] ?? null) ? $default : throw new ForgeException('The project has no default branch: give "base".');

        return self::summary($this->send('POST', $this->path('merge_requests'), [
            'source_branch' => $head,
            'target_branch' => $base,
            'title' => self::titled($title, $draft),
            'description' => $body,
        ]));
    }

    public function updatePullRequest(int $number, ?string $title, ?string $body, ?string $base, ?bool $draft): array
    {
        // a draft is a prefix of the title here: changing it needs the title, given or current
        if (null !== $draft) {
            $title = self::titled($title ?? (string) ($this->get($this->path('merge_requests/'.$number))['title'] ?? ''), $draft);
        }

        $changes = array_filter(['title' => $title, 'description' => $body, 'target_branch' => $base], static fn (mixed $value): bool => null !== $value);

        return self::summary([] === $changes ? $this->get($this->path('merge_requests/'.$number)) : $this->send('PUT', $this->path('merge_requests/'.$number), $changes));
    }

    public function commentPullRequest(int $number, string $body): array
    {
        $this->send('POST', $this->path('merge_requests/'.$number.'/notes'), ['body' => $body]);

        return ['number' => $number, 'commented' => true];
    }

    public function mergePullRequest(int $number, string $method): array
    {
        if ('rebase' === $method) {
            throw new ForgeException('On GitLab the merge method is a setting of the project: use "merge" or "squash".');
        }

        $request = $this->send('PUT', $this->path('merge_requests/'.$number.'/merge'), ['squash' => 'squash' === $method]);

        return ['number' => $number, 'merged' => 'merged' === ($request['state'] ?? null), 'sha' => $request['merge_commit_sha'] ?? $request['squash_commit_sha'] ?? null];
    }

    public function createIssue(string $title, string $body): array
    {
        return self::issueSummary($this->send('POST', $this->path('issues'), ['title' => $title, 'description' => $body]));
    }

    public function commentIssue(int $number, string $body): array
    {
        $this->send('POST', $this->path('issues/'.$number.'/notes'), ['body' => $body]);

        return ['number' => $number, 'commented' => true];
    }

    public function rerun(int $runId, bool $failedOnly): array
    {
        $this->client->request('POST', $this->path('pipelines/'.$runId.'/retry'));

        // GitLab only ever retries what failed or was cancelled
        return ['run_id' => $runId, 'rerun' => 'failed jobs'];
    }

    private function path(string $suffix): string
    {
        return 'projects/'.rawurlencode($this->forge->repository).'/'.$suffix;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jobs(int $pipelineId): array
    {
        $jobs = [];
        foreach ($this->get($this->path('pipelines/'.$pipelineId.'/jobs'), ['per_page' => self::PAGE]) as $job) {
            if (\is_array($job)) {
                $jobs[] = [
                    'job_id' => $job['id'] ?? null,
                    'name' => (string) ($job['name'] ?? ''),
                    'stage' => $job['stage'] ?? null,
                    'state' => self::state($job['status'] ?? null)->value,
                    'url' => $job['web_url'] ?? null,
                ];
            }
        }

        return $jobs;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function notes(string $suffix): array
    {
        $notes = [];
        foreach ($this->get($this->path($suffix), ['sort' => 'asc', 'per_page' => self::PAGE]) as $note) {
            // "changed the description", "added 2 commits": the history of the thread, not what people said
            if (!\is_array($note) || true === ($note['system'] ?? false)) {
                continue;
            }

            $notes[] = array_filter([
                'author' => $note['author']['username'] ?? null,
                'created_at' => $note['created_at'] ?? null,
                'path' => $note['position']['new_path'] ?? null,
                'line' => $note['position']['new_line'] ?? null,
                'body' => self::clip($note['body'] ?? '', self::MAX_COMMENT_CHARS),
            ], static fn (mixed $value): bool => null !== $value);
        }

        return $notes;
    }

    private static function titled(string $title, bool $draft): string
    {
        $title = (string) preg_replace(self::DRAFT_PREFIX, '', $title);

        return $draft ? 'Draft: '.$title : $title;
    }

    /**
     * @param array<mixed> $request
     *
     * @return array{number: int, title: string, state: string, draft: bool, author: mixed, head: mixed, base: mixed, updated_at: mixed, url: mixed}
     */
    private static function summary(array $request): array
    {
        return [
            'number' => (int) ($request['iid'] ?? 0),
            'title' => (string) ($request['title'] ?? ''),
            'state' => 'opened' === ($request['state'] ?? null) ? 'open' : (string) ($request['state'] ?? 'open'),
            'draft' => true === ($request['draft'] ?? false),
            'author' => $request['author']['username'] ?? null,
            'head' => $request['source_branch'] ?? null,
            'base' => $request['target_branch'] ?? null,
            'updated_at' => $request['updated_at'] ?? null,
            'url' => $request['web_url'] ?? null,
        ];
    }

    /**
     * @param array<mixed> $issue
     *
     * @return array<string, mixed>
     */
    private static function issueSummary(array $issue): array
    {
        return [
            'number' => (int) ($issue['iid'] ?? 0),
            'title' => (string) ($issue['title'] ?? ''),
            'state' => 'opened' === ($issue['state'] ?? null) ? 'open' : (string) ($issue['state'] ?? 'open'),
            'author' => $issue['author']['username'] ?? null,
            'labels' => array_values(array_filter(\is_array($issue['labels'] ?? null) ? $issue['labels'] : [], '\is_string')),
            'updated_at' => $issue['updated_at'] ?? null,
            'url' => $issue['web_url'] ?? null,
        ];
    }

    /**
     * @param array<mixed> $pipeline
     *
     * @return array<string, mixed>
     */
    private static function runSummary(array $pipeline): array
    {
        return [
            'run_id' => $pipeline['id'] ?? null,
            'name' => (string) ($pipeline['name'] ?? ''),
            'state' => self::state($pipeline['status'] ?? null)->value,
            'branch' => $pipeline['ref'] ?? null,
            'sha' => substr((string) ($pipeline['sha'] ?? ''), 0, 8),
            'event' => $pipeline['source'] ?? null,
            'created_at' => $pipeline['created_at'] ?? null,
            'url' => $pipeline['web_url'] ?? null,
        ];
    }

    private static function state(mixed $status): CheckState
    {
        return match ($status) {
            'success' => CheckState::Success,
            'failed' => CheckState::Failure,
            'canceled', 'canceling' => CheckState::Cancelled,
            // a manual job waits for a click nobody owes: it must not keep a pipeline "pending"
            'skipped', 'manual' => CheckState::Skipped,
            default => CheckState::Pending,
        };
    }
}

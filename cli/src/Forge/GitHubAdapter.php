<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

final readonly class GitHubAdapter extends AbstractForgeAdapter
{
    private const string DIFF = 'application/vnd.github.diff';

    public function pullRequests(string $state, int $limit): array
    {
        $pulls = $this->get($this->path('pulls'), [
            'state' => 'open' === $state ? 'open' : ('all' === $state ? 'all' : 'closed'),
            'sort' => 'updated',
            'direction' => 'desc',
            'per_page' => 'merged' === $state || 'closed' === $state ? self::PAGE : $limit,
        ]);

        $summaries = array_map(self::summary(...), array_values(array_filter($pulls, '\is_array')));
        if ('merged' === $state || 'closed' === $state) {
            $summaries = array_values(array_filter($summaries, static fn (array $pull): bool => $pull['state'] === $state));
        }

        return \array_slice($summaries, 0, $limit);
    }

    public function pullRequestOf(string $branch): ?int
    {
        $owner = strstr($this->forge->repository, '/', true);
        $pulls = array_map(self::summary(...), array_values(array_filter($this->get($this->path('pulls'), [
            'head' => $owner.':'.$branch,
            'state' => 'all',
            'sort' => 'updated',
            'direction' => 'desc',
            'per_page' => 10,
        ]), '\is_array')));

        foreach ($pulls as $pull) {
            if ('open' === $pull['state']) {
                return $pull['number'];
            }
        }

        return $pulls[0]['number'] ?? null;
    }

    public function pullRequest(int $number, bool $comments, bool $diff): array
    {
        $pull = $this->get($this->path('pulls/'.$number));
        $result = self::summary($pull) + [
            'body' => self::clip($pull['body'] ?? '', self::MAX_BODY_CHARS),
            'merge_status' => \is_string($pull['mergeable_state'] ?? null) ? $pull['mergeable_state'] : 'unknown',
            'changed_files' => $pull['changed_files'] ?? null,
            'additions' => $pull['additions'] ?? null,
            'deletions' => $pull['deletions'] ?? null,
        ];

        if ($comments) {
            $result['comments'] = self::latest([
                ...$this->comments('issues/'.$number.'/comments'),
                ...$this->comments('pulls/'.$number.'/comments'),
                ...$this->reviews($number),
            ]);
        }
        if ($diff) {
            $result['diff'] = self::diff($this->client->request('GET', $this->path('pulls/'.$number), [], null, self::DIFF));
        }

        return $result;
    }

    public function checks(int $number): array
    {
        $pull = $this->get($this->path('pulls/'.$number));
        $sha = \is_string($pull['head']['sha'] ?? null) ? $pull['head']['sha'] : throw new ForgeException('This pull request has no head commit.');

        $checks = [];
        foreach ($this->get($this->path('commits/'.$sha.'/check-runs'), ['per_page' => self::PAGE])['check_runs'] ?? [] as $run) {
            $actions = 'github-actions' === ($run['app']['slug'] ?? null);
            $checks[] = array_filter([
                'name' => (string) ($run['name'] ?? ''),
                'state' => self::state($run['status'] ?? null, $run['conclusion'] ?? null)->value,
                // a check of GitHub Actions is a job: the same id reads its log
                'job_id' => $actions ? ($run['id'] ?? null) : null,
                'run_id' => $actions && 1 === preg_match('#/actions/runs/(\d+)#', (string) ($run['details_url'] ?? ''), $match) ? (int) $match[1] : null,
                'url' => $run['html_url'] ?? null,
            ], static fn (mixed $value): bool => null !== $value);
        }

        foreach ($this->get($this->path('commits/'.$sha.'/status'), ['per_page' => self::PAGE])['statuses'] ?? [] as $status) {
            $checks[] = array_filter([
                'name' => (string) ($status['context'] ?? ''),
                'state' => match ($status['state'] ?? null) {
                    'success' => CheckState::Success->value,
                    'failure', 'error' => CheckState::Failure->value,
                    default => CheckState::Pending->value,
                },
                'url' => $status['target_url'] ?? null,
            ], static fn (mixed $value): bool => null !== $value);
        }

        return $checks;
    }

    public function runs(?string $branch, int $limit): array
    {
        $runs = $this->get($this->path('actions/runs'), array_filter(['branch' => $branch, 'per_page' => $limit], static fn (mixed $value): bool => null !== $value));

        return array_map(self::runSummary(...), array_values(array_filter($runs['workflow_runs'] ?? [], '\is_array')));
    }

    public function run(int $runId): array
    {
        $jobs = [];
        foreach ($this->get($this->path('actions/runs/'.$runId.'/jobs'), ['per_page' => self::PAGE])['jobs'] ?? [] as $job) {
            $failed = [];
            foreach ($job['steps'] ?? [] as $step) {
                if (CheckState::Failure === self::state($step['status'] ?? null, $step['conclusion'] ?? null)) {
                    $failed[] = (string) ($step['name'] ?? '');
                }
            }

            $jobs[] = [
                'job_id' => $job['id'] ?? null,
                'name' => (string) ($job['name'] ?? ''),
                'state' => self::state($job['status'] ?? null, $job['conclusion'] ?? null)->value,
            ] + ([] === $failed ? [] : ['failed_steps' => $failed]);
        }

        return self::runSummary($this->get($this->path('actions/runs/'.$runId))) + ['jobs' => $jobs];
    }

    public function jobLog(int $jobId): string
    {
        return self::tail($this->client->request('GET', $this->path('actions/jobs/'.$jobId.'/logs')), self::MAX_LOG_CHARS);
    }

    public function issues(string $state, int $limit): array
    {
        // the issues endpoint lists pull requests too: ask for more, keep the issues
        $issues = $this->get($this->path('issues'), [
            'state' => \in_array($state, ['open', 'closed', 'all'], true) ? $state : 'open',
            'sort' => 'updated',
            'direction' => 'desc',
            'per_page' => self::PAGE,
        ]);

        $issues = array_filter($issues, static fn (mixed $issue): bool => \is_array($issue) && !isset($issue['pull_request']));

        return \array_slice(array_map(self::issueSummary(...), array_values($issues)), 0, $limit);
    }

    public function issue(int $number, bool $comments): array
    {
        $issue = $this->get($this->path('issues/'.$number));
        if (isset($issue['pull_request'])) {
            throw new ForgeException(\sprintf('#%d is a pull request: read it with pr_view.', $number));
        }

        $result = self::issueSummary($issue) + ['body' => self::clip($issue['body'] ?? '', self::MAX_BODY_CHARS)];
        if ($comments) {
            $result['comments'] = self::latest($this->comments('issues/'.$number.'/comments'));
        }

        return $result;
    }

    public function createPullRequest(string $title, string $body, string $head, ?string $base, bool $draft): array
    {
        $base ??= \is_string($default = $this->get('repos/'.$this->forge->repository)['default_branch'] ?? null) ? $default : throw new ForgeException('The repository has no default branch: give "base".');

        return self::summary($this->send('POST', $this->path('pulls'), ['title' => $title, 'body' => $body, 'head' => $head, 'base' => $base, 'draft' => $draft]));
    }

    public function updatePullRequest(int $number, ?string $title, ?string $body, ?string $base, ?bool $draft): array
    {
        $changes = array_filter(['title' => $title, 'body' => $body, 'base' => $base], static fn (mixed $value): bool => null !== $value);
        $pull = [] === $changes ? $this->get($this->path('pulls/'.$number)) : $this->send('PATCH', $this->path('pulls/'.$number), $changes);

        // the REST API cannot change the draft state
        if (null !== $draft && $draft !== ($pull['draft'] ?? false)) {
            $mutation = $draft ? 'convertPullRequestToDraft' : 'markPullRequestReadyForReview';
            $this->send('POST', 'graphql', [
                'query' => \sprintf('mutation($id: ID!) { %s(input: {pullRequestId: $id}) { clientMutationId } }', $mutation),
                'variables' => ['id' => $pull['node_id'] ?? null],
            ]);
            $pull['draft'] = $draft;
        }

        return self::summary($pull);
    }

    public function commentPullRequest(int $number, string $body): array
    {
        return $this->commentIssue($number, $body);
    }

    public function mergePullRequest(int $number, string $method): array
    {
        $merge = $this->send('PUT', $this->path('pulls/'.$number.'/merge'), ['merge_method' => $method]);

        return ['number' => $number, 'merged' => true === ($merge['merged'] ?? false), 'sha' => $merge['sha'] ?? null];
    }

    public function createIssue(string $title, string $body): array
    {
        return self::issueSummary($this->send('POST', $this->path('issues'), ['title' => $title, 'body' => $body]));
    }

    public function commentIssue(int $number, string $body): array
    {
        $comment = $this->send('POST', $this->path('issues/'.$number.'/comments'), ['body' => $body]);

        return ['number' => $number, 'url' => $comment['html_url'] ?? null];
    }

    public function rerun(int $runId, bool $failedOnly): array
    {
        $this->client->request('POST', $this->path('actions/runs/'.$runId.($failedOnly ? '/rerun-failed-jobs' : '/rerun')));

        return ['run_id' => $runId, 'rerun' => $failedOnly ? 'failed jobs' : 'all jobs'];
    }

    private function path(string $suffix): string
    {
        return 'repos/'.$this->forge->repository.'/'.$suffix;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function comments(string $suffix): array
    {
        $comments = [];
        foreach ($this->get($this->path($suffix), ['per_page' => self::PAGE]) as $comment) {
            if (!\is_array($comment)) {
                continue;
            }

            $comments[] = array_filter([
                'author' => $comment['user']['login'] ?? null,
                'created_at' => $comment['created_at'] ?? null,
                'path' => $comment['path'] ?? null,
                'line' => $comment['line'] ?? $comment['original_line'] ?? null,
                'body' => self::clip($comment['body'] ?? '', self::MAX_COMMENT_CHARS),
            ], static fn (mixed $value): bool => null !== $value);
        }

        return $comments;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reviews(int $number): array
    {
        $reviews = [];
        foreach ($this->get($this->path('pulls/'.$number.'/reviews'), ['per_page' => self::PAGE]) as $review) {
            if (!\is_array($review)) {
                continue;
            }

            $state = strtolower((string) ($review['state'] ?? ''));
            // a review that only carries inline comments says nothing by itself
            if ('commented' === $state && '' === trim((string) ($review['body'] ?? ''))) {
                continue;
            }

            $reviews[] = [
                'author' => $review['user']['login'] ?? null,
                'created_at' => $review['submitted_at'] ?? null,
                'review' => $state,
                'body' => self::clip($review['body'] ?? '', self::MAX_COMMENT_CHARS),
            ];
        }

        return $reviews;
    }

    /**
     * @param array<mixed> $pull
     *
     * @return array{number: int, title: string, state: string, draft: bool, author: mixed, head: mixed, base: mixed, updated_at: mixed, url: mixed}
     */
    private static function summary(array $pull): array
    {
        return [
            'number' => (int) ($pull['number'] ?? 0),
            'title' => (string) ($pull['title'] ?? ''),
            'state' => null !== ($pull['merged_at'] ?? null) ? 'merged' : (string) ($pull['state'] ?? 'open'),
            'draft' => true === ($pull['draft'] ?? false),
            'author' => $pull['user']['login'] ?? null,
            'head' => $pull['head']['ref'] ?? null,
            'base' => $pull['base']['ref'] ?? null,
            'updated_at' => $pull['updated_at'] ?? null,
            'url' => $pull['html_url'] ?? null,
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
            'number' => (int) ($issue['number'] ?? 0),
            'title' => (string) ($issue['title'] ?? ''),
            'state' => (string) ($issue['state'] ?? 'open'),
            'author' => $issue['user']['login'] ?? null,
            'labels' => array_values(array_filter(array_column(\is_array($issue['labels'] ?? null) ? $issue['labels'] : [], 'name'), '\is_string')),
            'updated_at' => $issue['updated_at'] ?? null,
            'url' => $issue['html_url'] ?? null,
        ];
    }

    /**
     * @param array<mixed> $run
     *
     * @return array<string, mixed>
     */
    private static function runSummary(array $run): array
    {
        return [
            'run_id' => $run['id'] ?? null,
            'name' => (string) ($run['name'] ?? ''),
            'state' => self::state($run['status'] ?? null, $run['conclusion'] ?? null)->value,
            'branch' => $run['head_branch'] ?? null,
            'sha' => substr((string) ($run['head_sha'] ?? ''), 0, 8),
            'event' => $run['event'] ?? null,
            'created_at' => $run['created_at'] ?? null,
            'url' => $run['html_url'] ?? null,
        ];
    }

    private static function state(mixed $status, mixed $conclusion): CheckState
    {
        if ('completed' !== $status) {
            return CheckState::Pending;
        }

        return match ($conclusion) {
            'success' => CheckState::Success,
            'cancelled' => CheckState::Cancelled,
            'skipped', 'neutral' => CheckState::Skipped,
            default => CheckState::Failure,
        };
    }
}

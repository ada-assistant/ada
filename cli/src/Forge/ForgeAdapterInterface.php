<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

/**
 * What the forge tools can do, in one vocabulary: a "pull request" is a merge request on GitLab, a
 * "run" a pipeline. Every answer is a compact array of the same shape on both.
 */
interface ForgeAdapterInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function pullRequests(string $state, int $limit): array;

    /**
     * The pull request of a branch: an open one first, else the most recent.
     */
    public function pullRequestOf(string $branch): ?int;

    /**
     * @return array<string, mixed>
     */
    public function pullRequest(int $number, bool $comments, bool $diff): array;

    /**
     * @return list<array<string, mixed>> one entry per check or job, `state` normalized by {@see CheckState}
     */
    public function checks(int $number): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function runs(?string $branch, int $limit): array;

    /**
     * @return array<string, mixed>
     */
    public function run(int $runId): array;

    public function jobLog(int $jobId): string;

    /**
     * @return list<array<string, mixed>>
     */
    public function issues(string $state, int $limit): array;

    /**
     * @return array<string, mixed>
     */
    public function issue(int $number, bool $comments): array;

    /**
     * @return array<string, mixed>
     */
    public function createPullRequest(string $title, string $body, string $head, ?string $base, bool $draft): array;

    /**
     * @return array<string, mixed>
     */
    public function updatePullRequest(int $number, ?string $title, ?string $body, ?string $base, ?bool $draft): array;

    /**
     * @return array<string, mixed>
     */
    public function commentPullRequest(int $number, string $body): array;

    /**
     * @param 'merge'|'squash'|'rebase' $method
     *
     * @return array<string, mixed>
     */
    public function mergePullRequest(int $number, string $method): array;

    /**
     * @return array<string, mixed>
     */
    public function createIssue(string $title, string $body): array;

    /**
     * @return array<string, mixed>
     */
    public function commentIssue(int $number, string $body): array;

    /**
     * @return array<string, mixed>
     */
    public function rerun(int $runId, bool $failedOnly): array;
}

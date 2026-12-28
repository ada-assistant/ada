<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeAdapterInterface;
use Ada\Cli\Forge\ForgeException;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Forge\GitTransport;

/**
 * `forge_write` — changes something on the hosted repository of the workspace, or moves commits to
 * and from it. Every call asks the user, who sees exactly what is sent.
 */
final readonly class ForgeWrite implements LocalToolInterface
{
    public const string NAME = 'forge_write';

    public const array OPERATIONS = ['pr_create', 'pr_update', 'pr_comment', 'pr_merge', 'issue_create', 'issue_comment', 'ci_rerun', 'push', 'fetch', 'pull'];

    public const array MERGE_METHODS = ['merge', 'squash', 'rebase'];

    private const int MAX_TITLE_LENGTH = 300;
    private const int MAX_BODY_LENGTH = 60_000;

    public function __construct(private Forge $forge, private ForgeAdapterInterface $adapter, private GitTransport $git)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function title(): string
    {
        return 'Change the remote repository';
    }

    public function description(): string
    {
        return \sprintf(
            'Acts on %s, the remote repository of this workspace, with the user\'s own sign-in. Always asks for approval. Opens, edits, comments and merges pull requests%s, opens and comments issues, reruns CI, and runs git push / fetch / pull (the shell has no credentials for them).',
            $this->forge->type->label().' '.$this->forge->repository,
            ForgeType::GitLab === $this->forge->type ? ' (GitLab merge requests)' : '',
        );
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => self::OPERATIONS, 'description' => 'push: the current branch, never forced. pull: fast-forward only. pr_create: from the current branch, which must be pushed first.'],
                'number' => ['type' => 'integer', 'description' => 'Pull request number (pr_update, pr_comment, pr_merge) or issue number (issue_comment).'],
                'title' => ['type' => 'string', 'description' => 'For pr_create and issue_create; optional for pr_update.'],
                'body' => ['type' => 'string', 'description' => 'Markdown. The description for pr_create, pr_update and issue_create; the comment for pr_comment and issue_comment.'],
                'base' => ['type' => 'string', 'description' => 'For pr_create and pr_update: the branch to merge into. Defaults to the repository\'s default branch.'],
                'draft' => ['type' => 'boolean', 'description' => 'For pr_create (default false) and pr_update: draft or ready for review.'],
                'method' => ['type' => 'string', 'enum' => self::MERGE_METHODS, 'default' => 'merge', 'description' => 'For pr_merge.'],
                'run_id' => ['type' => 'integer', 'description' => 'For ci_rerun.'],
                'failed_only' => ['type' => 'boolean', 'default' => true, 'description' => 'For ci_rerun: only the jobs that failed.'],
            ],
            'required' => ['operation'],
        ];
    }

    public function call(array $arguments): string
    {
        $a = new ForgeArguments($arguments);
        $operation = $a->choice('operation', self::OPERATIONS);

        try {
            return ToolOutput::encode(match ($operation) {
                'pr_create' => $this->createPullRequest($a),
                'pr_update' => $this->adapter->updatePullRequest($a->id('number'), $a->optionalText('title', self::MAX_TITLE_LENGTH), $a->optionalText('body', self::MAX_BODY_LENGTH), $a->branch('base'), $a->flag('draft')),
                'pr_comment' => $this->adapter->commentPullRequest($a->id('number'), $a->text('body', self::MAX_BODY_LENGTH)),
                'pr_merge' => $this->adapter->mergePullRequest($a->id('number'), $a->choice('method', self::MERGE_METHODS, 'merge')),
                'issue_create' => $this->adapter->createIssue($a->text('title', self::MAX_TITLE_LENGTH), $a->optionalText('body', self::MAX_BODY_LENGTH) ?? ''),
                'issue_comment' => $this->adapter->commentIssue($a->id('number'), $a->text('body', self::MAX_BODY_LENGTH)),
                'ci_rerun' => $this->adapter->rerun($a->id('run_id'), false !== $a->flag('failed_only')),
                'push' => $this->git->push(),
                'fetch' => $this->git->fetch(),
                'pull' => $this->git->pull(),
            });
        } catch (ForgeException $e) {
            throw ToolCallException::because($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createPullRequest(ForgeArguments $a): array
    {
        $title = $a->text('title', self::MAX_TITLE_LENGTH);
        $body = $a->optionalText('body', self::MAX_BODY_LENGTH) ?? '';
        $base = $a->branch('base');
        $head = $this->git->currentBranch();

        try {
            return $this->adapter->createPullRequest($title, $body, $head, $base, true === $a->flag('draft'));
        } catch (ForgeException $e) {
            throw new ForgeException($e->getMessage().\sprintf(' (If `%s` is not on the remote yet, run the push operation first.)', $head));
        }
    }
}

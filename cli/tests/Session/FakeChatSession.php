<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Session;

use Ada\Cli\Agent\Attachment;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\SessionInfo;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Mcp\ToolCallResult;
use Ada\Cli\Mcp\ToolCallSummary;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Session\ChatSessionInterface;

/**
 * Same contract as the real session: pump() hands the listener at most one event, so a test cannot
 * observe an ordering the transport would never produce.
 */
final class FakeChatSession implements ChatSessionInterface
{
    /** @var list<array{method: string, args: list<mixed>}> */
    public array $calls = [];

    public ?string $workspaceKey = 'here';

    public SessionInfo $info;
    public ConversationSnapshot $nextConversation;
    public MeInfo $me;

    /** @var list<ConversationSummary> */
    public array $conversations = [];
    public bool $sharedWithWeb = false;

    /** @var list<Tier> */
    public array $tiers = [];

    /** @var list<string|null> the reasoning mode of every startConversation/sendMessage, in call order */
    public array $reasonings = [];

    /** @var list<list<Attachment>> the files of every startConversation/sendMessage, in call order (kept out of calls() so its arguments stay stable) */
    public array $attachmentsSent = [];

    /** @var list<array<string, mixed>|ToolCallReport> */
    private array $queue = [];

    /** @var (callable(array<string, mixed>): void)|null */
    private $listener;

    /** @var (callable(ToolCallReport): void)|null */
    private $toolListener;

    /** @var list<array{question: string, options: list<string>, allow_other: bool}>|null */
    private ?array $question = null;
    private ?string $plan = null;

    /** @var list<array{content: string, status: 'pending'|'in_progress'|'done'}> */
    private array $todos = [];

    private ?ConversationSnapshot $current = null;
    private ?\Throwable $nextPumpFailure = null;

    /** @var array<string, \Throwable> */
    private array $failures = [];

    public function __construct()
    {
        $this->info = new SessionInfo('https://hub.example.test', 'jwt', ['topic'], 'device-public-id', 'test-device', null, 'session-1');
        $this->me = new MeInfo('Ada User', 'ada@example.test', 'test-device', 'darwin-arm64', null);
        $this->nextConversation = new ConversationSnapshot('00000000-0000-4000-8000-000000000001', 1, null, null, null, 'private', 'jwt', ['topic'], [], []);
    }

    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        $this->queue[] = $event;
    }

    /**
     * A local tool call as the UI sees it: a start, then an end. Delivered one per pump(), like
     * events, and in order.
     *
     * @param array<string, mixed> $arguments
     */
    public function emitToolCall(string $toolName, array $arguments, string $output = '', bool $isError = false, float $durationMs = 12.0, bool $inSubtask = false): void
    {
        $this->emitToolStarted($toolName, $arguments, $inSubtask);
        $this->emitToolFinished($toolName, $arguments, $output, $isError, $durationMs, $inSubtask);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function emitToolStarted(string $toolName, array $arguments, bool $inSubtask = false): void
    {
        $this->queue[] = new ToolCallReport($toolName, ToolCallSummary::describe($arguments), ToolCallPhase::Started, inSubtask: $inSubtask);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $lines
     */
    public function emitToolProgress(string $toolName, array $arguments, array $lines): void
    {
        $this->queue[] = new ToolCallReport($toolName, ToolCallSummary::describe($arguments), ToolCallPhase::Progress, output: $lines);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function emitToolFinished(string $toolName, array $arguments, string $output = '', bool $isError = false, float $durationMs = 12.0, bool $inSubtask = false): void
    {
        $decision = $isError ? AuditDecision::Error : AuditDecision::Executed;
        $this->queue[] = ToolCallReport::finished($toolName, $arguments, new ToolCallResult($output, $isError), $decision, $durationMs, $inSubtask);
    }

    public function failNextPumpWith(\Throwable $e): void
    {
        $this->nextPumpFailure = $e;
    }

    public function throwOn(string $method, \Throwable $e): void
    {
        $this->failures[$method] = $e;
    }

    /**
     * @return list<list<mixed>>
     */
    public function calls(string $method): array
    {
        return array_values(array_map(
            static fn (array $call): array => $call['args'],
            array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method),
        ));
    }

    public function onEvent(callable $listener): void
    {
        $this->listener = $listener;
    }

    public function onToolCall(callable $listener): void
    {
        $this->toolListener = $listener;
    }

    public function announce(): SessionInfo
    {
        $this->record(__FUNCTION__);

        return $this->info;
    }

    public function tiers(): array
    {
        $this->record(__FUNCTION__);

        return $this->tiers;
    }

    public function startConversation(string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): ConversationSnapshot
    {
        $this->attachmentsSent[] = $attachments;
        $this->reasonings[] = $reasoning;
        $this->record(__FUNCTION__, $message, $tier);

        return $this->current = $this->nextConversation;
    }

    public function resumeConversation(string $uuid): ConversationSnapshot
    {
        $this->record(__FUNCTION__, $uuid);

        return $this->current = $this->nextConversation;
    }

    public function refreshConversation(): ConversationSnapshot
    {
        $this->record(__FUNCTION__);

        return $this->current = $this->nextConversation;
    }

    public function recentConversations(int $limit = 20): array
    {
        $this->record(__FUNCTION__, $limit);

        return \array_slice($this->conversations, 0, $limit);
    }

    public function resumeLatestConversation(): ?ConversationSnapshot
    {
        $this->record(__FUNCTION__);

        return [] === $this->conversations ? null : ($this->current = $this->nextConversation);
    }

    public function workspaceKey(): ?string
    {
        return $this->workspaceKey;
    }

    public function me(): MeInfo
    {
        $this->record(__FUNCTION__);

        return $this->me;
    }

    public function currentConversation(): ?ConversationSnapshot
    {
        return $this->current;
    }

    public function sendMessage(string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): void
    {
        $this->attachmentsSent[] = $attachments;
        $this->reasonings[] = $reasoning;
        $this->record(__FUNCTION__, $message, $tier);
    }

    public function stopStreaming(): void
    {
        $this->record(__FUNCTION__);
    }

    public function shareWithWeb(bool $visible): bool
    {
        $this->record(__FUNCTION__, $visible);

        return $this->sharedWithWeb = $visible;
    }

    public function isSharedWithWeb(): bool
    {
        return $this->sharedWithWeb;
    }

    public function compact(): void
    {
        $this->record(__FUNCTION__);
    }

    public function decideApproval(int $approvalId, string $toolName, array $arguments, bool $approve, bool $remember, bool $resubmit = false): void
    {
        $this->record(__FUNCTION__, $approvalId, $toolName, $arguments, $approve, $remember, $resubmit);
    }

    /**
     * What the model asked through `ask_user`: remembered, then delivered like the real session does.
     *
     * @param list<array{question: string, options: list<string>, allow_other: bool}> $questions
     */
    public function emitQuestion(array $questions): void
    {
        $this->question = $questions;
        $this->emit(['type' => 'cli.question', 'questions' => $questions]);
    }

    public function pendingQuestion(): ?array
    {
        $this->record(__FUNCTION__);

        return $this->question;
    }

    public function dismissQuestion(): void
    {
        $this->record(__FUNCTION__);
        $this->question = null;
    }

    /**
     * @param list<array{content: string, status: 'pending'|'in_progress'|'done'}> $tasks
     */
    public function emitTodos(array $tasks): void
    {
        $this->todos = $tasks;
        $this->emit(['type' => 'cli.todo', 'tasks' => $tasks]);
    }

    public function emitPlan(string $plan): void
    {
        $this->plan = $plan;
        $this->emit(['type' => 'cli.plan', 'plan' => $plan]);
    }

    public function pendingPlan(): ?string
    {
        $this->record(__FUNCTION__);

        return $this->plan;
    }

    public function dismissPlan(): void
    {
        $this->record(__FUNCTION__);
        $this->plan = null;
    }

    public function todos(): array
    {
        $this->record(__FUNCTION__);

        return $this->todos;
    }

    public function endSession(): void
    {
        $this->record(__FUNCTION__);
    }

    public function pump(): void
    {
        if (null !== $this->nextPumpFailure) {
            $e = $this->nextPumpFailure;
            $this->nextPumpFailure = null;

            throw $e;
        }

        if ([] === $this->queue) {
            return;
        }

        $next = array_shift($this->queue);
        if ($next instanceof ToolCallReport) {
            null === $this->toolListener ?: ($this->toolListener)($next);

            return;
        }

        null === $this->listener ?: ($this->listener)($next);
    }

    public function close(): void
    {
        $this->record(__FUNCTION__);
    }

    private function record(string $method, mixed ...$args): void
    {
        $this->calls[] = ['method' => $method, 'args' => array_values($args)];

        if (isset($this->failures[$method])) {
            throw $this->failures[$method];
        }
    }
}

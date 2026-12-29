<?php

declare(strict_types=1);

namespace Ada\Cli\Runner;

use Ada\Cli\Agent\Attachment;
use Ada\Cli\Agent\AttachmentRefusedException;
use Ada\Cli\Agent\Attachments;
use Ada\Cli\Agent\FileMentions;
use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Auth\CredentialsResolver;
use Ada\Cli\Config\Settings;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Http\TlsPolicy;
use Ada\Cli\Http\UpgradeRequiredException;
use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Mcp\ToolCallSummary;
use Ada\Cli\Policy\ApprovalGate;
use Ada\Cli\Policy\GateOutcome;
use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Runner\Output\StreamJsonWriter;
use Ada\Cli\Session\ChatSessionBundle;
use Ada\Cli\Session\ChatSessionFactory;
use Ada\Cli\Session\ChatSessionInterface;
use Ada\Cli\Session\PrintToolOptions;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\Transcript\ToolActivityLine;
use Ada\Cli\Tui\Transcript\ToolState;
use Ada\Cli\Version;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * `ada -p "question"` (and `echo … | ada -p`): a single turn, plain Markdown out, exit 0/1. A
 * genuinely separate code path from the TUI, never "the TUI in a degraded mode" — running Symfony
 * Tui without a TTY does not fail, it spins at ~99% CPU forever because the raw-mode tick loop never
 * settles.
 *
 * No local tools by default: an approval card cannot be rendered outside a TUI, so a write tool must
 * never even be announced here. `--tools` opts into the read-only ones only.
 */
final class PrintRunner
{
    private const float POLL_INTERVAL_SECONDS = 0.1;
    private const float MAX_WAIT_SECONDS = 180.0;
    private const int MAX_DENIALS = 10;
    private const int STDIN_GRACE_SECONDS = 2;
    // a failed turn ends before the server says why: its `error` follows the `turn_complete`
    private const float LATE_ERROR_GRACE_SECONDS = 1.0;

    private float $maxWait = self::MAX_WAIT_SECONDS;
    private ?StreamJsonWriter $stream = null;

    /**
     * @param (\Closure(\Ada\Cli\Auth\Credentials, string, bool, PrintToolOptions, bool, Settings): ChatSessionBundle)|null $sessionFactory
     * @param (\Closure(bool): ?string)|null                                                                                $readStdin      the piped input, null when stdin is a terminal
     * @param (\Closure(float): void)|null                                                                                  $sleep
     */
    public function __construct(
        private readonly CredentialsResolver $credentialsResolver,
        private readonly Settings $settings,
        private readonly ?\Closure $sessionFactory = null,
        private readonly ?\Closure $readStdin = null,
        private readonly Clock $clock = new SystemClock(),
        private readonly ?\Closure $sleep = null,
    ) {
    }

    public function run(RunOptions $options, SymfonyStyle $io, OutputInterface $output): int
    {
        $json = $options->json();
        $this->maxWait = (float) ($options->maxTurnSeconds ?? self::MAX_WAIT_SECONDS);
        $this->stream = OutputFormat::StreamJson === $options->output
            ? new StreamJsonWriter(static fn (string $line) => $output->writeln($line, OutputInterface::OUTPUT_RAW), $this->clock)
            : null;
        // the result is the whole output of `json`, and the last line of `stream-json`
        $report = function (string $status, string $answer, ?string $error, ?array $conversation = null, array $steps = [], array $approvals = [], ?array $usage = null) use ($output, $json): void {
            $result = ['status' => $status, 'answer' => $answer, 'error' => $error, 'conversation' => $conversation, 'steps' => $steps, 'approvals' => $approvals, 'usage' => $usage];
            if (null !== $this->stream) {
                $this->stream->line('result', $result);
            } elseif ($json) {
                $output->writeln(self::encode($result), OutputInterface::OUTPUT_RAW);
            }
        };
        $fail = static function (string $message, int $code = Command::FAILURE) use ($io, $report): int {
            $io->error(TerminalText::sanitize($message));
            $report('error', '', $message);

            return $code;
        };

        // a message made of files alone is valid, as on the server
        $message = $this->resolveMessage($options->prompt) ?? ([] === $options->attach ? null : '');
        if (null === $message) {
            return $fail('No message given. Pass one as an argument, or pipe it on stdin.', Command::INVALID);
        }

        $credentials = $this->credentialsResolver->resolve();
        if (null === $credentials || '' === $credentials->token) {
            return $fail('Not logged in. Run `ada` and type /login, or set ADA_TOKEN/ADA_SERVER.');
        }

        $insecure = TlsPolicy::resolve($io);

        try {
            $bundle = ($this->sessionFactory ?? ChatSessionFactory::createForPrint(...))($credentials, $options->rootPath(), $options->allowHome, $options->printTools(), $insecure, $this->settings);
            foreach ($options->sessionRules() as $rule) {
                $bundle->permissions->add($rule);
            }
            $bundle->session->announce();
        } catch (PolicyException|SessionRevokedException|UpgradeRequiredException $e) {
            return $fail($e->getMessage());
        } catch (TransportExceptionInterface|\RuntimeException $e) {
            return $fail(\sprintf('Cannot reach %s: %s', $credentials->server, $e->getMessage()));
        }

        if ($options->noSandbox && [] !== $options->allow) {
            $io->getErrorStyle()->warning('--no-sandbox: the commands allowed with --allow run with your full privileges.');
        }

        $gate = new ApprovalGate($bundle->permissions, $bundle->registry);
        $steps = [];
        $approvals = [];
        $this->listenToToolCalls($bundle->session, $io->isVeryVerbose() ? $io->getErrorStyle() : null, $steps);

        $answer = '';
        $usage = null;
        $counted = [];
        $failure = null;
        $failed = false;
        $done = false;
        $stalled = false;
        $answered = false;
        $completedAt = null;
        // every decision re-runs the turn on the server, and each run ends with its own turn_complete
        $expectedTurns = 1;
        $deadline = $this->clock->now() + $this->maxWait;

        $bundle->session->onEvent(function (array $event) use ($bundle, $gate, $io, &$approvals, &$answer, &$usage, &$counted, &$failure, &$failed, &$done, &$stalled, &$answered, &$completedAt, &$expectedTurns, &$deadline): void {
            $this->stream($event);
            match ($event['type'] ?? null) {
                'assistant_start' => [$answer, $answered] = ['', false],
                'assistant_final' => [$answer, $usage, $answered] = [(string) ($event['content'] ?? ''), self::addUsage($usage, $event, $counted), true],
                'error' => [$failed, $done, $failure] = [true, true, isset($event['message']) ? (string) $event['message'] : null],
                'turn_complete' => $completedAt = --$expectedTurns <= 0 ? $this->clock->now() : null,
                'cli.turn_stalled' => $stalled = true,
                'approval_request' => $this->onApprovalRequest($event, $bundle->session, $gate, $io->getErrorStyle(), $approvals, $expectedTurns, $deadline, $failed, $done, $failure),
                default => null,
            };
        });

        $mentions = FileMentions::note(FileMentions::resolve($message, $bundle->pathGuard));
        if (null !== $mentions) {
            $message = $mentions."\n\n".$message;
        }

        try {
            $attachments = $this->prepareAttachments($options, $bundle, $io->getErrorStyle());
            if (!$this->sendTurn($bundle->session, $options, $message, $attachments)) {
                $bundle->session->close();

                return $fail('No conversation to continue in this folder. Pass its id with --resume, or start one.');
            }
        } catch (\Throwable $e) {
            $bundle->session->close();

            return $fail($e->getMessage());
        }

        $started = $bundle->session->currentConversation();
        $this->stream?->line('init', ['conversation' => null === $started ? null : ['uuid' => $started->uuid, 'model' => $started->model], 'version' => Version::TAG]);

        $interrupted = self::watchSignals();
        // a command running in the foreground stops too: the loop below does not turn while it runs
        $bundle->interruption?->whileWaiting(static function () use ($interrupted, $bundle): void {
            if ($interrupted()) {
                $bundle->interruption?->request();
            }
        });

        try {
            while (true) {
                $bundle->session->pump();

                if ($stalled && !$done) {
                    $stalled = false;
                    $answer = $this->answerIfTurnEnded($bundle->session) ?? $answer;
                    $done = '' !== $answer;
                }

                // a turn that ended without an answer is given a moment to say what went wrong
                if (null !== $completedAt && ($answered || $this->clock->now() - $completedAt >= self::LATE_ERROR_GRACE_SECONDS)) {
                    $done = true;
                }

                if ($done || $interrupted() || $this->clock->now() >= $deadline) {
                    break;
                }

                null === $this->sleep ? usleep((int) (self::POLL_INTERVAL_SECONDS * 1_000_000)) : ($this->sleep)(self::POLL_INTERVAL_SECONDS);
            }

            if ($done && !$failed && !$answered && '' === $answer) {
                [$failed, $failure] = [true, $this->errorOfTheLastTurn($bundle->session) ?? 'The assistant returned no answer.'];
            }
        } catch (\Throwable $e) {
            // a server that restarts mid-turn, a revoked token: the run still ends on a result
            [$failed, $done, $failure] = [true, true, $e->getMessage()];
        }

        $conversation = $bundle->session->currentConversation();
        if (!$done) {
            // nobody waits for it any more: the turn would hold a worker, and this device, until its budget ran out
            try {
                $bundle->session->stopStreaming();
            } catch (\Throwable) {
            }
        }
        $bundle->session->close();
        if ($done) {
            try {
                $bundle->hooks?->turnEnded();
            } catch (\Throwable) {
                // a hook never changes how the run ends
            }
        }
        $summary = null === $conversation ? null : ['uuid' => $conversation->uuid, 'model' => $conversation->model];

        if (!$done && $interrupted()) {
            $io->error('Interrupted.');
            $report('error', $answer, 'Interrupted.', $summary, $steps, $approvals, $usage);

            return 130;
        }

        if (!$done) {
            $io->error('Timed out waiting for a response.');
            $report('timeout', $answer, 'Timed out waiting for a response.', $summary, $steps, $approvals, $usage);

            return Command::FAILURE;
        }

        if ($failed) {
            $reason = $failure ?? ('' !== $answer ? $answer : 'The assistant reported an error.');
            $io->error(TerminalText::sanitize($reason));
            $report('error', $answer, $reason, $summary, $steps, $approvals, $usage);

            return Command::FAILURE;
        }

        $json ? $report('ok', $answer, null, $summary, $steps, $approvals, $usage) : $output->writeln($output->isDecorated() ? TerminalText::sanitize($answer) : $answer, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }

    /**
     * Nobody is there to ask: a call a flag pre-approved is approved, every other one is refused with
     * what to pass to allow it. Both re-run the turn, so the model reads the outcome and goes on.
     *
     * @param array<string, mixed>       $event
     * @param list<array<string, mixed>> $approvals
     */
    private function onApprovalRequest(array $event, ChatSessionInterface $session, ApprovalGate $gate, SymfonyStyle $stderr, array &$approvals, int &$expectedTurns, float &$deadline, bool &$failed, bool &$done, ?string &$failure): void
    {
        $decision = $gate->decide(PendingApproval::fromArray($event));
        $approval = $decision->approval;
        $target = ToolCallSummary::describe($approval->arguments);

        [$approve, $reason] = match ($decision->outcome) {
            GateOutcome::Covered => [true, 'pre-approved by '.($decision->rule?->describe() ?? 'a flag')],
            GateOutcome::Forbidden => [false, 'refused by policy'],
            GateOutcome::Ask => [false, self::howToAllow($approval->toolName, $decision->suggestedPrefix)],
        };

        // what a flag covers is the work asked for, however long; a refusal the model keeps running into is a loop
        $denials = \count(array_filter($approvals, static fn (array $decided): bool => 'denied' === $decided['decision']));
        if (!$approve && $denials >= self::MAX_DENIALS) {
            [$failed, $done, $failure] = [true, true, \sprintf('More than %d refused calls in one run: the assistant keeps asking for what the flags do not allow.', self::MAX_DENIALS)];

            return;
        }

        if (!$approve) {
            $stderr->writeln(\sprintf('<error>✗ %s%s — %s</error>', OutputFormatter::escape(TerminalText::sanitize($approval->toolName)), null === $target ? '' : ' '.OutputFormatter::escape(TerminalText::sanitize($target)), OutputFormatter::escape(TerminalText::sanitize($reason))));
        }

        try {
            $session->decideApproval($approval->id, $approval->toolName, $approval->arguments, $approve, false, true);
        } catch (\Throwable $e) {
            [$failed, $done, $failure] = [true, true, $e->getMessage()];

            return;
        }

        ++$expectedTurns;
        $deadline = $this->clock->now() + $this->maxWait;
        $approvals[] = $decided = ['tool' => $approval->toolName, 'target' => $target, 'decision' => $approve ? 'approved' : 'denied', 'reason' => $reason];
        $this->stream?->line('approval', $decided);
    }

    /**
     * @param list<string>|null $suggested
     */
    private static function howToAllow(string $tool, ?array $suggested): string
    {
        return match (true) {
            PermissionRule::isFileEdit($tool) => 'needs approval; pass --allow-edits',
            PermissionRule::FS_MOVE === $tool => 'needs approval; pass --allow-moves',
            PermissionRule::SHELL_RUN === $tool && null !== $suggested => \sprintf('needs approval; pass --allow "%s"', implode(' ', $suggested)),
            PermissionRule::SHELL_RUN === $tool => 'cannot be pre-approved from -p',
            default => 'cannot be approved from -p',
        };
    }

    /**
     * One listener serves both `-vv` (each call on stderr, the way the chat shows it — stdout stays
     * the answer) and the `steps` of the JSON output: a session keeps a single tool-call listener.
     *
     * @param list<array<string, mixed>> $steps
     */
    private function listenToToolCalls(ChatSessionInterface $session, ?SymfonyStyle $trace, array &$steps): void
    {
        $session->onToolCall(function (ToolCallReport $report) use ($trace, &$steps): void {
            $this->stream?->tool($report);
            if (ToolCallPhase::Finished !== $report->phase) {
                return;
            }

            $steps[] = ['tool' => $report->toolName, 'target' => $report->target, 'ok' => !$report->isError, 'summary' => $report->summary, 'duration_ms' => (int) round($report->durationMs)] + ($report->inSubtask ? ['in_subtask' => true] : []);
            $trace?->writeln(ToolActivityLine::format($report->isError ? ToolState::Error : ToolState::Done, $report->toolName, $report->target, $report->summary, $report->durationMs));
        });
    }

    /**
     * What `stream-json` says of an event while the turn runs; the answer's text goes out as deltas.
     *
     * @param array<string, mixed> $event
     */
    private function stream(array $event): void
    {
        if (null === $this->stream) {
            return;
        }

        match ($event['type'] ?? null) {
            'assistant_start', 'assistant_update', 'assistant_final' => $this->stream->text($event),
            'assistant_steps' => $this->stream->steps($event),
            'error' => $this->stream->line('error', ['message' => isset($event['message']) ? (string) $event['message'] : null]),
            'cli.connection_lost' => $this->stream->line('connection', ['state' => 'lost']),
            'cli.reconnecting' => $this->stream->line('connection', ['state' => 'reconnecting', 'attempt' => (int) ($event['attempt'] ?? 1)]),
            'cli.reconnected' => $this->stream->line('connection', ['state' => 'reconnected']),
            'cli.turn_stalled' => $this->stream->line('connection', ['state' => 'stalled', 'seconds' => (int) ($event['seconds'] ?? 0)]),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function encode(array $result): string
    {
        return json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The tokens the run used: what each turn's final answer reported, added up — `context_tokens` is the
     * size of the last request, which does not add up. A frame replayed after a reconnection (same
     * stream) counts once, and a run no turn reported anything for has no usage at all.
     *
     * @param array<string, int>|null $total
     * @param array<string, mixed>    $event   an `assistant_final`
     * @param array<string, true>     $counted the streams already added
     *
     * @return array<string, int>|null
     */
    private static function addUsage(?array $total, array $event, array &$counted): ?array
    {
        $usage = $event['usage'] ?? null;
        $stream = (string) ($event['stream_id'] ?? '');
        if (!\is_array($usage) || ('' !== $stream && isset($counted[$stream]))) {
            return $total;
        }
        if ('' !== $stream) {
            $counted[$stream] = true;
        }

        $number = static fn (string $key): int => \is_int($usage[$key] ?? null) ? max(0, $usage[$key]) : 0;
        $total ??= ['prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0, 'context_tokens' => 0];

        return [
            'prompt_tokens' => $total['prompt_tokens'] + $number('prompt_tokens'),
            'completion_tokens' => $total['completion_tokens'] + $number('completion_tokens'),
            'cached_tokens' => $total['cached_tokens'] + $number('cached_tokens'),
            'context_tokens' => $number('context_tokens'),
        ];
    }

    /**
     * A silent turn may have ended without us hearing: the server knows. Its last answer when it is
     * no longer waiting for one, null while it still is (or cannot be asked).
     */
    private function answerIfTurnEnded(ChatSessionInterface $session): ?string
    {
        try {
            $conversation = $session->refreshConversation();
        } catch (\Throwable) {
            return null;
        }

        if ($conversation->awaitingReply) {
            return null;
        }

        foreach (array_reverse($conversation->messages) as $message) {
            if ('assistant' === $message->role && '' !== $message->content) {
                return $message->content;
            }
        }

        return null;
    }

    // what the server recorded for a turn that failed before this process heard why
    private function errorOfTheLastTurn(ChatSessionInterface $session): ?string
    {
        try {
            $messages = $session->refreshConversation()->messages;
        } catch (\Throwable) {
            return null;
        }

        $last = [] === $messages ? null : $messages[array_key_last($messages)];

        return null !== $last && 'assistant' === $last->role && $last->isError && '' !== $last->content ? $last->content : null;
    }

    /**
     * Ctrl+C and a `kill` end the run through the same exit as a timeout, so the turn is stopped on the server too.
     *
     * @return \Closure(): bool whether one was received
     */
    private static function watchSignals(): \Closure
    {
        $received = false;
        if (\function_exists('pcntl_async_signals') && \function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([\SIGINT, \SIGTERM, \SIGHUP] as $signal) {
                pcntl_signal($signal, static function () use (&$received): void {
                    $received = true;
                });
            }
        }

        return static function () use (&$received): bool {
            return $received;
        };
    }

    /**
     * What `--attach` sends: every path goes through the workspace policy, then the limits and the tier decide,
     * so nothing leaves the machine that a human at the TUI could not have attached either.
     *
     * @return list<Attachment>
     *
     * @throws AttachmentRefusedException
     */
    private function prepareAttachments(RunOptions $options, ChatSessionBundle $bundle, SymfonyStyle $stderr): array
    {
        if ([] === $options->attach) {
            return [];
        }

        $files = new Attachments($bundle->pathGuard, $bundle->session->me()->uploadLimits());
        foreach ($options->attach as $path) {
            $files->add($path);
        }

        $name = $options->model ?? $this->settings->defaultTier();
        // a name the server no longer offers falls back to its default, as the server does
        $tier = null;
        $default = null;
        foreach ($bundle->session->tiers() as $candidate) {
            if ($candidate->name === $name) {
                $tier = $candidate;
            }
            if ($candidate->isDefault) {
                $default = $candidate;
            }
        }
        $tier ??= $default;

        if (true === $tier?->isPublic()) {
            if ($this->settings->blockToolsOnPublicTier()) {
                throw new AttachmentRefusedException('The selected tier is not private, so the files stay here: pick a private tier with --model, or drop --attach.');
            }
            $stderr->warning('The files go to a tier that is not private.');
        }
        $files->assertSendable(null === $tier || $tier->vision);

        return $files->all();
    }

    /**
     * @param list<Attachment> $attachments
     *
     * @return bool false when `--continue` found nothing to continue
     */
    private function sendTurn(ChatSessionInterface $session, RunOptions $options, string $message, array $attachments = []): bool
    {
        if (null !== $options->resume) {
            $session->resumeConversation($options->resume);
        } elseif ($options->continue) {
            if (null === $session->resumeLatestConversation()) {
                return false;
            }
        } else {
            $session->startConversation($message, $options->model ?? $this->settings->defaultTier(), null, $attachments);

            return true;
        }

        $session->sendMessage($message);

        return true;
    }

    /**
     * The argument and the piped input, in that order, when both are there.
     */
    private function resolveMessage(?string $prompt): ?string
    {
        $parts = array_filter(
            [null === $prompt ? '' : trim($prompt), trim((string) ($this->readStdin ?? self::readPipedStdin(...))(null !== $prompt && '' !== trim($prompt)))],
            static fn (string $part): bool => '' !== $part,
        );

        return [] === $parts ? null : implode("\n\n", $parts);
    }

    /**
     * @param bool $optional a message was already given: an input left open and silent (a CI runner's) is not waited for
     */
    private static function readPipedStdin(bool $optional = false): ?string
    {
        if (stream_isatty(\STDIN)) {
            return null;
        }

        if ($optional) {
            $read = [\STDIN];
            $write = $except = null;
            if (1 !== @stream_select($read, $write, $except, self::STDIN_GRACE_SECONDS)) {
                return null;
            }
        }

        $piped = stream_get_contents(\STDIN);

        return false === $piped ? null : $piped;
    }
}

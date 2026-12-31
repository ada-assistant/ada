<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Agent\Attachment;
use Ada\Cli\Agent\AttachmentRefusedException;
use Ada\Cli\Agent\Attachments;
use Ada\Cli\Agent\FileIndex;
use Ada\Cli\Agent\FileMentions;
use Ada\Cli\Agent\ProjectMemory;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Api\Dto\ReasoningMode;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Api\Dto\UploadLimits;
use Ada\Cli\Auth\Credentials;
use Ada\Cli\Auth\CredentialStore;
use Ada\Cli\Config\SettingsStore;
use Ada\Cli\Diagnostics\Doctor;
use Ada\Cli\Hook\Hook;
use Ada\Cli\Hook\Hooks;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Http\UpgradeRequiredException;
use Ada\Cli\Mcp\ToolCallPhase;
use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\McpServer\ServerConfig;
use Ada\Cli\McpServer\Servers;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Session\ChatSessionInterface;
use Ada\Cli\Session\ToolRuntime;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Tool\LocalToolInterface;
use Ada\Cli\Tool\ToolCallException;
use Ada\Cli\Tui\Approval\ApprovalController;
use Ada\Cli\Tui\Changes\ChangeTracker;
use Ada\Cli\Tui\Completion\CompletionAction;
use Ada\Cli\Tui\Completion\CompletionPanels;
use Ada\Cli\Tui\Completion\FileCompletion;
use Ada\Cli\Tui\Completion\SlashCompletion;
use Ada\Cli\Tui\Input\CancelKeyWatcher;
use Ada\Cli\Tui\Input\InputHistory;
use Ada\Cli\Tui\Login\LoginFlowController;
use Ada\Cli\Tui\Login\LoginStep;
use Ada\Cli\Tui\Plan\PlanController;
use Ada\Cli\Tui\Prompt\HistorySearchPrompt;
use Ada\Cli\Tui\Prompt\PickerPrompt;
use Ada\Cli\Tui\Prompt\PromptController;
use Ada\Cli\Tui\Prompt\TierPrompt;
use Ada\Cli\Tui\Question\QuestionController;
use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\Settings\SettingsController;
use Ada\Cli\Tui\Shell\ShellPassthroughController;
use Ada\Cli\Tui\Slash\CustomCommand;
use Ada\Cli\Tui\Slash\CustomCommands;
use Ada\Cli\Tui\Slash\SlashCommandDispatcher;
use Ada\Cli\Tui\Tasks\TasksController;
use Ada\Cli\Tui\Transcript\Transcript;
use Symfony\Component\Tui\Event\ChangeEvent;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Tui;

/**
 * The chat screen's composition root: it wires the layout, the transcript, the status bar, the prompt
 * controller, the slash dispatcher and completion panel, the login flow and the settings panel to a
 * ChatSessionInterface, and owns what spans them — the turn in flight, the conversation's tier, the
 * server events (shapes of App\Mercure\ConversationEventPublisher), the Ctrl+C / Escape precedence.
 *
 * No credentials, a revoked token, or a logout leave the screen disconnected behind a red notice
 * above the input inviting `/login`; only an explicit `/login` starts a device flow. `$session` is
 * therefore nullable throughout: there is no connected/disconnected split into two classes, only a
 * screen that may or may not have a session behind it yet.
 *
 * `ask_user` questions reach the screen as a local `cli.question` event; the prompt opens once the turn
 * that asked them is over, and the answers go back as an ordinary user message.
 */
final class ChatScreen
{
    private readonly ChatLayout $layout;
    private readonly StatusBar $statusBar;
    private readonly PromptController $prompts;
    private readonly CompletionPanels $completion;
    private readonly SlashCommandDispatcher $slash;
    private readonly CustomCommands $customCommands;
    private readonly LoginFlowController $loginFlow;
    private readonly SettingsController $settings;
    private readonly Transcript $transcript;
    private readonly WelcomeBanner $welcome;
    private ?string $availableUpdate = null;
    private readonly ApprovalController $approvals;
    private readonly QuestionController $questions;
    private readonly PlanController $plans;
    private readonly ChangeTracker $changes;
    private readonly TasksController $tasks;
    private readonly ContextGauge $gauge;

    private ?string $currentStreamId = null;
    private ?string $serverToolKey = null;
    private ?string $lastSurfacedError = null;

    /** after a reload mid-turn: the answer still to come belongs to a stream this screen never saw start */
    private bool $adoptNextStream = false;
    private bool $turnInFlight = false;
    private readonly CancelKeyWatcher $cancelKeys;
    /** @var array{shown: string, prompt: string}|null typed while a turn runs: sent when it ends */
    private ?array $queued = null;
    private bool $turnFailed = false;
    private bool $compacting = false;
    private ?float $lastProgressPaintAt = null;

    private bool $conversationStarted = false;
    private ?string $pendingTierName = null;
    private ?string $pendingReasoning = null;
    private bool $currentTierIsPublic = false;
    private readonly Attachments $attachments;
    private ?UploadLimits $uploadLimits = null;

    /** @var (\Closure(string): void)|null the next submitted line goes here instead of becoming a message */
    private ?\Closure $capture = null;

    /** the input is being set from the history: not a keystroke */
    private bool $recalling = false;

    private ?ChatSessionInterface $session = null;
    private ?string $server = null;
    private ?string $token = null;
    private ?Credentials $unreachable = null;
    private ?string $deviceSlug = null;
    private ?string $pendingResumeUuid = null;

    // the project's hooks and servers files as `/hooks` and `/mcp` last listed them: an approval covers those bytes
    private ?string $shownHooksHash = null;
    private ?string $shownServersHash = null;
    private bool $pendingContinue = false;
    private const float CONFIRM_WINDOW_SECONDS = 0.8;
    private const string INIT_PROMPT = <<<'TXT'
        Write the AGENTS.md of this project: what an agent starting here with no memory needs to work in it, and nothing it can see by itself.

        1. Explore first, with the read-only tools: the README, the manifests and lock files (composer.json, package.json, pyproject.toml, Cargo.toml, go.mod, Makefile…), the CI configuration, the folder layout, an existing AGENTS.md, CLAUDE.md, .cursorrules or CONTRIBUTING.md.
        2. Then write AGENTS.md at the root with fs_write (if one exists, improve it with fs_edit and keep what is still true):
           - the commands to install, build, lint, run the tests, and run one test alone, exactly as this project runs them;
           - the layout in a few lines: what lives where, only what is not obvious from the names;
           - the conventions the code really follows (naming, structure, error handling, tests) and what must not be done;
           - anything surprising: required services, generated files not to edit, an order to respect.

        Keep it under 150 lines, as short lists. State only what you read in the project: no generic advice, no guess presented as a fact. If something essential cannot be found, say so in your answer instead of inventing it.
        TXT;

    private const string PLAN_MODE_NOTE = 'Plan mode is on: explore with read-only tools only, then call `plan_propose` with a Markdown plan and stop. Writing tools and `shell_run` are refused until the user approves the plan.';
    private const float PROGRESS_PAINT_INTERVAL = 0.1;

    private readonly Notifier $notifier;
    private readonly ProgramStatusReporter $programStatus;
    private readonly ShellPassthroughController $shell;
    private float $turnStartedAt = 0.0;

    private ?string $armedAction = null;
    private float $armedUntil = 0.0;

    public function __construct(
        private readonly Tui $tui,
        private readonly Keybindings $keybindings,
        private readonly ToolRuntime $runtime,
        /** @var \Closure(Credentials): ChatSessionInterface */
        private readonly \Closure $connect,
        private readonly CredentialStore $credentialStore,
        private readonly SettingsStore $settingsStore,
        private readonly Doctor $doctor,
        private readonly bool $insecure = false,
        private readonly Clock $clock = new SystemClock(),
        private readonly InputHistory $history = new InputHistory(null),
        ?\Closure $gitRunner = null,
        // only asked of a server that predates sessions: returns why a second ada cannot run, or null
        private readonly ?\Closure $legacyInstanceGuard = null,
        // false under NO_COLOR or --no-ansi: the diff of an approval stays plain
        private readonly bool $color = true,
        ?CustomCommands $customCommands = null,
    ) {
        $this->cancelKeys = new CancelKeyWatcher($this->runtime->interruption);
        $this->customCommands = $customCommands ?? CustomCommands::default($this->runtime->pathGuard);
        $this->attachments = new Attachments($this->runtime->pathGuard);
        $this->layout = new ChatLayout($tui, SettingsController::items($this->runtime->settings), $this->runtime->settings->inputLines());
        $this->welcome = new WelcomeBanner($this->runtime->workspace->base);
        $this->transcript = new Transcript($this->layout->transcriptContainer, $this->welcome);
        $this->statusBar = new StatusBar($this->layout->statusLine, $this->clock, $this->runtime->workspace->base);
        $this->gauge = new ContextGauge(fn (): ?ChatSessionInterface => $this->session, fn (): ?string => $this->effectiveTierName());
        $this->notifier = new Notifier($tui->getTerminal(), $this->runtime->settings);
        $this->programStatus = new ProgramStatusReporter($tui->getTerminal(), $this->runtime->settings);
        $this->loginFlow = new LoginFlowController($this->clock, $this->insecure, $this->say(...), $this->setLoginActivity(...));
        $this->prompts = new PromptController(
            $this->layout,
            $this->statusBar,
            $this->keybindings->getParser(),
            $this->notifier->prompt(...),
            $this->captureNextLine(...),
            $this->onPromptOpened(...),
            $this->onPromptClosed(...),
        );

        $this->layout->input->onSubmit($this->onSubmit(...));
        $this->layout->input->onChange($this->onInputChange(...));
        $this->layout->input->onInput($this->onInputKey(...));

        $this->completion = new CompletionPanels(new SlashCompletion($this->layout, $this->customCommands), new FileCompletion($this->layout, new FileIndex($this->runtime->pathGuard, $this->clock)));
        $this->approvals = new ApprovalController($this->runtime, $this->prompts, $this->completion, $this->transcript, fn (): ?ChatSessionInterface => $this->session, $this->renderStatus(...), $this->handleSessionRevoked(...), $this->color);
        $this->questions = new QuestionController($this->prompts, $this->transcript, fn (): ?ChatSessionInterface => $this->session, fn (): bool => $this->turnInFlight, $this->submitLine(...));
        $this->plans = new PlanController($this->prompts, $this->transcript, $this->runtime->planMode, fn (): ?ChatSessionInterface => $this->session, fn (): bool => $this->turnInFlight, $this->submitLine(...), $this->renderStatus(...));
        $this->changes = new ChangeTracker($this->runtime, $this->transcript, $this->prompts, $this->completion, $this->isBusy(...), $gitRunner);
        $this->shell = new ShellPassthroughController($this->runtime->shell, $this->transcript, $this->isBusy(...), function (): void {
            $this->tui->requestRender();
            $this->tui->processRender();
        });
        $this->settings = new SettingsController(
            $this->layout,
            $this->runtime->settings,
            $this->settingsStore,
            fn (string $message) => $this->transcript->addError($message),
            $this->renderStatus(...),
        );
        $this->tasks = new TasksController($this->runtime->tasks, $this->prompts, $this->completion, $this->transcript);
        $this->slash = (new SlashCommandDispatcher($this->showUnknownCommand(...)))
            ->register(SlashCommandName::Model, $this->openTierPicker(...))
            ->register(SlashCommandName::Config, $this->openSettings(...))
            ->register(SlashCommandName::Login, $this->handleLoginCommand(...))
            ->register(SlashCommandName::Logout, $this->handleLogoutCommand(...))
            ->register(SlashCommandName::Status, $this->showStatus(...))
            ->register(SlashCommandName::Permissions, $this->approvals->showPermissions(...))
            ->register(SlashCommandName::Tasks, $this->tasks->show(...))
            ->register(SlashCommandName::Hooks, $this->handleHooksCommand(...))
            ->register(SlashCommandName::Mcp, $this->handleMcpCommand(...))
            ->register(SlashCommandName::Attach, $this->handleAttachCommand(...))
            ->register(SlashCommandName::Diff, $this->changes->diff(...))
            ->register(SlashCommandName::Undo, $this->changes->undo(...))
            ->register(SlashCommandName::Compact, $this->handleCompactCommand(...))
            ->register(SlashCommandName::Share, $this->handleShareCommand(...))
            ->register(SlashCommandName::Unshare, $this->handleUnshareCommand(...))
            ->register(SlashCommandName::Plan, $this->togglePlanMode(...))
            ->register(SlashCommandName::Init, $this->handleInitCommand(...))
            ->register(SlashCommandName::Remember, $this->handleRememberCommand(...))
            ->register(SlashCommandName::Doctor, $this->showDoctor(...))
            ->register(SlashCommandName::Help, $this->showHelp(...))
            ->register(SlashCommandName::New, $this->handleNewCommand(...))
            ->register(SlashCommandName::Resume, $this->handleResumeCommand(...))
            ->register(SlashCommandName::Clear, $this->handleClearCommand(...))
            ->register(SlashCommandName::Quit, $this->tui->stop(...))
            ->withCustomCommands($this->customCommands, $this->runCustomCommand(...));
        $this->slash->assertComplete();

        (new Keymap($this->tui, $this->keybindings))
            ->onCtrlC($this->handleCtrlC(...))
            ->onCtrlD($this->handleCtrlD(...))
            ->onEscape($this->handleEscape(...))
            ->onClearScreen($this->handleClearScreen(...))
            ->onUp(fn (): bool => $this->recallFromHistory(older: true))
            ->onDown(fn (): bool => $this->recallFromHistory(older: false))
            ->onShiftTab($this->handleShiftTab(...))
            ->onHistorySearch($this->openHistorySearch(...))
            ->onToggleSubtask($this->handleToggleSubtask(...))
            ->install();

        $this->renderStatus();
    }

    /**
     * Seeds the transcript from a `--resume`d conversation's own history and re-shows any
     * approval it left pending — the snapshot ChatSession::resumeConversation() just returned.
     */
    public function loadConversation(ConversationSnapshot $conversation): void
    {
        $this->conversationStarted = true;
        $this->currentTierIsPublic = $conversation->isPublic();
        // the conversation goes on with its own tier unless one was picked here: a stored default must not switch it
        $this->pendingTierName ??= $conversation->model;
        $this->pendingReasoning ??= $conversation->reasoning;
        $this->gauge->set($conversation->contextTokens);

        foreach ($conversation->messages as $message) {
            if ('user' === $message->role) {
                $this->transcript->addUser($message->content);
            } else {
                $this->transcript->addAssistant($message->content);
            }
        }
        $this->renderBanner();
        $this->renderStatus();

        if (null !== $conversation->workspace && null !== $this->session?->workspaceKey() && $conversation->workspace !== $this->session->workspaceKey()) {
            $this->transcript->addSystem('_This conversation was started in another folder: the instructions and the git state it knows are that folder\'s, while the tools work here. `/new` starts one for this folder._');
        }

        if ($conversation->openElsewhere) {
            $this->transcript->addSystem('_This conversation is also open in another terminal; the local tools run in the one that sends the last message._');
        }

        foreach ($conversation->pendingApprovals as $approval) {
            $this->approvals->handle($approval);
        }
    }

    /**
     * `--model`: the model of the conversation about to start, as if picked with `/model`.
     */
    public function requestTier(string $tierName): void
    {
        $this->pendingTierName = $tierName;
        $this->renderStatus();
    }

    /**
     * Resumes `$uuid` right away if a session is already open, otherwise once one becomes
     * available — connectSession() replays it. Runner\TuiRunner's `--resume` always goes
     * through here rather than deciding for itself whether a session exists yet.
     */
    public function requestResume(string $uuid): void
    {
        if (null !== $this->session) {
            $this->resumeConversation($uuid);
        } else {
            $this->pendingResumeUuid = $uuid;
        }
    }

    /**
     * `ada --continue`: reopens this device's most recent conversation, right away if a session is
     * open, otherwise once one becomes available — connectSession() replays it.
     */
    public function requestContinue(): void
    {
        if (null !== $this->session) {
            $this->continueLatestConversation();
        } else {
            $this->pendingContinue = true;
        }
    }

    /**
     * `ada "prompt"`: sent as the first message when a session is open. Without one it is put in the
     * input instead — the user connects with `/login`, then presses Enter, and nothing is lost.
     */
    public function requestInitialMessage(string $message): void
    {
        if (null !== $this->session) {
            $this->submitLine($message);
        } else {
            $this->layout->input->setText($message);
        }
    }

    /**
     * Declares the screen disconnected without starting a device flow: the notice above the
     * input invites `/login`. $server is kept when the caller already knows one (`$ADA_SERVER`,
     * or the server of credentials that just turned out to be revoked) so a bare `/login` still
     * knows where to go.
     */
    public function declareDisconnected(?string $server): void
    {
        $this->server = $server;
        $this->renderStatus();
    }

    /**
     * The connection `ada` opens with the stored credentials. A server that does not answer leaves
     * the screen up and the credentials in place, so `/login` tries them again before any device flow.
     *
     * @throws UpgradeRequiredException
     */
    public function connectAtStartup(Credentials $credentials): void
    {
        try {
            $this->connectSession($credentials);
            $this->unreachable = null;
        } catch (SessionRevokedException $e) {
            $this->unreachable = null;
            $this->credentialStore->clearIfToken($credentials->token);
            $this->declareDisconnected($credentials->server);
            $this->transcript->addSystem('_'.TerminalText::sanitize($e->getMessage()).'_');
        } catch (UpgradeRequiredException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->unreachable = $credentials;
            $this->declareDisconnected($credentials->server);
            $this->transcript->addError(\sprintf('✗ Cannot reach %s: %s', TerminalText::sanitize($credentials->server), TerminalText::sanitize($e->getMessage())));
            $this->transcript->addSystem('_Type /login to try again._');
        }
    }

    /**
     * Shows the login screen: a server URL prompt when none is known yet, otherwise the device
     * code straight away. The single entry point that starts a device flow — only an explicit
     * `/login` calls it; every other disconnect leaves the screen idle behind the auth notice.
     */
    public function beginLogin(?string $server): void
    {
        $this->afterLoginStep($this->loginFlow->begin($server));
    }

    private function afterLoginStep(LoginStep $step): void
    {
        if (LoginStep::NeedsServer === $step) {
            $this->captureNextLine('Enter your Ada server URL (e.g. https://ada.example.org)', fn (string $line) => $this->afterLoginStep($this->loginFlow->provideServer(trim($line))));

            return;
        }

        // the server was accepted, whether or not the flow could start
        $this->server = $this->loginFlow->server();
        $this->renderStatus();
    }

    /**
     * Wires a freshly obtained Credentials into a real ChatSession — the only place that builds
     * one, called either from TuiRunner (credentials already on disk) or from
     * pumpLogin() once the device flow completes.
     *
     * @throws SessionRevokedException
     * @throws UpgradeRequiredException
     */
    public function connectSession(Credentials $credentials): void
    {
        $session = ($this->connect)($credentials);
        $info = $session->announce();

        // a server without sessions still routes every call to the device as a whole: two ada would answer
        // each other's tools. Keep the old one-at-a-time rule there.
        $refusal = null === $info->sessionId ? ($this->legacyInstanceGuard)?->__invoke() : null;
        if (null !== $refusal) {
            $session->close();
            $this->declareDisconnected($credentials->server);
            $this->transcript->addError('✗ '.$refusal);

            return;
        }

        $this->session = $session;
        $this->uploadLimits = null;
        $this->session->onEvent($this->onServerEvent(...));
        $this->session->onToolCall($this->onToolCall(...));
        $this->server = $credentials->server;
        $this->token = $credentials->token;
        $this->deviceSlug = $info->deviceSlug;
        $this->resetConversationState();
        // the reset wiped what boot() said: a warning about the sandbox must outlive the connection
        $this->announceSandbox();
        $this->renderStatus();

        if (null !== $this->pendingResumeUuid) {
            $uuid = $this->pendingResumeUuid;
            $this->pendingResumeUuid = null;
            $this->resumeConversation($uuid);
        } elseif ($this->pendingContinue) {
            $this->pendingContinue = false;
            $this->continueLatestConversation();
        }
    }

    /**
     * A failure inside a tick must never be silent: the status bar says it, and so does the
     * transcript — once, since the same failure comes back on every tick until it clears. A lost
     * stream is not one of these any more (ChatSession reports it as `cli.connection_lost`); what is
     * left is an API call that could not reach the server, or a bug.
     */
    private function surfaceTickError(\Throwable $e): void
    {
        $message = 'connection error: '.TerminalText::sanitize($e->getMessage());

        $this->statusBar->stopActivity();
        $this->statusBar->flash($message);

        if ($message !== $this->lastSurfacedError) {
            $this->lastSurfacedError = $message;
            $this->transcript->addError('✗ '.$message);
        }
    }

    public function setAvailableUpdate(?string $version): void
    {
        $this->availableUpdate = $version;
        $this->renderStatus();
    }

    // what `ada --resume` takes to reopen what is on screen, null before the first message
    public function conversationUuid(): ?string
    {
        return $this->conversationStarted ? $this->session?->currentConversation()?->uuid : null;
    }

    public function closeSession(): void
    {
        $this->programStatus->clear();
        $this->session?->close();
    }

    public function boot(): void
    {
        $this->runtime->interruption->whileWaiting(($this->cancelKeys)(...));

        $this->tui->onTick(function (): bool {
            try {
                if (null !== $this->armedAction && $this->clock->now() >= $this->armedUntil) {
                    $this->disarmConfirmation();
                }

                $this->statusBar->setBackgroundTasks($this->runtime->tasks?->runningCount() ?? 0);
                $this->statusBar->tick();

                if ($this->loginFlow->isActive()) {
                    $this->pumpLogin();
                }

                $this->session?->pump();
                $this->lastSurfacedError = null;
                // what was pressed while a local command kept this loop from turning
                if ($this->runtime->interruption->consume() && $this->turnInFlight) {
                    $this->stopTurn();
                }
                if ('' !== $typed = $this->cancelKeys->takeTypedAhead()) {
                    $this->tui->handleInput($typed);
                }
                // a task that ended in this very pump must not keep its count until the next tick,
                // which will not come once nothing is left running
                $this->statusBar->setBackgroundTasks($this->runtime->tasks?->runningCount() ?? 0);
                $this->statusBar->tick();
            } catch (SessionRevokedException $e) {
                $this->handleSessionRevoked($e);
            } catch (\Throwable $e) {
                $this->surfaceTickError($e);
            }

            $this->reportProgramStatus();

            return $this->turnInFlight || $this->compacting || $this->loginFlow->isActive() || ($this->runtime->tasks?->runningCount() ?? 0) > 0;
        });

        $this->announceSandbox();
    }

    private function announceSandbox(): void
    {
        $hooks = $this->runtime->hooks?->status();
        if (null !== $hooks && $hooks['project']['exists'] && !$hooks['project']['approved']) {
            $this->transcript->addSystem('_This project comes with hooks (`'.Hooks::PROJECT_FILE.'`) that you have not approved: they do not run. `/hooks` shows them._');
        }

        // a guard switched off by a typing mistake must not go unnoticed
        if (null !== $hooks && null !== $hooks['personal']['error']) {
            $this->transcript->addSystem(\sprintf('_⚠ Your hooks (`%s`) are ignored: %s. `/hooks` says more._', (string) $hooks['personal']['path'], TerminalText::sanitize($hooks['personal']['error'])));
        }

        $servers = $this->runtime->servers?->status();
        if (null !== $servers) {
            if (null !== $servers['personal']['error']) {
                $this->transcript->addSystem(\sprintf('_⚠ Your MCP servers (`%s`) are ignored: %s._', (string) $servers['personal']['path'], TerminalText::sanitize($servers['personal']['error'])));
            }
            if ($servers['project']['exists'] && !$servers['project']['approved']) {
                $this->transcript->addSystem('_This project declares MCP servers (`'.Servers::PROJECT_FILE.'`) that you have not approved: they are not started. `/mcp` shows them._');
            }
            $failed = array_filter($servers['servers'], static fn (array $server): bool => null !== $server['error']);
            if ([] !== $failed) {
                $this->transcript->addSystem(\sprintf('_⚠ %d MCP server%s did not start: `/mcp` says why._', \count($failed), 1 === \count($failed) ? '' : 's'));
            }
        }

        if (null !== $error = $this->runtime->permissions->loadError()) {
            $this->transcript->addSystem('_⚠ '.TerminalText::sanitize($error).'_');
        }

        $registry = $this->runtime->registry;
        if ($registry->isReadOnlyMode() || [] === $registry->all()) {
            return;
        }

        $sandbox = $this->runtime->sandbox;
        if (null === $sandbox) {
            $this->transcript->addSystem('_⚠ No sandbox available (macOS sandbox-exec, Linux bubblewrap): the shell tool is off. `--no-sandbox` turns it on with your full privileges._');
        } elseif ('none' === $sandbox->name()) {
            $this->transcript->addSystem('_⚠ --no-sandbox: an approved shell command runs with your full privileges._');
        }
    }

    private function pumpLogin(): void
    {
        $credentials = $this->loginFlow->pump();

        if (null === $credentials) {
            // denied or expired: the flow is over, the disconnected notice is due back
            if (!$this->loginFlow->isActive()) {
                $this->renderStatus();
            }

            return;
        }

        $this->credentialStore->save($credentials);

        try {
            $this->connectSession($credentials);
        } catch (SessionRevokedException|UpgradeRequiredException $e) {
            // a session revoked or rejected the instant it's connected leaves the screen
            // disconnected rather than looping back into another device flow on its own
            $this->transcript->addSystem('_'.$e->getMessage().'_');
            $this->declareDisconnected($credentials->server);
        }
    }

    private function say(string $markdown): void
    {
        $this->transcript->addSystem($markdown);
    }

    private function setLoginActivity(?string $message): void
    {
        if (null === $message) {
            $this->statusBar->stopActivity();

            return;
        }

        $this->statusBar->startActivity($message);
    }

    /**
     * Ctrl+C means "stop the current turn" while one is in flight or a prompt is pending, "cancel
     * the login" while one is in progress, else handleIdleCtrlC() (clear the input, or a two-press
     * confirmation to quit). Never the default select_cancel behaviour
     * EditorWidget/SelectListWidget would otherwise give it (indistinguishable from Escape): Keymap
     * runs before the focused widget.
     */
    private function handleCtrlC(): bool
    {
        if ($this->settings->isOpen()) {
            $this->settings->close();
        } elseif (!$this->turnInFlight && $this->prompts->cancelCurrentIfCancellable()) {
            // a picker opened by hand: closing it stops nothing
            $this->endCapture();
        } elseif ($this->turnInFlight || $this->prompts->isActive()) {
            $this->stopTurn();
        } elseif ($this->loginFlow->isActive()) {
            $this->loginFlow->cancel();
            $this->endCapture();
            $this->transcript->addSystem('_Login cancelled — type /login to try again._');
            $this->renderStatus();
            $this->layout->focusInput();
        } else {
            $this->handleIdleCtrlC();
        }

        return true;
    }

    /**
     * Ctrl+D quits after a second press, like Claude Code: only on an empty input with no turn,
     * prompt, login or settings panel in the way. Anywhere else the key goes on to the editor, where
     * it deletes the character under the cursor.
     */
    private function handleCtrlD(): bool
    {
        if ($this->settings->isOpen() || $this->isBusy() || '' !== $this->layout->input->getText()) {
            return false;
        }

        if ($this->confirmed('exit:ctrl+d', '⚠ Press ctrl+d again to exit')) {
            $this->tui->stop();
        }

        return true;
    }

    /**
     * Asks the server to stop the turn and gives the screen back: whatever answer had streamed stays,
     * every pending prompt goes, the focus returns to the input.
     */
    private function stopTurn(): void
    {
        try {
            $this->session?->stopStreaming();
        } catch (SessionRevokedException $e) {
            $this->turnInFlight = false;
            $this->statusBar->stopActivity();
            $this->cancelPrompts();
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable) {
            // best-effort — there may be nothing to stop yet
        }

        $this->turnInFlight = false;
        $this->statusBar->stopActivity();
        $this->finishServerTool();
        $this->changes->recap();
        $this->statusBar->flash('Stopped');
        $this->cancelPrompts();
        $this->unqueue();
        $this->questions->forget();
        $this->plans->forget();
        $this->layout->focusInput();
        $this->reportProgramStatus();
    }

    /**
     * Idle Ctrl+C (no turn, prompt, login or settings in the way) mirrors Claude Code's own
     * convention: with text in the input, Ctrl+C only clears it — that press never arms the exit
     * confirmation. On an already-empty input, a first press arms a short window and shows a
     * warning above the input; a second press before it expires actually quits.
     */
    private function handleIdleCtrlC(): void
    {
        if ('' !== $this->layout->input->getText()) {
            $this->clearDraft();

            return;
        }

        if ($this->confirmed('exit:ctrl+c', '⚠ Press ctrl+c again to exit')) {
            $this->tui->stop();
        }
    }

    /**
     * Empties the input, keeping what was typed in the history so ↑ brings it back (a free-text
     * answer is never kept there).
     */
    private function clearDraft(): void
    {
        $text = $this->layout->input->getText();
        if ('' !== $text && null === $this->capture) {
            $this->history->push($text);
        }

        $this->layout->input->setText('');
        $this->completion->close();
        $this->disarmConfirmation();
    }

    /**
     * An action that discards something asks for the same key twice, like Claude Code: the first
     * press arms a short window and warns in the status bar, a second press of the same key (another
     * key starts over) before it expires confirms. boot()'s tick disarms the window once it elapses;
     * typing disarms it immediately, and arming one action replaces any other.
     */
    private function confirmed(string $action, string $warning): bool
    {
        $now = $this->clock->now();
        if ($action === $this->armedAction && $now < $this->armedUntil) {
            $this->armedAction = null;

            return true;
        }

        $this->armedAction = $action;
        $this->armedUntil = $now + self::CONFIRM_WINDOW_SECONDS;
        $this->statusBar->flash($warning, self::CONFIRM_WINDOW_SECONDS);

        return false;
    }

    private function disarmConfirmation(): void
    {
        if (null === $this->armedAction) {
            return;
        }

        $this->armedAction = null;
        $this->renderStatus();
    }

    /**
     * Escape closes, in this order, the settings panel, the completion panel, a picker and a question
     * batch; an approval still requires an explicit choice, so it is ignored there; it stops
     * a turn in flight; anywhere else (a free-text answer included) a second press clears the input.
     */
    private function handleEscape(): bool
    {
        if ($this->settings->isOpen()) {
            $this->settings->close();
        } elseif ($this->completion->isOpen()) {
            $this->completion->close();
        } elseif ($this->prompts->cancelCurrentIfCancellable()) {
            // a picker or a question is gone: so is the free-text answer it was waiting for
            $this->endCapture();
        } elseif ($this->prompts->isActive() && null === $this->capture) {
            // an approval or a question needs an explicit answer
        } elseif ($this->turnInFlight) {
            $this->stopTurn();
        } elseif ('' !== $this->layout->input->getText() && $this->confirmed('clear:esc', '⚠ Press esc again to clear')) {
            $this->clearDraft();
        }

        return true;
    }

    /**
     * Ctrl+L: wipes the visible conversation, the banner included. Nothing changes server-side.
     */
    private function handleClearScreen(): bool
    {
        $this->transcript->clear(keepWelcome: false);
        $this->tui->requestRender(force: true);

        return true;
    }

    /**
     * ↑/↓ walk the messages typed before. Only where they would otherwise do nothing: a single-line
     * (or empty) input with no panel or prompt open — the editor cannot tell us where its cursor is,
     * so a multi-line draft keeps its arrows for moving around in it.
     */
    private function recallFromHistory(bool $older): bool
    {
        $input = $this->layout->input;

        if ($this->settings->isOpen() || $this->prompts->isActive() || $this->completion->isOpen() || null !== $this->capture) {
            return false;
        }

        if (!$this->history->isBrowsing() && str_contains($input->getText(), "\n")) {
            return false;
        }

        $text = $older ? $this->history->previous($input->getText()) : $this->history->next();
        if (null === $text) {
            return false;
        }

        $this->placeInInput($text);

        return true;
    }

    /**
     * Puts a line from the past in the input, cursor at its end, without it counting as typing.
     */
    private function placeInInput(string $text): void
    {
        $input = $this->layout->input;

        $this->recalling = true;
        try {
            $input->setText($text);

            // the editor leaves the cursor at the start: put it where the user would continue typing
            for ($i = substr_count($text, "\n"); $i > 0; --$i) {
                $input->handleInput("\x1b[B");
            }
            $input->handleInput("\x05");
        } finally {
            $this->recalling = false;
        }
    }

    /**
     * Ctrl+R: a filterable list of what was typed before; the pick lands in the input, unsent.
     */
    private function openHistorySearch(): bool
    {
        if ($this->settings->isOpen() || $this->prompts->isActive() || $this->loginFlow->isActive() || null !== $this->capture) {
            return false;
        }

        $entries = $this->history->all();
        if ([] === $entries) {
            $this->statusBar->flash('no history yet');

            return true;
        }

        $this->completion->close();
        $this->prompts->open(new HistorySearchPrompt($entries, function (string $entry): void {
            $this->history->reset();
            $this->placeInInput($entry);
        }));

        return true;
    }

    private function onInputKey(string $data): bool
    {
        $filePanel = $this->completion->file->isOpen();
        $action = $this->completion->handleKey($data, $this->keybindings->getParser());
        if (null === $action) {
            return false;
        }

        if (CompletionAction::Consumed === $action) {
            return true;
        }

        if ($filePanel) {
            $line = $this->completion->file->fill($this->layout->input->getText());
            if (null !== $line) {
                $this->layout->input->setText($line);
                $this->completion->sync($line, null !== $this->capture);
            }

            return true;
        }

        $command = $this->completion->slash->selected();
        if (null === $command) {
            return true;
        }

        if (CompletionAction::Submit === $action) {
            $this->layout->input->setText('');
            $this->submitTyped('/'.$command->name);

            return true;
        }

        $line = '/'.$command->name.($command->takesArgument ? ' ' : '');
        $this->layout->input->setText($line);
        $this->completion->sync($line, null !== $this->capture);

        return true;
    }

    private function onInputChange(ChangeEvent $event): void
    {
        $this->disarmConfirmation();

        if ($this->recalling) {
            // a recalled `/help` is a line from the past, not a command being typed
            $this->completion->close();

            return;
        }

        $this->history->reset();
        $this->completion->sync($event->getValue(), null !== $this->capture);
    }

    private function onSubmit(SubmitEvent $event): void
    {
        if (null !== $this->capture) {
            if (!$event->isBlank()) {
                $then = $this->capture;
                $this->layout->input->setText('');
                $this->endCapture();
                $then($event->getValue());
            }

            return;
        }

        // a message typed while a turn runs is not refused: sendTurn() keeps it for the end of the turn
        if ($event->isBlank() || $this->prompts->isActive()) {
            return;
        }

        $message = $event->getValue();
        $this->layout->input->setText('');
        $this->submitTyped($message);
    }

    /**
     * Routes the next submitted line to $then rather than to the conversation (a server URL, a
     * free-text answer); a blank line keeps waiting.
     *
     * @param callable(string): void $then
     */
    private function captureNextLine(string $placeholder, callable $then): void
    {
        $this->capture = $then(...);
        $this->layout->input->setPlaceholder($placeholder);
        $this->layout->focusInput();
    }

    private function endCapture(): void
    {
        $this->capture = null;
        $this->layout->input->setPlaceholder(ChatLayout::DEFAULT_PLACEHOLDER);
    }

    private function cancelPrompts(): void
    {
        $this->prompts->cancelAll();
        $this->endCapture();
    }

    /**
     * What the user submitted, by Enter or from the completion panel: remembered for ↑, then sent.
     */
    private function submitTyped(string $line): void
    {
        $this->history->push($line);
        $this->submitLine($line);
    }

    /**
     * The single door a normal chat message goes through, whether typed and confirmed with Enter
     * or picked from the slash-command completion panel (acceptCompletion()) — both must resolve
     * a command name or start a turn identically.
     */
    private function submitLine(string $message): void
    {
        if (ShellPassthroughController::matches($message)) {
            if (!$this->shell->handle($message)) {
                $this->layout->input->setText($message);
            }

            return;
        }

        if ($this->slash->dispatch($message)) {
            return;
        }

        $this->sendTurn($message, $message);
    }

    /**
     * One message waits at most: what is typed next joins it, as it would in a single message.
     */
    private function queue(string $shown, string $prompt): void
    {
        $this->queued = null === $this->queued
            ? ['shown' => $shown, 'prompt' => $prompt]
            : ['shown' => $this->queued['shown']."\n\n".$shown, 'prompt' => $this->queued['prompt']."\n\n".$prompt];
        $this->statusBar->flash('queued: sent when this turn ends · esc stops the turn and hands it back', self::CONFIRM_WINDOW_SECONDS);
        $this->layout->input->setPlaceholder('1 message queued — it is sent when this turn ends (Esc stops the turn and hands it back)');
    }

    // back in the input, ahead of whatever is being typed
    private function unqueue(): void
    {
        if (null === $this->queued) {
            return;
        }

        $draft = $this->layout->input->getText();
        $this->layout->input->setText('' === $draft ? $this->queued['shown'] : $this->queued['shown']."\n\n".$draft);
        $this->queued = null;
        if (null === $this->capture) {
            $this->layout->input->setPlaceholder(ChatLayout::DEFAULT_PLACEHOLDER);
        }
    }

    private function sendQueued(): void
    {
        if (null === $this->queued || $this->turnInFlight || $this->prompts->isActive() || null === $this->session) {
            return;
        }

        $queued = $this->queued;
        $this->queued = null;
        $this->layout->input->setPlaceholder(ChatLayout::DEFAULT_PLACEHOLDER);
        $this->sendTurn($queued['shown'], $queued['prompt']);
    }

    /**
     * `/name args` of a saved command: the transcript shows what was typed and the prompt the model
     * will read, since a project's file is not the user's own words.
     */
    private function handleHooksCommand(string $argument): void
    {
        $hooks = $this->runtime->hooks;
        if (null === $hooks) {
            $this->transcript->addError('✗ Hooks are not available in this session.');

            return;
        }

        if ('approve' === $argument) {
            $this->transcript->addSystem(match (true) {
                null === $hooks->status()['project']['hash'] => '_Nothing to approve: `'.Hooks::PROJECT_FILE.'` is missing or not valid._',
                $hooks->approveProject((string) $this->shownHooksHash) => '_The hooks of `'.Hooks::PROJECT_FILE.'` are approved as shown. A change to the file asks again._',
                default => '_Not approved: read the hooks below as the file holds them now, then `/hooks approve`._',
            });
        } elseif ('revoke' === $argument) {
            $hooks->revokeProject();
            $this->transcript->addSystem('_The project\'s hooks no longer run._');
        } elseif ('' !== $argument) {
            $this->transcript->addError('✗ Usage: /hooks, /hooks approve or /hooks revoke.');

            return;
        }

        $status = $hooks->status();
        $list = static fn (array $list): string => implode("\n", array_map(static fn (Hook $hook): string => \sprintf(
            '- `%s`%s: `%s`',
            $hook->event->value,
            [] === $hook->tools ? '' : ' ('.TerminalText::sanitize(implode(', ', $hook->tools)).')',
            str_replace('`', "'", TerminalText::sanitize($hook->run)),
        ), $list));

        $lines = ['**Hooks**'.($status['runnable'] ? '' : ' — _no OS sandbox here: none can run, and a tool guarded by a `before_tool` hook is refused_')];
        $personal = $status['personal'];
        $lines[] = match (true) {
            null !== $personal['error'] => \sprintf('Yours (`%s`): ⚠ ignored, %s.', (string) $personal['path'], $personal['error']),
            [] === $personal['hooks'] => \sprintf('Yours (`%s`): none.', (string) $personal['path']),
            default => "Yours:\n".$list($personal['hooks']),
        };
        $project = $status['project'];
        $lines[] = match (true) {
            !$project['exists'] => 'This project (`'.Hooks::PROJECT_FILE.'`): none.',
            null !== $project['error'] => 'This project: ⚠ ignored, '.$project['error'].'.',
            default => \sprintf("This project — %s:\n%s", $project['approved'] ? 'approved, `/hooks revoke` turns them off' : '**not approved, they do not run**; read them, then `/hooks approve`', $list($project['hooks'])),
        };

        $this->shownHooksHash = $project['hash'];
        if ([] !== $project['held']) {
            $lines[] = "⚠ The project's file changed since you approved it. Its guards as you approved them still apply, until `/hooks approve` or `/hooks revoke`:\n".$list($project['held']);
        }

        $this->transcript->addSystem(implode("\n\n", $lines));
    }

    private function handleMcpCommand(string $argument): void
    {
        $servers = $this->runtime->servers;
        if (null === $servers) {
            $this->transcript->addError('✗ Local MCP servers are not offered in this session (read-only).');

            return;
        }

        if ('approve' === $argument) {
            $this->transcript->addSystem(match (true) {
                null === $servers->status()['project']['hash'] => '_Nothing to approve: `'.Servers::PROJECT_FILE.'` is missing or not valid._',
                $servers->approveProject((string) $this->shownServersHash) => '_The servers of `'.Servers::PROJECT_FILE.'` are approved as shown. They start with ada: quit and come back to use them._',
                default => '_Not approved: read the servers below as the file holds them now, then `/mcp approve`._',
            });
        } elseif ('revoke' === $argument) {
            $servers->revokeProject();
            $this->transcript->addSystem('_The project\'s servers will not be started any more. Those already running stop with ada._');
        } elseif (str_starts_with($argument, 'restart ')) {
            $name = trim(substr($argument, 8));
            $error = $servers->restart($name);
            $this->transcript->addSystem(null === $error ? '_Started again._' : '_✗ '.TerminalText::sanitize($error).'_');
        } elseif ('' !== $argument) {
            $this->transcript->addError('✗ Usage: /mcp, /mcp approve, /mcp revoke or /mcp restart <name>.');

            return;
        }

        $status = $servers->status();
        $lines = ['**Local MCP servers**'.($status['available'] ? '' : ' — _no OS sandbox here: none is started_')];
        foreach ($status['servers'] as $server) {
            $lines[] = \sprintf(
                '- `%s` (%s) — %s%s — `%s`',
                $server['name'],
                ServerConfig::PROJECT === $server['source'] ? 'project' : 'yours',
                null !== $server['error'] ? '✗ '.TerminalText::sanitize($server['error']) : ($server['running'] ? 'running' : 'stopped'),
                null !== $server['error'] ? '' : \sprintf(', %d tool%s%s', $server['tools'], 1 === $server['tools'] ? '' : 's', $server['skipped'] > 0 ? \sprintf(' (%d left out)', $server['skipped']) : ''),
                str_replace('`', "'", TerminalText::sanitize($server['command'])),
            );
        }
        if ([] === $status['servers']) {
            $lines[] = \sprintf('None is loaded. Declare yours in `%s`.', (string) $status['personal']['path']);
        }
        if (null !== $status['personal']['error']) {
            $lines[] = \sprintf('⚠ `%s` is ignored: %s.', (string) $status['personal']['path'], $status['personal']['error']);
        }

        $project = $status['project'];
        $this->shownServersHash = $project['hash'];
        if ($project['exists']) {
            $lines[] = match (true) {
                null !== $project['error'] => '⚠ `'.Servers::PROJECT_FILE.'` is ignored: '.$project['error'].'.',
                $project['approved'] => 'The project\'s file is approved; `/mcp revoke` withdraws it.',
                default => "**The project's servers are not approved and not started.** Read what they run, then `/mcp approve`:\n".implode("\n", array_map(
                    static fn (ServerConfig $config): string => \sprintf('- `%s`: `%s`', $config->name, str_replace('`', "'", TerminalText::sanitize($config->describe()))),
                    $project['servers'],
                )),
            };
        }

        $this->transcript->addSystem(implode("\n", $lines));
    }

    private function handleInitCommand(string $argument): void
    {
        $this->sendTurn('/init'.('' === $argument ? '' : ' '.$argument), self::INIT_PROMPT.('' === $argument ? '' : "\n\nThe user adds: ".$argument));
    }

    private function handleRememberCommand(string $argument): void
    {
        if ($this->runtime->registry->isReadOnlyMode()) {
            $this->transcript->addError('✗ This session is read-only: nothing was added.');

            return;
        }

        try {
            $file = ProjectMemory::remember($this->runtime->pathGuard, $argument);
        } catch (PathRefusedException|ToolCallException $e) {
            $this->transcript->addError('✗ '.$e->getMessage());

            return;
        }

        $this->transcript->addSystem(\sprintf('Added to `%s`. Conversations started here from now on read it; this one already knows.', $file));
    }

    private function runCustomCommand(CustomCommand $command, string $argument): void
    {
        $shown = '/'.$command->name.('' === $argument ? '' : ' '.$argument);
        $prompt = $command->expand($argument);
        $fence = str_repeat('`', max(3, 1 + (preg_match_all('/`+/', $prompt, $runs) ? max(array_map('strlen', $runs[0])) : 0)));

        $this->sendTurn($shown, $prompt, \sprintf(
            "_`/%s` is a %s command; ada receives:_\n\n%s\n%s\n%s",
            $command->name,
            $command->source,
            $fence,
            TerminalText::sanitize($prompt),
            $fence,
        ));
    }

    /**
     * Sends one message, however it came to be: `$shown` is what the transcript and the draft keep,
     * `$prompt` what the model reads, `$preview` an optional system block shown just after `$shown`.
     */
    private function sendTurn(string $shown, string $prompt, ?string $preview = null): void
    {
        $message = $prompt;

        if (null === $this->session) {
            $this->transcript->addError('✗ Message not sent: this device is not connected.');
            // hand the draft back rather than making the refusal cost the message just typed
            $this->layout->input->setText($shown);

            return;
        }

        if ($this->compacting) {
            $this->transcript->addError('✗ Message not sent: the conversation is being compacted. Wait a moment.');
            $this->layout->input->setText($shown);

            return;
        }

        if ($this->turnInFlight) {
            $this->queue($shown, $prompt);

            return;
        }

        $files = $this->attachments->all();
        if ([] !== $files) {
            $refusal = $this->attachmentRefusal();
            if (null !== $refusal) {
                $this->transcript->addError('✗ Message not sent: '.$refusal);
                $this->layout->input->setText($shown);

                return;
            }
        }

        $this->transcript->addUser($shown);
        if (null !== $preview) {
            $this->transcript->addSystem($preview);
        }
        $this->transcript->clearStream();
        $note = $this->changes->startTurn();
        $this->runtime->snapshots->beginGroup();

        // what the person ran with `!` leaves the machine with the message: not towards a tier the
        // setting keeps the local tools away from
        if ($this->shell->hasNote() && $this->currentTierIsPublic && $this->runtime->settings->blockToolsOnPublicTier()) {
            $this->shell->forget();
            $this->transcript->addSystem('_The output of your `!` commands was not sent: the selected tier is not private._');
        }
        $mentions = FileMentions::note(FileMentions::resolve($message, $this->runtime->pathGuard));
        $notes = array_filter([$this->runtime->planMode->isActive() ? self::PLAN_MODE_NOTE : null, $note, $mentions, $this->shell->takeNote()]);

        // the notes ride in the message the model reads; the transcript above shows what was typed
        $outgoing = implode("\n\n", [...$notes, $message]);

        $this->statusBar->startActivity('Generating…');
        $this->turnInFlight = true;
        $this->turnFailed = false;
        $this->turnStartedAt = $this->clock->now();
        $this->reportProgramStatus();

        try {
            if ($this->conversationStarted) {
                $this->session->sendMessage($outgoing, $this->effectiveTierName(), $this->pendingReasoning, $files);
            } else {
                $conversation = $this->session->startConversation($outgoing, $this->effectiveTierName(), $this->pendingReasoning, $files);
                $this->conversationStarted = true;
                $this->currentTierIsPublic = $conversation->isPublic();
                // fixed for the conversation: a default changed in /config applies to the next one
                $this->pendingTierName ??= $conversation->model ?? $this->runtime->settings->defaultTier();
                $this->renderBanner();
            }
            $this->attachments->clear();
            $this->renderAttachments();
        } catch (SessionRevokedException $e) {
            $this->turnInFlight = false;
            $this->statusBar->stopActivity();
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->turnInFlight = false;
            $this->statusBar->stopActivity();
            $this->transcript->addError('✗ Error sending your message: '.TerminalText::sanitize($e->getMessage()));
            // the files and the text stay as they were, so a failure costs a retry, not a rewrite
            $this->layout->input->setText($shown);
        }

        $this->renderStatus();
    }

    /**
     * `--attach`: the files go with the first message; a refused one is reported and the others still wait.
     *
     * @param list<string> $paths
     */
    public function requestAttachments(array $paths): void
    {
        foreach ($paths as $path) {
            $this->attachFile($path);
        }
    }

    private function handleAttachCommand(string $argument): void
    {
        if ('clear' === $argument) {
            $this->attachments->clear();
            $this->renderAttachments();
            $this->transcript->addSystem('_No file waits for your next message._');

            return;
        }

        if ('' === $argument) {
            $this->transcript->addSystem($this->attachments->isEmpty()
                ? '_Usage: `/attach <path>` sends a file with your next message; `/attach clear` drops the waiting files._'
                : '_Waiting for your next message: '.implode(', ', array_map(static fn (Attachment $a): string => '`'.$a->name.'`', $this->attachments->all())).'_');

            return;
        }

        $this->attachFile($argument);
    }

    private function attachFile(string $path): void
    {
        $this->attachments->useLimits($this->uploadLimits());

        try {
            $attachment = $this->attachments->add($path);
        } catch (AttachmentRefusedException $e) {
            $this->transcript->addError('✗ '.TerminalText::sanitize($e->getMessage()));

            return;
        }

        $this->renderAttachments();
        $this->transcript->addSystem(\sprintf('_`%s` will go with your next message._', $attachment->name));
    }

    // what the server announces, once per connection; a server that cannot say gets its own defaults
    private function uploadLimits(): UploadLimits
    {
        if (null === $this->session) {
            return UploadLimits::defaults();
        }

        try {
            return $this->uploadLimits ??= $this->session->me()->uploadLimits();
        } catch (\Throwable) {
            return UploadLimits::defaults();
        }
    }

    private function renderAttachments(): void
    {
        $this->layout->setAttachments(array_map(static fn (Attachment $a): string => $a->name, $this->attachments->all()));
    }

    // a file leaves the machine: towards a tier the setting keeps local content away from, it stays
    private function attachmentRefusal(): ?string
    {
        $tier = $this->attachmentTier();
        $public = $tier?->isPublic() ?? $this->currentTierIsPublic;

        if ($public && $this->runtime->settings->blockToolsOnPublicTier()) {
            return 'the selected tier is not private, so your files stay here. Pick a private tier or run `/attach clear`.';
        }

        try {
            $this->attachments->assertSendable(null === $tier || $tier->vision);
        } catch (AttachmentRefusedException $e) {
            return TerminalText::sanitize($e->getMessage());
        }

        if ($public) {
            $this->transcript->addSystem('_Your files go to a tier that is not private._');
        }

        return null;
    }

    private function attachmentTier(): ?Tier
    {
        try {
            $tiers = $this->session?->tiers() ?? [];
        } catch (\Throwable) {
            return null;
        }

        // a name the server no longer offers falls back to its default, as the server does
        $name = $this->effectiveTierName();
        $default = null;
        foreach ($tiers as $tier) {
            if ($tier->name === $name) {
                return $tier;
            }
            if ($tier->isDefault) {
                $default = $tier;
            }
        }

        return $default;
    }

    private function togglePlanMode(): void
    {
        $mode = $this->runtime->planMode;
        if ($mode->isActive()) {
            $mode->leave();
            $this->transcript->addSystem('_Plan mode off._');
        } else {
            $mode->enter();
            $this->transcript->addSystem('_Plan mode on: ada explores and proposes a plan before editing._');
        }
        $this->renderStatus();
    }

    private function handleShiftTab(): bool
    {
        // in front of a prompt, a login or the settings the key keeps its own meaning
        if ($this->settings->isOpen() || $this->prompts->isActive() || $this->loginFlow->isActive()) {
            return false;
        }
        $this->togglePlanMode();

        return true;
    }

    private function handleToggleSubtask(): bool
    {
        if ($this->settings->isOpen() || $this->prompts->isActive() || $this->loginFlow->isActive()) {
            return false;
        }

        if (!$this->transcript->toggleSubtask()) {
            return false;
        }
        $this->tui->requestRender();

        return true;
    }

    private function handleNewCommand(): void
    {
        $this->resetConversationState();
        $this->transcript->addSystem('_Started a new conversation._');
        $this->renderStatus();
    }

    private function handleClearCommand(): void
    {
        $this->transcript->clear(keepWelcome: false);
    }

    private function handleLoginCommand(string $argument): void
    {
        if ('' === $argument && null !== $this->unreachable) {
            $this->connectAtStartup($this->unreachable);

            return;
        }

        $server = '' !== $argument ? $argument : $this->server;
        $this->unreachable = null;

        $this->session?->close();
        $this->session = null;
        $this->deviceSlug = null;
        $this->gauge->forgetCeiling();
        $this->resetConversationState();
        $this->renderStatus();

        $this->beginLogin($server);
    }

    private function handleLogoutCommand(): void
    {
        if (null === $this->session) {
            $this->transcript->addError('✗ Not connected — nothing to log out of.');

            return;
        }

        try {
            $this->session->endSession();
        } catch (\Throwable) {
            // the local file is cleared regardless: the token's real protection is server-side
            // revocability, but the CLI must not leave stale local state behind either way
        }

        $this->session->close();
        $this->session = null;
        $this->deviceSlug = null;
        $this->gauge->forgetCeiling();
        $this->resetConversationState();
        $this->credentialStore->clear();

        $this->transcript->addSystem('_Logged out._');
        $this->renderStatus();
    }

    /**
     * `/status`: connected or not, who the server says we are, the tier, the workspace, the tools
     * announced, the conversation. Works disconnected too — it then says what it can.
     */
    private function showStatus(): void
    {
        $me = null;
        $problem = null;

        if (null !== $this->session) {
            try {
                $me = $this->session->me();
            } catch (SessionRevokedException $e) {
                $this->handleSessionRevoked($e);

                return;
            } catch (\Throwable $e) {
                $problem = TerminalText::sanitize($e->getMessage());
            }
        }

        $this->transcript->addSystem((new StatusReport(
            $this->runtime->workspace->base,
            $this->runtime->registry->isReadOnlyMode(),
            array_map(static fn (LocalToolInterface $tool): string => $tool->name(), $this->runtime->registry->all()),
            $this->tierDisplayName(),
            $this->currentTierIsPublic,
            $this->turnInFlight,
            null !== $this->session ? $this->server : null,
            $this->deviceSlug,
            $me,
            $problem,
            $this->session?->currentConversation(),
            $this->gauge->used(),
            $this->gauge->ceiling(),
            availableUpdate: $this->availableUpdate,
            sharedWithWeb: $this->session?->isSharedWithWeb() ?? false,
        ))->toMarkdown());
    }

    private function showDoctor(): void
    {
        $this->transcript->addSystem($this->doctor->report()->toMarkdown());
    }

    private function showHelp(): void
    {
        $this->customCommands->reload();
        $markdown = SlashCommandName::helpMarkdown();

        $custom = $this->customCommands->all();
        if ([] !== $custom) {
            $lines = array_map(static fn (CustomCommand $command): string => \sprintf(
                '- `/%s`%s _(%s)_',
                $command->name,
                null === $command->description ? '' : ' — '.TerminalText::sanitize($command->description),
                $command->source,
            ), $custom);
            $markdown .= "\n\n**Custom commands**\n\n".implode("\n", $lines);
        }

        $this->transcript->addSystem($markdown);
    }

    private function showUnknownCommand(string $name): void
    {
        $this->transcript->addSystem('_Unknown command: /'.$name.'_');
    }

    private function continueLatestConversation(): void
    {
        \assert(null !== $this->session);

        try {
            $conversation = $this->session->resumeLatestConversation();
        } catch (\Throwable $e) {
            $this->transcript->addSystem('_Could not continue the last conversation: '.$e->getMessage().'_');

            return;
        }

        if (null === $conversation) {
            $this->transcript->addSystem('_No previous conversation in this folder — starting a new one. `/resume` lists the ones of this device._');

            return;
        }

        $this->loadConversation($conversation);
    }

    /**
     * Opens `$uuid`, replacing what is on screen — but only once the server has answered: a failed
     * open leaves the current conversation as it was.
     */
    private function resumeConversation(string $uuid): void
    {
        \assert(null !== $this->session);

        try {
            $conversation = $this->session->resumeConversation($uuid);
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->transcript->addSystem('_Could not resume conversation "'.TerminalText::sanitize($uuid).'": '.$e->getMessage().'_');

            return;
        }

        $this->resetConversationState();
        $this->loadConversation($conversation);
    }

    /**
     * `/share` and `/unshare`: a terminal conversation is in no page of the web app until its owner
     * says so here, and leaves it the same way.
     */
    private function handleShareCommand(): void
    {
        $this->shareWithWeb(true);
    }

    private function handleUnshareCommand(): void
    {
        $this->shareWithWeb(false);
    }

    private function shareWithWeb(bool $visible): void
    {
        if (null === $this->session || !$this->conversationStarted) {
            $this->transcript->addSystem('_No conversation to share yet._');

            return;
        }

        try {
            $shared = $this->session->shareWithWeb($visible);
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->transcript->addError(\sprintf('✗ Could not %s this conversation: %s', $visible ? 'share' : 'take back', TerminalText::sanitize($e->getMessage())));

            return;
        }

        $this->transcript->addSystem($shared
            ? '_Shared: the web app now lists this conversation and reads it, without writing to it. `/unshare` takes it back._'
            : '_Not shared: the web app neither lists nor reads this conversation._');
    }

    /**
     * `/compact`: the older messages are folded into the conversation's summary, to free room in the
     * context. Refused while a turn or a prompt is in progress — the fold rewrites what the model reads.
     */
    private function handleCompactCommand(): void
    {
        if ($this->turnInFlight || $this->compacting || $this->prompts->isActive() || $this->loginFlow->isActive()) {
            $this->transcript->addError('✗ Cannot compact while a prompt, a turn or another compaction is in progress.');

            return;
        }
        if (null === $this->session || !$this->conversationStarted) {
            $this->transcript->addSystem('_Nothing to compact yet._');

            return;
        }
        // set first: the outcome comes through the next tick, but a session may answer at once
        $this->compacting = true;
        $this->statusBar->startActivity('Compacting…');

        try {
            $this->session->compact();
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);
        } catch (\Throwable $e) {
            $this->compacting = false;
            $this->statusBar->stopActivity();
            $this->transcript->addError('✗ Could not compact: '.TerminalText::sanitize($e->getMessage()));
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onCompactDone(array $event): void
    {
        $this->compacting = false;
        $this->statusBar->stopActivity();

        $folded = (int) ($event['folded'] ?? 0);
        if ($folded > 0) {
            $this->gauge->clear();
            $this->transcript->addSystem(\sprintf('_Conversation compacted (%d %s folded)._', $folded, 1 === $folded ? 'message' : 'messages'));
        } else {
            $this->transcript->addSystem('_Nothing to compact: the conversation is short enough._');
        }
        $this->renderStatus();
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onCompactFailed(array $event): void
    {
        $this->compacting = false;
        $this->statusBar->stopActivity();
        $this->transcript->addError('✗ Could not compact: '.TerminalText::sanitize((string) ($event['message'] ?? 'unknown error')));
        $this->renderStatus();
    }

    /**
     * `/resume [uuid]`: with a uuid, opens it; without, lists this device's recent conversations to
     * pick from. Refused while a turn or a prompt is in progress, like `/config`.
     */
    private function handleResumeCommand(string $argument): void
    {
        if (null === $this->session) {
            $this->transcript->addError('✗ Cannot resume a conversation: this device is not connected.');

            return;
        }

        if ($this->isBusy()) {
            $this->transcript->addError('✗ Cannot resume a conversation while a prompt or a turn is in progress.');

            return;
        }

        if ('' !== $argument) {
            $this->resumeConversation($argument);

            return;
        }

        try {
            $conversations = $this->session->recentConversations();
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->statusBar->flash('could not load conversations: '.TerminalText::sanitize($e->getMessage()));

            return;
        }

        if ([] === $conversations) {
            $this->transcript->addSystem('_No conversation on this device yet._');

            return;
        }

        $now = $this->clock->now();
        $here = $this->session->workspaceKey();
        // this folder's first: they are the ones a tool call can go on with
        usort($conversations, static fn (ConversationSummary $a, ConversationSummary $b): int => ($b->workspace === $here) <=> ($a->workspace === $here));
        $items = array_map(
            static fn (ConversationSummary $conversation): array => [
                'value' => $conversation->uuid,
                'label' => TerminalText::sanitize($conversation->title ?? 'Untitled conversation'),
                'description' => implode(' · ', array_filter([
                    null === $conversation->model ? null : TerminalText::sanitize($conversation->model),
                    Display::ago($conversation->lastActivityAt, $now),
                    null !== $conversation->workspace && null !== $here && $conversation->workspace !== $here ? 'another folder' : null,
                    $conversation->webVisible ? 'shared with the web app' : null,
                ])),
            ],
            $conversations,
        );

        $this->completion->close();
        $this->prompts->open(new PickerPrompt('Resume a conversation', $items, fn (string $uuid) => $this->resumeConversation($uuid)));
    }

    /**
     * The shared cleanup for every path that closes the current session against its will: a 401
     * caught anywhere a network call reaches the server. Clears the local credentials — a revoked
     * or expired token is never worth keeping around — and leaves the screen disconnected: the
     * auth notice invites `/login` rather than hijacking the input with a device flow the user
     * did not ask for.
     */
    private function isBusy(): bool
    {
        return $this->turnInFlight || $this->prompts->isActive() || $this->loginFlow->isActive();
    }

    private function handleSessionRevoked(SessionRevokedException $e): void
    {
        $this->session?->close();
        $this->session = null;
        $this->deviceSlug = null;
        $this->turnInFlight = false;
        $this->statusBar->stopActivity();
        $this->cancelPrompts();
        $this->resetConversationState();
        if (null !== $this->token) {
            $this->credentialStore->clearIfToken($this->token);
        }

        $this->transcript->addSystem('_'.$e->getMessage().'_');
        $this->renderStatus();
        $this->layout->focusInput();
    }

    /**
     * The single "start over" reset: every caller — a fresh /new, a (re)connect via /login, a
     * /logout, or a server-revoked session — wants the screen to look exactly as if the tool had
     * just been launched, not just the server-side conversation state reset. Without clearing the
     * transcript here too, /login and /logout used to leave the previous conversation's messages
     * on screen underneath the new "Logged out." / device-code notice.
     */
    private function resetConversationState(bool $keepQuestion = false): void
    {
        if (!$keepQuestion) {
            $this->questions->forget();
            $this->plans->forget();
            $this->runtime->planMode->leave();
            // /new, /login or /logout while a turn runs: nobody reads it any more, and the screen must not wait for it
            if ($this->turnInFlight) {
                try {
                    $this->session?->stopStreaming();
                } catch (\Throwable) {
                }
                $this->turnInFlight = false;
                $this->statusBar->stopActivity();
            }
            $this->unqueue();
        }
        $this->transcript->clear(keepWelcome: true);
        $this->layout->setTodos([]);
        $this->conversationStarted = false;
        $this->pendingTierName = null;
        $this->pendingReasoning = null;
        $this->currentTierIsPublic = false;
        $this->currentStreamId = null;
        $this->serverToolKey = null;
        $this->changes->forgetConversation();
        $this->shell->forget();
        $this->gauge->clear();
        $this->compacting = false;
        $this->renderBanner();
    }

    /**
     * The tier for the next message: a `/model` pick always wins, over the whole conversation's
     * lifetime it is reset to null by resetConversationState() (a fresh /new, /login, /logout);
     * `Settings::defaultTier()` (set from `/config`, see Config\Settings) fills in for
     * every conversation after that until the process ends, and null falls through to the server's
     * own default tier — exactly as if the CLI had passed no `tier` at all.
     */
    private function tierDisplayName(): string
    {
        return $this->effectiveTierName() ?? 'default';
    }

    private function effectiveTierName(): ?string
    {
        return $this->pendingTierName ?? $this->runtime->settings->defaultTier();
    }

    private function openTierPicker(string $argument = ''): void
    {
        if (null === $this->session) {
            $this->transcript->addError('✗ Cannot pick a tier: this device is not connected.');

            return;
        }

        try {
            $tiers = $this->session->tiers();
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->statusBar->flash('could not load tiers: '.TerminalText::sanitize($e->getMessage()));

            return;
        }

        // `/model fast`: no picker for a name already known
        if ('' !== $argument) {
            $tier = array_find($tiers, static fn (Tier $tier): bool => $tier->name === $argument);
            if (null === $tier) {
                $this->transcript->addError(\sprintf('✗ No tier named "%s". Available: %s.', TerminalText::sanitize($argument), implode(', ', array_map(static fn (Tier $tier): string => TerminalText::sanitize($tier->name), $tiers))));

                return;
            }

            $this->onTierPicked($tier, null);
            $this->statusBar->flash('tier: '.TerminalText::sanitize($tier->name));

            return;
        }

        $this->prompts->open(new TierPrompt($tiers, $this->onTierPicked(...)));
    }

    private function onTierPicked(Tier $tier, ?ReasoningMode $mode): void
    {
        $this->pendingTierName = $tier->name;
        $this->pendingReasoning = $mode?->name;
        $this->currentTierIsPublic = $tier->isPublic();
        $this->renderBanner();
        $this->renderStatus();
    }

    /**
     * @return list<Tier>|null
     */
    private function loadTiersQuietly(): ?array
    {
        if (null === $this->session) {
            return null;
        }

        try {
            return $this->session->tiers();
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * Refused while a turn, an approval/question prompt, or a login flow is in progress — an
     * approval could never render while the chat view (and the prompt inside it) is hidden.
     */
    private function openSettings(): void
    {
        if ($this->isBusy()) {
            $this->transcript->addError('✗ Cannot open settings while a prompt or a turn is in progress.');

            return;
        }

        $this->completion->close();
        $this->settings->open($this->loadTiersQuietly());
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onServerEvent(array $event): void
    {
        match ($event['type'] ?? null) {
            'assistant_start' => $this->onAssistantStart($event),
            'assistant_update' => $this->onAssistantUpdate($event, isFinal: false),
            'assistant_final' => $this->onAssistantUpdate($event, isFinal: true),
            'assistant_removed' => $this->onAssistantRemoved($event),
            'error' => $this->onError($event),
            'approval_request' => $this->onApprovalRequest($event),
            'approval_removed' => $this->onApprovalRemoved($event),
            'cli.question' => $this->questions->onQuestion($event),
            'cli.plan' => $this->plans->onPlan($event),
            'cli.todo' => $this->layout->setTodos(\is_array($event['tasks'] ?? null) ? array_values($event['tasks']) : []),
            'cli.compacted' => $this->onCompactDone($event),
            'cli.compact_failed' => $this->onCompactFailed($event),
            'conversation_compacted' => $this->onCompacted($event),
            'turn_complete' => $this->onTurnComplete(),
            'cli.connection_lost' => $this->onConnectionLost(),
            'cli.reconnecting' => $this->onReconnecting($event),
            'cli.reconnected' => $this->onReconnected(),
            'cli.turn_stalled' => $this->onTurnStalled($event),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onAssistantStart(array $event): void
    {
        $this->adoptNextStream = false;
        $this->currentStreamId = isset($event['stream_id']) ? (string) $event['stream_id'] : null;
        $this->transcript->setStream((string) ($event['content'] ?? ''));
        $this->applyToolLabel($event);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onAssistantUpdate(array $event, bool $isFinal): void
    {
        if (($event['stream_id'] ?? null) !== $this->currentStreamId) {
            if (!$this->adoptNextStream || !isset($event['stream_id'])) {
                return;
            }

            $this->adoptNextStream = false;
            $this->currentStreamId = (string) $event['stream_id'];
        }

        $this->transcript->setStream((string) ($event['content'] ?? ''));
        $this->applyToolLabel($event);

        if ($isFinal) {
            $this->finishServerTool();
            $this->transcript->commitStream();
            $this->currentStreamId = null;
            if ($this->gauge->readFinalUsage($event)) {
                $this->renderStatus();
            }
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onAssistantRemoved(array $event): void
    {
        if (($event['stream_id'] ?? null) === $this->currentStreamId) {
            $this->transcript->clearStream();
            $this->currentStreamId = null;
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function applyToolLabel(array $event): void
    {
        $tool = $event['tool'] ?? null;
        $this->statusBar->relabelActivity(\is_array($tool) && isset($tool['label']) ? \sprintf('Using %s…', TerminalText::sanitize((string) $tool['label'])) : 'Generating…');
        $this->trackServerTool(\is_array($tool) ? $tool : null);
    }

    /**
     * A tool the server runs gets a line while it runs, and a ✓ when the event stops naming it.
     * A device tool (`device_<slug>_<tool>`) gets none from the server: the local call itself
     * reports a richer one (the path or the command, the outcome).
     *
     * @param array<string, mixed>|null $tool
     */
    private function trackServerTool(?array $tool): void
    {
        $name = isset($tool['name']) ? (string) $tool['name'] : null;
        if (null !== $name && str_starts_with($name, 'device_')) {
            $name = null;
        }

        if ($name === $this->serverToolKey) {
            return;
        }

        $this->finishServerTool();
        if (null !== $name) {
            $this->transcript->beginTool($name, (string) ($tool['label'] ?? $name), null);
            $this->serverToolKey = $name;
        }
    }

    private function finishServerTool(): void
    {
        $this->transcript->closeSubtask();

        if (null !== $this->serverToolKey) {
            $this->transcript->finishTool($this->serverToolKey, null, false);
            $this->serverToolKey = null;
        }
    }

    private function onToolCall(ToolCallReport $report): void
    {
        // a delegated sub-task's reads fold into its one line; it never reaches the tool lines or the change recap
        if ($report->inSubtask) {
            $this->transcript->subtaskCall($report);
            if (ToolCallPhase::Progress !== $report->phase) {
                $this->tui->requestRender();
                $this->tui->processRender();
            }

            return;
        }

        if (ToolCallPhase::Started === $report->phase) {
            $this->transcript->beginTool($report->toolName, $report->toolName, $report->target);

            // The one write outside a tick: the call that follows (a shell command, a big file read)
            // blocks this very loop until it returns, so the line is painted now or not before the
            // result is known.
            $this->tui->requestRender();
            $this->tui->processRender();

            return;
        }

        if (ToolCallPhase::Progress === $report->phase) {
            $this->transcript->progressTool($report->toolName, $report->output);

            // same exception as Started, at most every PROGRESS_PAINT_INTERVAL: the command still
            // blocks this loop, so a tick will not paint what it has printed since
            $now = $this->clock->now();
            if (null === $this->lastProgressPaintAt || $now - $this->lastProgressPaintAt >= self::PROGRESS_PAINT_INTERVAL) {
                $this->lastProgressPaintAt = $now;
                $this->tui->requestRender();
                $this->tui->processRender();
            }

            return;
        }

        $this->transcript->finishTool($report->toolName, $report->summary, $report->isError, $report->durationMs);

        $this->changes->record($report);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onError(array $event): void
    {
        $this->finishServerTool();
        $this->transcript->addError('✗ '.(string) ($event['message'] ?? 'unknown error'));

        if (!$this->prompts->isActive()) {
            $this->notifyTurnFinished(false);
            $this->statusBar->stopActivity();
            $this->turnInFlight = false;
            $this->turnFailed = true;
            $this->changes->recap();
            $this->questions->showHeld();
            $this->plans->showHeld();
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onApprovalRequest(array $event): void
    {
        $this->approvals->handle(PendingApproval::fromArray($event));
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onApprovalRemoved(array $event): void
    {
        $this->prompts->removeApproval((int) ($event['id'] ?? 0));
    }

    private function onTurnComplete(): void
    {
        // an open prompt has already notified
        if (!$this->prompts->isActive()) {
            $this->notifyTurnFinished(true);
        }
        $this->turnInFlight = false;
        $this->adoptNextStream = false;
        $this->finishServerTool();
        $this->changes->recap();
        $this->questions->showHeld();
        $this->plans->showHeld();

        // The server can send turn_complete while an approval or a question is still unanswered (a
        // tool-only turn ends the round-trip the model sees, independently of whether a human has
        // acted on the prompt yet). The activity indicator stays off and the focus untouched until the
        // PromptController closes the prompt.
        if (!$this->prompts->isActive()) {
            $this->statusBar->stopActivity();
            $this->renderStatus();
            try {
                $this->runtime->hooks?->turnEnded();
            } catch (\Throwable) {
                // a hook never changes how a turn ends
            }
            // a turn that failed keeps the message: it may be the answer to what went wrong
            $this->turnFailed ? $this->unqueue() : $this->sendQueued();
        }
    }

    private function onConnectionLost(): void
    {
        $this->transcript->addError('✗ Connection to the server lost — reconnecting…');
        $this->statusBar->flash('connection lost — reconnecting…');
    }

    /**
     * @param array<string, mixed> $event
     */
    private function onReconnecting(array $event): void
    {
        $this->statusBar->flash(\sprintf('reconnecting (attempt %d, next in %ds)', (int) ($event['attempt'] ?? 1), (int) ceil((float) ($event['delay'] ?? 0))));
    }

    /**
     * The turn has been silent for a while. The server may simply have finished without us hearing
     * (the end of the turn went down with a dropped stream): ask it. If it is still waiting for an
     * answer, say so and leave the choice — Esc stops the turn, /new starts over.
     *
     * @param array<string, mixed> $event
     */
    private function onTurnStalled(array $event): void
    {
        // an approval or a question is waiting for the user: the silence is theirs
        if (null === $this->session || !$this->turnInFlight || $this->prompts->isActive()) {
            return;
        }

        $seconds = (int) ($event['seconds'] ?? 0);

        try {
            $conversation = $this->session->refreshConversation();
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->transcript->addError(\sprintf('✗ No response from the server for %d s, and it could not be reached: %s', $seconds, TerminalText::sanitize($e->getMessage())));

            return;
        }

        if (!$conversation->awaitingReply) {
            $this->reloadConversation($conversation);
            $this->onTurnComplete();

            return;
        }

        $this->transcript->addError(\sprintf('✗ No response from the server for %d s. Press Esc to stop the turn, or /new to start over.', $seconds));
        $this->notifier->turnStalled();
    }

    private function notifyTurnFinished(bool $ok): void
    {
        // an event replayed after the turn ended must not notify twice
        if ($this->turnInFlight) {
            $this->notifier->turnFinished($this->clock->now() - $this->turnStartedAt, $ok);
        }
    }

    /**
     * The stream is back, but whatever it carried meanwhile is gone: read the conversation again.
     */
    private function onReconnected(): void
    {
        $this->statusBar->refresh();

        if (null === $this->session || null === $this->session->currentConversation()) {
            $this->transcript->addSystem('_Reconnected._');

            return;
        }

        try {
            $conversation = $this->session->refreshConversation();
        } catch (SessionRevokedException $e) {
            $this->handleSessionRevoked($e);

            return;
        } catch (\Throwable $e) {
            $this->transcript->addSystem('_Reconnected, but the conversation could not be reloaded: '.$e->getMessage().'_');

            return;
        }

        $this->reloadConversation($conversation);
        $this->transcript->addSystem('_Reconnected — conversation reloaded._');
    }

    /**
     * Replaces the screen with the server's copy of the open conversation, without losing what is
     * only this screen's: the tier picked with /model. A turn still running continues from here.
     */
    private function reloadConversation(ConversationSnapshot $conversation): void
    {
        $tier = $this->pendingTierName;
        $reasoning = $this->pendingReasoning;
        // the session keeps what was asked: only the prompt on screen goes
        $questions = $this->session?->pendingQuestion();

        // pending approvals come back from the snapshot, the ones on screen go
        $this->cancelPrompts();
        $this->layout->focusInput();
        $this->resetConversationState(keepQuestion: true);
        $this->pendingTierName = $tier;
        $this->pendingReasoning = $reasoning;
        $this->loadConversation($conversation);

        $this->turnInFlight = $conversation->awaitingReply;
        $this->adoptNextStream = $conversation->awaitingReply;
        if (null !== $questions) {
            $this->questions->show($questions);
        }
        $this->layout->setTodos($this->session?->todos() ?? []);

        if (!$this->turnInFlight) {
            $this->statusBar->stopActivity();
        } elseif (!$this->prompts->isActive()) {
            $this->statusBar->startActivity('Generating…');
        }
    }

    private function onPromptOpened(): void
    {
        $this->completion->close();
        $this->statusBar->stopActivity();
        $this->reportProgramStatus();
    }

    private function onPromptClosed(): void
    {
        if ($this->turnInFlight) {
            $this->statusBar->startActivity('Generating…');
        }
        $this->reportProgramStatus();
    }

    /**
     * Derived from the screen rather than raised at each place a turn can end: a turn ends in a
     * dozen ways, and a state forgotten in one of them would stay on the terminal for good.
     */
    private function reportProgramStatus(): void
    {
        $this->programStatus->report($this->turnInFlight, $this->prompts->blockedOn(), $this->turnFailed);
    }

    private function renderBanner(): void
    {
        $this->layout->setPublicTierWarning($this->currentTierIsPublic, $this->runtime->settings->blockToolsOnPublicTier());
    }

    /**
     * The server folded the older messages into the conversation's summary: how big the context is
     * now is unknown until the next request.
     *
     * @param array<string, mixed> $event
     */
    private function onCompacted(array $event): void
    {
        $this->gauge->clear();
        $this->transcript->addSystem(\sprintf('_Older messages were folded into the conversation summary (%d)._', (int) ($event['folded'] ?? 0)));
        $this->renderStatus();
    }

    // asked once per login, on first use: a server that cannot say leaves the gauge without a ceiling
    private function renderStatus(): void
    {
        $this->statusBar->setConnection($this->server, $this->deviceSlug, null !== $this->session);
        $this->statusBar->setTier($this->tierDisplayName(), $this->pendingReasoning);
        $this->statusBar->setContext($this->gauge->used(), $this->gauge->ceiling());
        $this->statusBar->setPlanMode($this->runtime->planMode->isActive());
        $this->statusBar->refresh();
        $this->welcome->update(null !== $this->session ? $this->server : null, $this->deviceSlug, $this->tierDisplayName(), $this->currentTierIsPublic, $this->pendingReasoning, $this->availableUpdate);
        // hidden during a device flow: the transcript already shows the code and the status bar is
        // waiting for approval — inviting /login at that point would be contradictory
        $this->layout->setDisconnectedNotice(null === $this->session && !$this->loginFlow->isActive());
    }
}

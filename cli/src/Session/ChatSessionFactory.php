<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Agent\NestedInstructions;
use Ada\Cli\Agent\WorkspaceContext;
use Ada\Cli\Api\SessionClient;
use Ada\Cli\Api\SseSubscriber;
use Ada\Cli\Auth\Credentials;
use Ada\Cli\Config\Settings;
use Ada\Cli\Forge\AbstractForgeAdapter;
use Ada\Cli\Forge\CliForgeClient;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeDetector;
use Ada\Cli\Forge\GitTransport;
use Ada\Cli\Hook\Hooks;
use Ada\Cli\Http\ApiClient;
use Ada\Cli\Mcp\CallDeadline;
use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\LocalToolServer;
use Ada\Cli\Mcp\PendingPlan;
use Ada\Cli\Mcp\PendingQuestion;
use Ada\Cli\Mcp\TodoList;
use Ada\Cli\Mcp\ToolCallHandler;
use Ada\Cli\Mcp\ToolCallObserver;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\McpServer\ServerLauncher;
use Ada\Cli\McpServer\Servers;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\ApprovedFiles;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\CommandClassifier;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PermissionRules;
use Ada\Cli\Policy\PermissionStore;
use Ada\Cli\Policy\PlanMode;
use Ada\Cli\Policy\PolicyConfig;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Sandbox\PackageCaches;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Sandbox\SandboxFactory;
use Ada\Cli\Support\Git;
use Ada\Cli\Support\Platform;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Support\Uuid;
use Ada\Cli\Tool\AskUser;
use Ada\Cli\Tool\ForgeRead;
use Ada\Cli\Tool\ForgeWrite;
use Ada\Cli\Tool\FsDelete;
use Ada\Cli\Tool\FsEdit;
use Ada\Cli\Tool\FsGlob;
use Ada\Cli\Tool\FsInfo;
use Ada\Cli\Tool\FsList;
use Ada\Cli\Tool\FsMove;
use Ada\Cli\Tool\FsRead;
use Ada\Cli\Tool\FsSearch;
use Ada\Cli\Tool\FsWrite;
use Ada\Cli\Tool\PlanPropose;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\Interruption;
use Ada\Cli\Tool\Shell\KeptOutputs;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\ShellKill;
use Ada\Cli\Tool\ShellOutput;
use Ada\Cli\Tool\ShellRead;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tool\SystemInfo;
use Ada\Cli\Tool\TodoWrite;
use Ada\Cli\Tool\Trash;
use Ada\Cli\Tool\Undo\TurnSnapshots;
use Ada\Cli\Tui\Shell\ShellPassthrough;
use Ada\Cli\Version;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Wires one full ChatSession by hand (no container): the workspace/policy layer, the
 * local tools, the embedded MCP dispatcher, and the API/SSE clients. Shared by Runner\TuiRunner
 * and Runner\PrintRunner so the two never drift on how a session is assembled.
 *
 * Split in two (prepare() / connect()) so Tui\ChatScreen can build the local half — workspace,
 * tools, policy — before a device is logged in at all, and only reach for the network half once an
 * InteractiveLogin actually produced Credentials.
 */
final class ChatSessionFactory
{
    /**
     * The interactive TUI: read+write tools by default, `--read-only` restricts the announcement
     * to the read-only ones. Without a `$sandbox` the shell tool is not announced.
     */
    public static function create(Credentials $credentials, string $rootPath, bool $allowHome, bool $readOnly, bool $insecure = false, ?Settings $settings = null, ?Sandbox $sandbox = null): ChatSessionBundle
    {
        return self::connect(self::prepare($rootPath, $allowHome, $readOnly, withTools: true, settings: $settings, sandbox: $sandbox, readAnywhere: $readOnly), $credentials, $insecure);
    }

    /**
     * `ada -p`: no local tools at all by default — an approval prompt cannot be
     * rendered outside a TUI. `--tools` opts into the read-only ones; the write tools and the shell
     * are only offered when a flag pre-approves some of them (`--allow-edits`, `--allow`), and what no
     * rule covers is refused at the approval gate. Only the rules of those flags apply: the project's remembered permissions are never read, so a script behaves
     * the same on every machine. `$sandbox` replaces the detected one (tests).
     *
     * With `--read-only` (`$tools->readAnywhere`) the whole filesystem is readable and nothing is writable;
     * the shell is only offered under a read-only OS sandbox, never without one.
     *
     * @throws PolicyException when `--allow` is given on a machine with no OS sandbox
     */
    public static function createForPrint(Credentials $credentials, string $rootPath, bool $allowHome, PrintToolOptions $tools, bool $insecure = false, ?Settings $settings = null, ?Sandbox $sandbox = null): ChatSessionBundle
    {
        if ($tools->readAnywhere) {
            $sandbox ??= SandboxFactory::detect(readOnly: true);
        } elseif ($tools->shell) {
            $sandbox ??= $tools->noSandbox ? new NoSandbox() : SandboxFactory::detect();
            if (null === $sandbox) {
                throw new PolicyException('--allow needs an OS sandbox, and none is available on this machine. Pass --no-sandbox to run the commands with your full privileges.');
            }
        } else {
            $sandbox = null;
        }

        return self::connect(self::prepare($rootPath, $allowHome, readOnly: !$tools->writes && !$tools->shell, withTools: $tools->enabled(), settings: $settings, sandbox: $sandbox, permissionStore: new PermissionStore(null), interactive: false, readAnywhere: $tools->readAnywhere), $credentials, $insecure);
    }

    /**
     * @param (\Closure(string): ?Forge)|null $detectForge the forge behind the git remote of a root, the real detection by default
     */
    public static function prepare(string $rootPath, bool $allowHome, bool $readOnly, bool $withTools, ?Settings $settings = null, ?Sandbox $sandbox = null, ?PermissionStore $permissionStore = null, bool $interactive = true, bool $readAnywhere = false, ?\Closure $detectForge = null): ToolRuntime
    {
        $settings ??= Settings::defaults();
        $policyConfig = PolicyConfig::load();
        $denyList = new DenyList($policyConfig->denyPaths);
        // never a shell without isolation in a read-only session: the classifier alone is not a guarantee
        if ($readAnywhere && $sandbox instanceof NoSandbox) {
            $sandbox = null;
        }
        $workspace = $readAnywhere ? Workspace::openReadOnly($rootPath, $denyList) : Workspace::open($rootPath, $allowHome, $denyList);
        $pathGuard = new PathGuard($workspace, $denyList);
        $approvalLedger = new ApprovalLedger();
        $commandPolicy = new CommandPolicy($policyConfig->denyCommands, $policyConfig->allowCommands);
        $planMode = new PlanMode();
        $localPolicy = new LocalPolicy(
            $approvalLedger,
            $commandPolicy,
            $settings,
            $readAnywhere,
            $planMode,
        );

        $conversationHandle = new ConversationHandle();
        $pendingQuestion = new PendingQuestion();
        $todoList = new TodoList();
        $pendingPlan = new PendingPlan();

        $trash = Trash::detect((string) getenv('HOME'), \PHP_OS_FAMILY, false === getenv('XDG_DATA_HOME') ? null : getenv('XDG_DATA_HOME'));

        $processGroup = ProcessGroup::detect();
        $sessionId = Uuid::v4();
        $auditLog = AuditLog::default($settings);
        $tasks = new BackgroundTasks($conversationHandle, $processGroup, auditLog: $auditLog, sessionId: $sessionId);
        $interruption = new Interruption();

        // without a sandbox the managers reach their own caches; a read-only session writes nowhere
        $caches = $readAnywhere || null === $sandbox || $sandbox instanceof NoSandbox ? null : PackageCaches::forWorkspace($workspace->root);

        $tools = [];
        $forge = null;
        if ($withTools) {
            $tools = [new FsList($pathGuard), new FsRead($pathGuard), new FsSearch($pathGuard), new FsGlob($pathGuard), new FsInfo($pathGuard), new SystemInfo($workspace)];
            if (!$readAnywhere) {
                array_push($tools, new FsWrite($pathGuard), new FsEdit($pathGuard), new FsMove($pathGuard), new FsDelete($pathGuard, $trash));
            }
            // without a sandbox the shell is not announced at all: `--no-sandbox` is the explicit opt-out
            if (null !== $sandbox) {
                // kept only where shell_output is there to read them
                $kept = $readAnywhere || $readOnly ? null : new KeptOutputs($conversationHandle);
                $shell = new ShellRun($pathGuard, $sandbox, $processGroup, $tasks, $interruption, $caches, $kept);
                if (!$readAnywhere) {
                    $tools[] = $shell;
                    $tools[] = new ShellKill($tasks);
                    if (!$readOnly) {
                        $tools[] = new ShellOutput($tasks, $kept);
                    }
                }
                // nothing would keep an unasked `cat ~/.ssh/id_rsa` from a secret without the sandbox: every command asks
                if (!$sandbox instanceof NoSandbox) {
                    $tools[] = new ShellRead($shell, new CommandClassifier($commandPolicy));
                }
            }
            // outside the sandbox by design: neither `gh`, `glab` nor git's own transport has credentials inside it
            $forge = ($detectForge ?? static fn (string $root): ?Forge => ForgeDetector::detect(Git::runner($root, 2.0)))($workspace->base);
            if (null !== $forge) {
                $adapter = AbstractForgeAdapter::for($forge, new CliForgeClient($forge));
                $transport = new GitTransport($workspace->base, $forge);
                $tools[] = new ForgeRead($forge, $adapter, $transport);
                $tools[] = new ForgeWrite($forge, $adapter, $transport);
            }
            // the list is shown in the TUI and reported as a step by `ada -p`
            $tools[] = new TodoWrite($todoList, $conversationHandle);
            // no human to answer outside the TUI (`ada -p`)
            if ($interactive) {
                $tools[] = new AskUser($pendingQuestion, $conversationHandle);
                $tools[] = new PlanPropose($pendingPlan, $conversationHandle);
            }
        }

        // hooks and MCP servers always run confined, `--no-sandbox` or not: a hook may call a script of the workspace
        // that an approved edit rewrote, a server is somebody else's program
        $confined = null !== $sandbox && !$sandbox instanceof NoSandbox ? $sandbox : SandboxFactory::detect(readOnly: $readAnywhere);

        $deadline = new CallDeadline();

        // started before the tools are announced: the tool block of a conversation never moves afterwards
        $servers = null;
        if ($withTools && $interactive && !$readOnly && !$readAnywhere) {
            $servers = new Servers($pathGuard, ApprovedFiles::forMcpServers(), Servers::personalPath(), null === $confined ? null : (new ServerLauncher($pathGuard, $confined, $processGroup, PackageCaches::forWorkspace($workspace->root)))(...), $interruption, $deadline);
            $servers->start();
            array_push($tools, ...$servers->tools());
        }

        $registry = new ToolRegistry($tools, readOnlyMode: $readOnly || $readAnywhere);

        $toolCallObserver = new ToolCallObserver();
        $snapshots = new TurnSnapshots($trash);
        $hookShell = null === $confined ? null : new ShellRun($pathGuard, $confined, $processGroup, interruption: $interruption, caches: $caches);
        $hooks = new Hooks($pathGuard, ApprovedFiles::forHooks(), Hooks::personalPath(), null === $hookShell ? null : $hookShell->runHook(...), $auditLog, $conversationHandle->uuid(...), $sessionId, $deadline);
        $toolCallHandler = new ToolCallHandler($registry, $localPolicy, $auditLog, $conversationHandle, $toolCallObserver, $snapshots, $sessionId, new NestedInstructions($pathGuard), $hooks, $deadline);
        $localToolServer = new LocalToolServer($registry, $toolCallHandler);

        // `!command` in the chat goes through the same sandboxed shell as the model's, announced or not
        $passthrough = null !== $sandbox && $interactive
            ? new ShellPassthrough(new ShellRun($pathGuard, $sandbox, $processGroup, interruption: $interruption, caches: $caches), $commandPolicy, new CommandClassifier($commandPolicy), $auditLog, $conversationHandle, $readOnly || $readAnywhere, $sessionId)
            : null;

        return new ToolRuntime($workspace, $pathGuard, $registry, $approvalLedger, $conversationHandle, $localToolServer, static fn (): AgentDefinition => AgentDefinition::forWorkspace($pathGuard, new SystemClock(), WorkspaceContext::personalInstructionsPath(), interactive: $interactive, readOnly: $readAnywhere, forge: $forge, forgeWrites: null !== $registry->find(ForgeWrite::NAME), shell: match (true) {
            null === $registry->find('shell_run') && null === $registry->find('shell_read') => null,
            null === $registry->find('shell_read') => 'unconfined',
            default => 'sandboxed',
        }), $settings, $toolCallObserver, new PermissionRules($workspace->base, $permissionStore ?? PermissionStore::default(), new CommandClassifier($commandPolicy)), $snapshots, $auditLog, $pendingQuestion, $sandbox, $trash, $sessionId, $passthrough, null !== $sandbox && $withTools ? $tasks : null, $todoList, $planMode, $pendingPlan, $forge, $interruption, $hooks, $servers);
    }

    public static function connect(ToolRuntime $runtime, Credentials $credentials, bool $insecure = false): ChatSessionBundle
    {
        $sessionClient = new SessionClient(new ApiClient($credentials->server, $credentials->token, insecure: $insecure, sessionId: $runtime->sessionId));
        $sseOptions = $insecure ? ['verify_peer' => false, 'verify_host' => false] : [];
        $subscriber = new SseSubscriber(new EventSourceHttpClient(HttpClient::create($sseOptions)));

        $session = new ChatSession(
            $sessionClient,
            $subscriber,
            $runtime->localToolServer,
            $runtime->conversationHandle,
            $runtime->approvalLedger,
            $runtime->registry,
            Version::TAG,
            Platform::detect(),
            $runtime->agent,
            toolCallObserver: $runtime->toolCallObserver,
            pendingQuestion: $runtime->pendingQuestion,
            todoList: $runtime->todoList,
            pendingPlan: $runtime->pendingPlan,
            backgroundTasks: $runtime->tasks,
            workspaceKey: hash('sha256', $runtime->pathGuard->base()),
        );

        // a command that runs for minutes must not make the device look gone
        $runtime->interruption->whileWaiting($session->keepAlive(...));

        return new ChatSessionBundle($session, $runtime->workspace, $runtime->pathGuard, $runtime->registry, $runtime->permissions, $runtime->interruption, $runtime->hooks);
    }
}

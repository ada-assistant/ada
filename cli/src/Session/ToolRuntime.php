<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Config\Settings;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Hook\Hooks;
use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\LocalToolServer;
use Ada\Cli\Mcp\PendingPlan;
use Ada\Cli\Mcp\PendingQuestion;
use Ada\Cli\Mcp\TodoList;
use Ada\Cli\Mcp\ToolCallObserver;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\McpServer\Servers;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PermissionRules;
use Ada\Cli\Policy\PlanMode;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\Interruption;
use Ada\Cli\Tool\Trash;
use Ada\Cli\Tool\Undo\TurnSnapshots;
use Ada\Cli\Tui\Shell\ShellPassthrough;

/**
 * The half of a session that needs no credentials — workspace/policy layer, the local tools, and the
 * embedded MCP dispatcher. Built by prepare() before a device is even logged
 * in, so Tui\ChatScreen can show its login screen with the workspace already resolved (root shown
 * in the status bar, a bad root refused) and hand it to connect() once credentials exist.
 */
final readonly class ToolRuntime
{
    public function __construct(
        public Workspace $workspace,
        public PathGuard $pathGuard,
        public ToolRegistry $registry,
        public ApprovalLedger $approvalLedger,
        public ConversationHandle $conversationHandle,
        public LocalToolServer $localToolServer,
        /** @var \Closure(): AgentDefinition */
        public \Closure $agent,
        public Settings $settings,
        public ToolCallObserver $toolCallObserver,
        public PermissionRules $permissions,
        public TurnSnapshots $snapshots,
        public AuditLog $auditLog,
        public PendingQuestion $pendingQuestion,
        public ?Sandbox $sandbox = null,
        public ?Trash $trash = null,
        // identifies this process to the server (X-Ada-Session); one per process, kept across a /login
        public string $sessionId = '',
        // what `!command` runs through; null without an OS sandbox, like the shell tools
        public ?ShellPassthrough $shell = null,
        // the commands left running by `shell_run` with `background`; null without a shell
        public ?BackgroundTasks $tasks = null,
        public TodoList $todoList = new TodoList(),
        public PlanMode $planMode = new PlanMode(),
        public PendingPlan $pendingPlan = new PendingPlan(),
        // the hosted repository the forge tools act on; null when the workspace has none or its CLI is missing
        public ?Forge $forge = null,
        // consulted by a command running in the foreground: the heartbeat and a pressed Esc go through it
        public Interruption $interruption = new Interruption(),
        // null in a runtime built by hand (tests): nothing is attached to the tools then
        public ?Hooks $hooks = null,
        // the local MCP servers; null where their tools are not offered (`-p`, a read-only session)
        public ?Servers $servers = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

use Ada\Cli\Hook\Hooks;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PermissionRules;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tool\Shell\Interruption;

/**
 * What ChatSessionFactory::create() hands back: the session itself, plus the pieces
 * the TUI also needs directly (the workspace root for the status bar,
 * PathGuard for the `fs_write` approval-card diff preview) without re-deriving them.
 */
final readonly class ChatSessionBundle
{
    public function __construct(
        public ChatSessionInterface $session,
        public Workspace $workspace,
        public PathGuard $pathGuard,
        public ToolRegistry $registry,
        public PermissionRules $permissions,
        public ?Interruption $interruption = null,
        public ?Hooks $hooks = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

/**
 * The single source of truth for every slash command the chat TUI understands — name, description
 * and the argument it takes, if any. Consumed by ChatScreen::handleSlashCommand() (an exhaustive
 * match, so PHPStan flags a case added here without a handler), the completion panel, and
 * showHelp()/the welcome message, which used to carry three independent, driftable copies of this
 * list.
 */
enum SlashCommandName: string
{
    case Model = 'model';
    case Config = 'config';
    case Login = 'login';
    case Logout = 'logout';
    case Status = 'status';
    case Permissions = 'permissions';
    case Tasks = 'tasks';
    case Hooks = 'hooks';
    case Mcp = 'mcp';
    case Attach = 'attach';
    case Diff = 'diff';
    case Undo = 'undo';
    case Compact = 'compact';
    case Share = 'share';
    case Unshare = 'unshare';
    case Plan = 'plan';
    case Init = 'init';
    case Remember = 'remember';
    case Doctor = 'doctor';
    case Help = 'help';
    case New = 'new';
    case Resume = 'resume';
    case Clear = 'clear';
    case Quit = 'quit';

    public function description(): string
    {
        return match ($this) {
            self::Model => 'switch the tier (and reasoning mode) for your next message',
            self::Config => 'open the settings panel',
            self::Login => 'connect (or reconnect) this device',
            self::Logout => 'disconnect this device',
            self::Status => 'show the connection, the tier and the workspace',
            self::Permissions => 'review and revoke what ada may do without asking',
            self::Hooks => 'list the commands attached to the tools and to the end of a turn; `approve` or `revoke` the project\'s',
            self::Mcp => 'list the local MCP servers and their tools; `approve` or `revoke` the project\'s, `restart <name>` one',
            self::Tasks => 'list the commands running in the background, read their output or stop them',
            self::Attach => 'send a file (image, PDF, document, text) with your next message; `/attach clear` drops the waiting files',
            self::Diff => 'show the uncommitted changes (`ada`: only the files ada changed, `--staged`: the index)',
            self::Undo => 'revert the files ada changed since your last message',
            self::Plan => 'toggle plan mode: explore and propose a plan before editing (also Shift+Tab)',
            self::Init => 'explore the project and write its AGENTS.md (build and test commands, conventions)',
            self::Remember => 'add a note to the project\'s AGENTS.md, read at the start of every conversation here',
            self::Compact => 'fold the older messages into a summary to free room in the context',
            self::Share => 'let the web app list and read this conversation (read-only there)',
            self::Unshare => 'take this conversation back from the web app',
            self::Doctor => 'check that this machine can run ada',
            self::Help => 'show this message',
            self::New => 'start a new conversation',
            self::Resume => 'reopen a conversation of this device',
            self::Clear => 'clear the visible transcript',
            self::Quit => 'exit the chat',
        };
    }

    /**
     * The placeholder shown for the argument the command accepts, null when it takes none.
     */
    public function argumentHint(): ?string
    {
        return match ($this) {
            self::Attach => 'path|clear',
            self::Diff => 'ada|--staged',
            self::Hooks => 'approve|revoke',
            self::Mcp => 'approve|revoke|restart <name>',
            self::Login => 'server',
            self::Model => 'tier',
            self::Remember => 'note',
            self::Resume => 'uuid',
            default => null,
        };
    }

    /**
     * @return list<self>
     */
    public static function matching(string $prefix): array
    {
        $prefix = strtolower($prefix);

        return array_values(array_filter(
            self::cases(),
            static fn (self $command): bool => str_starts_with($command->value, $prefix),
        ));
    }

    public static function helpMarkdown(): string
    {
        $lines = array_map(
            static fn (self $command): string => \sprintf(
                '- `/%s%s` — %s',
                $command->value,
                null === $command->argumentHint() ? '' : ' ['.$command->argumentHint().']',
                $command->description(),
            ),
            self::cases(),
        );

        return "**Commands**\n\n".implode("\n", $lines);
    }
}

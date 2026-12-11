<?php

declare(strict_types=1);

namespace Ada\Cli\Config;

/**
 * The single source of truth for every setting `/config` exposes — id, label, description,
 * default and the values Space/←/→ cycle through — mirroring how Tui\SlashCommandName is the
 * source of truth for slash commands.
 */
enum SettingKey: string
{
    case Notifications = 'notifications';
    case Bell = 'bell';
    case AuditLog = 'audit_log';
    case InputLines = 'input_lines';
    case ReadOnly = 'read_only';
    case BlockToolsOnPublicTier = 'block_tools_on_public_tier';
    case UpdateCheck = 'update_check';

    public function label(): string
    {
        return match ($this) {
            self::Notifications => 'Desktop notifications',
            self::Bell => 'Terminal bell',
            self::AuditLog => 'Audit log',
            self::InputLines => 'Input max height',
            self::ReadOnly => 'Read-only session (next launch)',
            self::BlockToolsOnPublicTier => 'Block tools on public tier',
            self::UpdateCheck => 'Check for updates',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Notifications => 'Notify on a prompt; all adds the end of a long turn.',
            self::Bell => 'Ring the terminal bell along with a notification.',
            self::AuditLog => 'Keep a local trail of every tool call in ~/.local/state/ada/audit.jsonl.',
            self::InputLines => 'Maximum number of visible lines in the message box before it scrolls.',
            self::ReadOnly => 'Read anywhere on this machine, write nothing: no write tool, a read-only shell. Applies the next time ada starts.',
            self::BlockToolsOnPublicTier => 'Refuse every local tool call while the active tier is not private, independently of the server.',
            self::UpdateCheck => 'Once a day, ask GitHub whether a newer ada has been released (nothing about you is sent). ADA_NO_UPDATE_CHECK=1 turns it off too.',
        };
    }

    public function defaultValue(): string
    {
        return match ($this) {
            self::Notifications => 'all',
            self::AuditLog, self::BlockToolsOnPublicTier, self::UpdateCheck => 'on',
            self::InputLines => '6',
            self::Bell, self::ReadOnly => 'off',
        };
    }

    /**
     * @return list<string>
     */
    public function choices(): array
    {
        return match ($this) {
            self::Notifications => ['all', 'prompts', 'off'],
            self::Bell, self::AuditLog, self::ReadOnly, self::BlockToolsOnPublicTier, self::UpdateCheck => ['on', 'off'],
            self::InputLines => ['3', '6', '10'],
        };
    }

    public function appliesAtNextLaunch(): bool
    {
        return self::ReadOnly === $this;
    }
}

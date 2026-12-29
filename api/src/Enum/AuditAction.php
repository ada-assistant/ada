<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Enum;

/**
 * What the audit journal records. A case needs an emitter and a label (`audit.action.<value>`)
 * in both catalogues.
 */
enum AuditAction: string
{
    case LOGIN_SUCCEEDED = 'login.succeeded';
    case LOGIN_FAILED = 'login.failed';
    case LOGIN_REAUTHENTICATED = 'login.reauthenticated';
    // a correct password that still owes the code of an authenticator app
    case LOGIN_CHALLENGED = 'login.challenged';
    case LOGOUT = 'logout';
    case ACCOUNT_CREATED = 'account.created';
    case ACCOUNT_DELETED = 'account.deleted';
    case PASSWORD_CHANGED = 'password.changed';
    case PASSWORD_RESET = 'password.reset';
    case EMAIL_CHANGED = 'email.changed';
    case TOTP_ENABLED = 'totp.enabled';
    case TOTP_DISABLED = 'totp.disabled';
    case TOTP_RECOVERY_REGENERATED = 'totp.recovery_regenerated';
    case PASSKEY_ADDED = 'passkey.added';
    case PASSKEY_REMOVED = 'passkey.removed';
    case IDENTITY_LINKED = 'identity.linked';
    case IDENTITY_UNLINKED = 'identity.unlinked';
    case SESSION_CLOSED = 'session.closed';
    case SESSIONS_CLOSED_OTHERS = 'sessions.closed_others';
    case DATA_EXPORTED = 'data.exported';
    case CHANNEL_LINKED = 'channel.linked';
    case CHANNEL_UNLINKED = 'channel.unlinked';
    case DEVICE_LINKED = 'device.linked';
    case DEVICE_DENIED = 'device.denied';
    case DEVICE_REVOKED = 'device.revoked';
    case DEVICE_DELETED = 'device.deleted';
    case DEVICE_TRUST_CHANGED = 'device.trust_changed';
    case CONNECTOR_CREATED = 'connector.created';
    case CONNECTOR_UPDATED = 'connector.updated';
    case CONNECTOR_PERMISSIONS_CHANGED = 'connector.permissions_changed';
    case CONNECTOR_AUTHORIZED = 'connector.authorized';
    case CONNECTOR_DISCONNECTED = 'connector.disconnected';
    case CONNECTOR_DELETED = 'connector.deleted';
    case TOOL_APPROVED = 'tool.approved';
    case TOOL_DENIED = 'tool.denied';
    case ADMIN_USER_CREATED = 'admin.user_created';
    case ADMIN_USER_UPDATED = 'admin.user_updated';
    case ADMIN_USER_BLOCKED = 'admin.user_blocked';
    case ADMIN_USER_UNBLOCKED = 'admin.user_unblocked';
    case ADMIN_ROLE_CHANGED = 'admin.role_changed';
    case ADMIN_QUOTA_RESET = 'admin.quota_reset';
    case ADMIN_TOTP_REMOVED = 'admin.totp_removed';
    case ADMIN_USER_DELETED = 'admin.user_deleted';
    case ADMIN_CONFIG_CHANGED = 'admin.config_changed';
    case ADMIN_AUDIT_EXPORTED = 'admin.audit_exported';
    case ADMIN_USAGE_EXPORTED = 'admin.usage_exported';
    case ADMIN_BACKUP_RESTORED = 'admin.backup_restored';
    case ADMIN_MESSAGE_RETRIED = 'admin.message_retried';
    case ADMIN_MESSAGE_DELETED = 'admin.message_deleted';

    public function family(): string
    {
        return match ($this) {
            self::LOGOUT => 'login',
            self::SESSIONS_CLOSED_OTHERS => 'session',
            default => strstr($this->value, '.', true) ?: $this->value,
        };
    }

    /**
     * @return list<string>
     */
    public static function families(): array
    {
        return array_values(array_unique(array_map(static fn (self $action) => $action->family(), self::cases())));
    }

    /**
     * @return list<self>
     */
    public static function ofFamily(string $family): array
    {
        return array_values(array_filter(self::cases(), static fn (self $action) => $action->family() === $family));
    }

    public function translationKey(): string
    {
        return 'audit.action.'.$this->value;
    }

    /**
     * The keys its context may hold: nothing else is ever stored.
     *
     * @return list<string>
     */
    public function contextKeys(): array
    {
        return match ($this) {
            self::LOGIN_SUCCEEDED, self::LOGIN_FAILED, self::LOGIN_REAUTHENTICATED => ['method', 'provider', 'reason', 'new_browser'],
            self::ACCOUNT_CREATED => ['method', 'provider'],
            self::LOGIN_CHALLENGED => ['method'],
            self::IDENTITY_LINKED, self::IDENTITY_UNLINKED => ['provider'],
            self::DATA_EXPORTED => ['kind'],
            self::CHANNEL_LINKED, self::CHANNEL_UNLINKED => ['channel'],
            self::DEVICE_TRUST_CHANGED => ['trust', 'allow_public_tiers'],
            self::CONNECTOR_UPDATED => ['allow_terminal'],
            self::TOOL_APPROVED, self::TOOL_DENIED => ['tool', 'conversation_id', 'remember'],
            self::ADMIN_USER_CREATED, self::ADMIN_ROLE_CHANGED => ['admin'],
            self::ADMIN_USER_UPDATED => ['fields', 'input_quota', 'output_quota'],
            self::ADMIN_CONFIG_CHANGED => ['sections', 'revision', 'audit_retention_lowered', 'audit_ip_storage_changed'],
            self::ADMIN_AUDIT_EXPORTED => ['action', 'family', 'outcome', 'from', 'to'],
            self::ADMIN_USAGE_EXPORTED => ['from', 'to'],
            self::ADMIN_BACKUP_RESTORED => ['version'],
            self::ADMIN_MESSAGE_RETRIED, self::ADMIN_MESSAGE_DELETED => ['message'],
            default => [],
        };
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Config\SettingKey;
use Ada\Cli\Config\Settings;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Policy\AuditLog;
use PHPUnit\Framework\TestCase;

final class AuditLogTest extends TestCase
{
    public function testRecordsOneJsonLinePerCall(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $log = new AuditLog($path);

        try {
            $log->record('conv-1', 'fs_read', 'hash1', AuditDecision::Executed, 12.5);
            $log->record('conv-1', 'fs_write', 'hash2', AuditDecision::RefusedNoApproval, 0.4);

            $lines = array_filter(explode(\PHP_EOL, (string) file_get_contents($path)));
            self::assertCount(2, $lines);

            $first = json_decode((string) $lines[0], true);
            self::assertSame('conv-1', $first['conversation']);
            self::assertSame('fs_read', $first['tool']);
            self::assertSame('hash1', $first['args_hash']);
            self::assertSame('executed', $first['decision']);
            self::assertArrayNotHasKey('content', $first);
        } finally {
            @unlink($path);
        }
    }

    public function testTheSessionIsLoggedAsItsFirstEightCharactersOnlyWhenKnown(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $log = new AuditLog($path);

        try {
            $log->record('conv-1', 'fs_read', 'h', AuditDecision::Executed, 1.0, null, '0123456789abcdef');
            $log->record('conv-1', 'fs_read', 'h', AuditDecision::Executed, 1.0);

            $lines = array_map(static fn (string $l): array => json_decode($l, true), array_values(array_filter(explode(\PHP_EOL, (string) file_get_contents($path)))));
            self::assertSame('01234567', $lines[0]['session']);
            self::assertArrayNotHasKey('session', $lines[1]);
        } finally {
            @unlink($path);
        }
    }

    public function testFileContentIsNeverWrittenToTheLogOnlyItsHash(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $log = new AuditLog($path);
        $marker = 'ADA-SECRET-MARKER-'.bin2hex(random_bytes(8));

        try {
            // record() only ever receives a hash, per its signature — but assert on the actual
            // line written, not the signature, so a future change that starts threading raw
            // content through cannot silently defeat this invariant.
            $log->record('conv-1', 'fs_write', hash('sha256', $marker), AuditDecision::Executed, 3.0);

            $raw = (string) file_get_contents($path);
            self::assertStringNotContainsString($marker, $raw);
        } finally {
            @unlink($path);
        }
    }

    public function testRecordsTheDescriptorAlongsideTheHash(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $log = new AuditLog($path);

        try {
            $log->record('conv-1', 'fs_read', 'hash1', AuditDecision::Executed, 1.0, './README.md');

            $lines = array_filter(explode(\PHP_EOL, (string) file_get_contents($path)));
            $decoded = json_decode((string) $lines[0], true);

            self::assertSame('./README.md', $decoded['target']);
        } finally {
            @unlink($path);
        }
    }

    public function testFileIsCreatedWithRestrictivePermissions(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $log = new AuditLog($path);

        try {
            $log->record('conv-1', 'fs_read', 'hash1', AuditDecision::Executed, 1.0);

            self::assertSame('0600', substr(\sprintf('%o', fileperms($path)), -4));
        } finally {
            @unlink($path);
        }
    }

    public function testRecordIsANoOpWhenTheSettingIsDisabled(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $settings = Settings::defaults();
        $settings->set(SettingKey::AuditLog, 'off');
        $log = new AuditLog($path, $settings);

        try {
            $log->record('conv-1', 'fs_read', 'hash1', AuditDecision::Executed, 1.0);

            self::assertFileDoesNotExist($path);
        } finally {
            @unlink($path);
        }
    }

    public function testRotatesWhenTooLarge(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-audit-rotate-'.bin2hex(random_bytes(4)).'.jsonl';
        file_put_contents($path, str_repeat('x', 3_000_000));

        $log = new AuditLog($path);

        try {
            $log->record('conv-1', 'fs_read', 'hash1', AuditDecision::Executed, 1.0);

            self::assertFileExists($path.'.1');
        } finally {
            @unlink($path);
            @unlink($path.'.1');
        }
    }
}

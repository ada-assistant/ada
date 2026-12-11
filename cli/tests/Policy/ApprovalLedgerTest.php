<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\ApprovalLedger;
use PHPUnit\Framework\TestCase;

final class ApprovalLedgerTest extends TestCase
{
    public function testAOneShotApprovalIsConsumedOnce(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'x'], remember: false);

        self::assertTrue($ledger->consume('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'x']));
        self::assertFalse($ledger->consume('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'x']));
    }

    public function testARememberedApprovalStaysConsumable(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'shell_run', ['command' => 'ls'], remember: true);

        self::assertTrue($ledger->consume('conv-1', 'shell_run', ['command' => 'ls']));
        self::assertTrue($ledger->consume('conv-1', 'shell_run', ['command' => 'ls']));
    }

    public function testDifferentArgumentsAreNotAMatch(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);

        self::assertFalse($ledger->consume('conv-1', 'fs_write', ['path' => 'b.txt']));
    }

    public function testDifferentConversationIsNotAMatch(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: true);

        self::assertFalse($ledger->consume('conv-2', 'fs_write', ['path' => 'a.txt']));
    }

    public function testApprovingACommandInTheForegroundDoesNotApproveItsDetachedVariant(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'shell_run', ['command' => 'php -S localhost:8000'], false);

        self::assertFalse($ledger->consume('conv-1', 'shell_run', ['command' => 'php -S localhost:8000', 'background' => true]));
        self::assertTrue($ledger->consume('conv-1', 'shell_run', ['command' => 'php -S localhost:8000']));
    }

    public function testFingerprintIsInsensitiveToKeyOrder(): void
    {
        $ledger = new ApprovalLedger();
        $ledger->record('conv-1', 'fs_write', ['content' => 'x', 'path' => 'a.txt'], remember: false);

        self::assertTrue($ledger->consume('conv-1', 'fs_write', ['path' => 'a.txt', 'content' => 'x']));
    }

    public function testNoMatchingEntryIsRefused(): void
    {
        $ledger = new ApprovalLedger();

        self::assertFalse($ledger->consume('conv-1', 'fs_write', ['path' => 'a.txt']));
    }

    public function testAnExpiredOneShotApprovalIsRefused(): void
    {
        $ledger = new ApprovalLedger(ttlSeconds: -1);
        $ledger->record('conv-1', 'fs_write', ['path' => 'a.txt'], remember: false);

        self::assertFalse($ledger->consume('conv-1', 'fs_write', ['path' => 'a.txt']));
    }

    public function testARememberedApprovalNeverExpires(): void
    {
        $ledger = new ApprovalLedger(ttlSeconds: -1);
        $ledger->record('conv-1', 'shell_run', ['command' => 'ls'], remember: true);

        self::assertTrue($ledger->consume('conv-1', 'shell_run', ['command' => 'ls']));
    }
}

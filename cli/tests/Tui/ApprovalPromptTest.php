<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tui\ApprovalCard;
use Ada\Cli\Tui\Prompt\ApprovalChoice;
use Ada\Cli\Tui\Prompt\ApprovalPrompt;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Input\KeyParser;

final class ApprovalPromptTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testArrowsPageABatchAndEnterStillDecides(): void
    {
        $this->createWorkspace();
        $moves = [];
        for ($i = 0; $i < 60; ++$i) {
            file_put_contents($this->root.\sprintf('/f%02d.txt', $i), 'x');
            $moves[] = ['from' => \sprintf('f%02d.txt', $i), 'into' => 'Out'];
        }

        $decided = null;
        $card = new ApprovalCard(new PathGuard(Workspace::open($this->root), new DenyList()));
        $prompt = new ApprovalPrompt(new PendingApproval(1, 'fs_move', 'Move', '', ['create_dirs' => true, 'moves' => $moves]), $card, static function (PendingApproval $a, ApprovalChoice $c) use (&$decided): void {
            $decided = $c;
        });

        self::assertStringContainsString('Page 1/', $prompt->header());
        self::assertFalse($prompt->onKey("\x1b[D", new KeyParser()));
        self::assertTrue($prompt->onKey("\x1b[C", new KeyParser()));
        self::assertStringContainsString('Page 2/', $prompt->header());
        self::assertTrue($prompt->onKey("\x1b[D", new KeyParser()));
        self::assertStringContainsString('Page 1/', $prompt->header());

        $prompt->onKey("\x1b[C", new KeyParser());
        self::assertTrue($prompt->onSelect(ApprovalChoice::Once->value, 'Approve')->finished);
        self::assertSame(ApprovalChoice::Once, $decided);
    }

    public function testASinglePageCardLeavesTheArrowsAlone(): void
    {
        $this->createWorkspace();
        $card = new ApprovalCard(new PathGuard(Workspace::open($this->root), new DenyList()));
        $prompt = new ApprovalPrompt(new PendingApproval(1, 'fs_move', 'Move', '', ['from' => 'a', 'to' => 'b']), $card, static function (): void {
        });

        self::assertFalse($prompt->onKey("\x1b[C", new KeyParser()));
    }
}

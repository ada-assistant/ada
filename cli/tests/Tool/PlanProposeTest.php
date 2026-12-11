<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\PendingPlan;
use Ada\Cli\Tool\PlanPropose;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class PlanProposeTest extends TestCase
{
    private PendingPlan $pending;
    private PlanPropose $tool;

    protected function setUp(): void
    {
        $this->pending = new PendingPlan();
        $handle = new ConversationHandle();
        $handle->set('conv-1');
        $this->tool = new PlanPropose($this->pending, $handle);
    }

    public function testItReturnsAtOnceAndKeepsThePlanForTheScreen(): void
    {
        self::assertTrue($this->tool->readOnly());

        $result = json_decode($this->tool->call(['plan' => "# Plan\n- edit a.php"]), true);

        self::assertSame('proposed', $result['status']);
        self::assertSame("# Plan\n- edit a.php", $this->pending->plan('conv-1'));
        self::assertNull($this->pending->plan('another'), 'a plan belongs to its conversation');
        self::assertSame("# Plan\n- edit a.php", $this->pending->takeFresh());
        self::assertNull($this->pending->takeFresh());
    }

    public function testTheTextIsSanitized(): void
    {
        $this->tool->call(['plan' => "step \e[31mone\x07"]);

        self::assertStringNotContainsString("\e", (string) $this->pending->plan('conv-1'));
        self::assertStringNotContainsString("\x07", (string) $this->pending->plan('conv-1'));
    }

    public function testAnEmptyPlanIsRefused(): void
    {
        $this->expectException(ToolCallException::class);

        $this->tool->call(['plan' => '  ']);
    }

    public function testATooLongPlanIsRefused(): void
    {
        $this->expectException(ToolCallException::class);

        $this->tool->call(['plan' => str_repeat('x', 20001)]);
    }
}

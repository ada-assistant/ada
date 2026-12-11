<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\ApprovalGate;
use Ada\Cli\Policy\GateOutcome;
use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Policy\PermissionRules;
use Ada\Cli\Policy\PermissionStore;
use Ada\Cli\Tests\Mcp\FakeTool;
use PHPUnit\Framework\TestCase;

final class ApprovalGateTest extends TestCase
{
    private PermissionRules $rules;
    private ApprovalGate $gate;

    protected function setUp(): void
    {
        $this->rules = new PermissionRules('/work', new PermissionStore(null));
        $this->gate = new ApprovalGate($this->rules, new ToolRegistry([new FakeTool('shell_run', readOnly: false), new FakeTool('fs_edit', readOnly: false), new FakeTool('fs_move', readOnly: false), new FakeTool('fs_delete', readOnly: false)]));
    }

    public function testACommandThePolicyForbidsIsRefusedWhateverTheRules(): void
    {
        $this->rules->add(new PermissionRule(PermissionRule::SHELL_RUN, ['sudo', 'make'], false, false));

        $decision = $this->gate->decide($this->approval('device_mac_shell_run', ['command' => 'sudo make install']));

        self::assertSame(GateOutcome::Forbidden, $decision->outcome);
    }

    public function testACoveredCallIsApprovedUnderItsLocalName(): void
    {
        $this->rules->add(new PermissionRule(PermissionRule::FS_WRITE, [], false, false));

        $decision = $this->gate->decide($this->approval('device_mac_fs_edit', ['path' => 'a.php']));

        self::assertSame(GateOutcome::Covered, $decision->outcome);
        self::assertSame('fs_edit', $decision->approval->toolName);
        self::assertNotNull($decision->rule);
    }

    public function testAnythingElseNeedsAHumanAndCarriesTheSuggestedPrefix(): void
    {
        $decision = $this->gate->decide($this->approval('device_mac_shell_run', ['command' => 'composer test']));

        self::assertSame(GateOutcome::Ask, $decision->outcome);
        self::assertSame(['composer', 'test'], $decision->suggestedPrefix);
    }

    public function testABackgroundCommandIsAskedEachTimeWithoutAnOfferToRememberIt(): void
    {
        $this->rules->add(new PermissionRule(PermissionRule::SHELL_RUN, ['composer', 'test'], false, false));

        $decision = $this->gate->decide($this->approval('device_mac_shell_run', ['command' => 'composer test', 'background' => true]));

        self::assertSame(GateOutcome::Ask, $decision->outcome);
        self::assertNull($decision->suggestedPrefix);
    }

    public function testMovingAndDeletingAreNeverCoveredByAnEditRule(): void
    {
        $this->rules->add(new PermissionRule(PermissionRule::FS_WRITE, [], false, false));

        self::assertSame(GateOutcome::Ask, $this->gate->decide($this->approval('device_mac_fs_move', ['from' => 'a', 'to' => 'b']))->outcome);
        self::assertSame(GateOutcome::Ask, $this->gate->decide($this->approval('device_mac_fs_delete', ['path' => 'a']))->outcome);
    }

    public function testAMoveRuleCoversTheNextBatchButNeitherAnOverwriteNorADeletion(): void
    {
        $this->rules->add(new PermissionRule(PermissionRule::FS_MOVE, [], false, false));

        $batch = $this->gate->decide($this->approval('device_mac_fs_move', ['moves' => [['from' => 'a', 'into' => 'd']]]));

        self::assertSame(GateOutcome::Covered, $batch->outcome);
        self::assertSame('all moves that overwrite nothing', $batch->rule?->describe());
        self::assertSame(GateOutcome::Ask, $this->gate->decide($this->approval('device_mac_fs_move', ['from' => 'a', 'to' => 'b', 'overwrite' => true]))->outcome);
        self::assertSame(GateOutcome::Ask, $this->gate->decide($this->approval('device_mac_fs_delete', ['path' => 'a']))->outcome);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function approval(string $tool, array $arguments): PendingApproval
    {
        return new PendingApproval(1, $tool, 'label', 'summary', $arguments);
    }
}

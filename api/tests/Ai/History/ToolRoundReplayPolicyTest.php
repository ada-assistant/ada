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

namespace App\Tests\Ai\History;

use App\Ai\ConversationContext;
use App\Ai\History\ToolRoundReplayPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Enum\ConversationType;
use App\Privacy\PrivacyPolicy;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;

final class ToolRoundReplayPolicyTest extends TestCase
{
    public function testATurnIsReplayedWithItsToolsOnTheProviderThatRanIt(): void
    {
        self::assertTrue($this->allows('open', 'open'));
        self::assertTrue($this->allows('open', 'open-too'), 'another model of the same provider');
        self::assertTrue($this->allows('local', 'local'), 'a private turn on a private model');
        self::assertTrue($this->allows('open', 'native'), 'a private model may read what a public one did');
    }

    public function testAnotherProviderAModelThatIsGoneOrAScheduledChannelGetTheTextAlone(): void
    {
        self::assertFalse($this->allows('open', 'local'), 'call ids belong to the provider that issued them');
        self::assertFalse($this->allows('gone', 'open'));
        self::assertFalse($this->allows(null, 'open'));
        self::assertFalse($this->allows('open', 'open', scheduled: true));
    }

    public function testWhatAPrivateModelReadNeverReachesAPublicOne(): void
    {
        self::assertFalse($this->allows('local', 'local-public'));
    }

    // the Responses API refuses a function call without the reasoning item it came with
    public function testTheNativeOpenAiProviderNeverReplaysThem(): void
    {
        self::assertFalse($this->allows('responses', 'responses'));
    }

    private function allows(?string $rowTier, string $currentTier, bool $scheduled = false): bool
    {
        $row = ['options' => [], 'reasoning' => null, 'label' => 'x', 'description' => '', 'quota_multiplier' => 1.0, 'inline_memory' => true, 'vision' => false, 'is_default' => false];
        $tiers = new ConfiguredTiers([
            'open' => ['platform' => 'mistral', 'model' => 'm1', 'privacy' => 'public', 'is_default' => true] + $row,
            'open-too' => ['platform' => 'mistral', 'model' => 'm2', 'privacy' => 'public'] + $row,
            'native' => ['platform' => 'mistral', 'model' => 'm3', 'privacy' => 'private'] + $row,
            'local' => ['platform' => 'box', 'model' => 'l1', 'privacy' => 'private'] + $row,
            'local-public' => ['platform' => 'box', 'model' => 'l2', 'privacy' => 'public'] + $row,
            'responses' => ['platform' => 'oai', 'model' => 'o1', 'privacy' => 'public'] + $row,
        ]);
        $config = new StaticConfigStore(['platforms' => [
            'mistral' => ['type' => 'mistral', 'api_key' => 'k'],
            'box' => ['base_url' => 'http://127.0.0.1:8080', 'api_key' => ''],
            'oai' => ['type' => 'openai', 'api_key' => 'sk-test'],
        ]]);

        $conversation = (new Conversation())->setModel($currentTier);
        if ($scheduled) {
            $conversation->setType(ConversationType::SCHEDULED);
        }
        $context = new ConversationContext();
        $context->set($conversation);

        $policy = new ToolRoundReplayPolicy($tiers, $config, new PrivacyPolicy($context, new SubagentScope(), $tiers));

        return $policy->allows((new ChatMessage())->setModel($rowTier), $conversation);
    }
}

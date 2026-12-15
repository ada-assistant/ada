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

namespace App\Tests\Ai\Round;

use App\Ai\ConversationContext;
use App\Ai\Round\ModelToolFilterRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ModelToolFilterRoundProcessorTest extends TestCase
{
    public function testTheExcludedToolsAreDroppedAndTheOrderIsKept(): void
    {
        $round = $this->round(['web_fetch', 'image_generate', 'weather_forecast', 'video_generate']);

        $this->processor(['image_generate', 'video_generate'])->process($round);

        self::assertSame(['web_fetch', 'weather_forecast'], $this->names($round));
    }

    public function testAModelWithoutExclusionsKeepsEveryTool(): void
    {
        $round = $this->round(['web_fetch', 'image_generate']);

        $this->processor([])->process($round);

        self::assertSame(['web_fetch', 'image_generate'], $this->names($round));
    }

    public function testWithoutAConversationNothingIsExcluded(): void
    {
        $round = $this->round(['web_fetch', 'image_generate']);
        $context = new ConversationContext();

        (new ModelToolFilterRoundProcessor(new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers([]))))->process($round);

        self::assertSame(['web_fetch', 'image_generate'], $this->names($round));
    }

    public function testARoundWithoutToolsIsLeftAlone(): void
    {
        $round = new Round('gpt', new MessageBag(), ['temperature' => 0.3]);

        $this->processor(['image_generate'])->process($round);

        self::assertSame(['temperature' => 0.3], $round->getOptions());
    }

    /**
     * @param list<string> $excluded
     */
    private function processor(array $excluded): ModelToolFilterRoundProcessor
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setModel('t'));
        $row = [
            'platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public',
            'label' => 'T', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true,
            'inline_memory' => true, 'vision' => false, 'exclude_tools' => $excluded,
        ];

        return new ModelToolFilterRoundProcessor(new ActiveTierResolver($context, new SubagentScope(), new ConfiguredTiers(['t' => $row])));
    }

    /**
     * @param list<string> $names
     */
    private function round(array $names): Round
    {
        return new Round('gpt', new MessageBag(), [
            'tools' => array_map(static fn (string $name): Tool => new Tool(new ExecutionReference('Acme\\Tool'), $name, 'Does '.$name, null), $names),
        ]);
    }

    /**
     * @return list<string>
     */
    private function names(Round $round): array
    {
        /** @var list<Tool> $tools */
        $tools = $round->getOptions()['tools'];

        return array_map(static fn (Tool $tool): string => $tool->getName(), $tools);
    }
}

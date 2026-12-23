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

namespace App\Tests\Ai\InputProcessor;

use App\Ai\InputProcessor\TierInputProcessor;
use App\Ai\InputProcessor\TierSystemPromptInputProcessor;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\ConfiguredTiers;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class TierInputProcessorsTest extends TestCase
{
    private const string PROMPTS = __DIR__.'/../../../resources/prompt';

    public function testTheModelOfTheCallIsTheTiers(): void
    {
        $input = $this->input('small');
        (new TierInputProcessor($this->tiers()))->processInput($input);

        self::assertSame('small-1', $input->getModel());
    }

    public function testACallWithoutAKnownTierIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('without a configured tier');

        (new TierInputProcessor($this->tiers()))->processInput($this->input('gone'));
    }

    public function testEachTierReadsItsOwnPromptFile(): void
    {
        $processor = new TierSystemPromptInputProcessor($this->tiers(), self::PROMPTS);

        $standard = $this->input('standard');
        $processor->processInput($standard);
        $small = $this->input('small');
        $processor->processInput($small);

        self::assertSame(trim((string) file_get_contents(self::PROMPTS.'/assistant.md')), trim($this->system($standard)));
        self::assertSame(trim((string) file_get_contents(self::PROMPTS.'/assistant.compact.md')), trim($this->system($small)));
    }

    public function testAPromptAlreadyInTheBagIsLeftAlone(): void
    {
        $input = new Input('placeholder', new MessageBag(Message::forSystem('Already here.'), Message::ofUser('Hello')), [RoutingPlatform::TIER_OPTION => 'standard']);
        (new TierSystemPromptInputProcessor($this->tiers(), self::PROMPTS))->processInput($input);

        self::assertSame('Already here.', $this->system($input));
    }

    private function input(string $tier): Input
    {
        return new Input('placeholder', new MessageBag(Message::ofUser('Hello')), [RoutingPlatform::TIER_OPTION => $tier]);
    }

    private function system(Input $input): string
    {
        $content = $input->getMessageBag()->getSystemMessage()?->getContent();

        return \is_string($content) ? $content : (string) $content?->getTemplate();
    }

    private function tiers(): ConfiguredTiers
    {
        $row = ['platform' => 'p', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'x', 'description' => '', 'quota_multiplier' => 1.0, 'inline_memory' => true, 'vision' => false];

        return new ConfiguredTiers([
            'standard' => ['model' => 'big-1', 'is_default' => true] + $row,
            'small' => ['model' => 'small-1', 'is_default' => false, 'compact_prompt' => true] + $row,
        ]);
    }
}

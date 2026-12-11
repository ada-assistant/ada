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

namespace App\Tests\Ai\Context;

use App\Ai\Context\TokenEstimator;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;

final class TokenEstimatorTest extends TestCase
{
    private TokenEstimator $estimator;

    protected function setUp(): void
    {
        $this->estimator = new TokenEstimator();
    }

    public function testEstimatesPlainTextRoughlyByCharacterCount(): void
    {
        $message = new UserMessage(new Text(str_repeat('a', 300)));

        // ~300 chars / 3 chars-per-token + message overhead
        self::assertGreaterThanOrEqual(100, $this->estimator->estimateMessage($message));
        self::assertLessThan(300, $this->estimator->estimateMessage($message));
    }

    public function testEmptyMessageStillCountsFramingOverhead(): void
    {
        self::assertGreaterThan(0, $this->estimator->estimateMessage(new UserMessage()));
    }

    public function testToolCallContentContributesNameAndArguments(): void
    {
        $withArgs = new AssistantMessage(new ToolCall('call_1', 'web_fetch', ['url' => 'https://example.com/', 'timeout' => 30]));
        $withoutArgs = new AssistantMessage(new ToolCall('call_2', 'system_datetime', []));

        self::assertGreaterThan(
            $this->estimator->estimateMessage($withoutArgs),
            $this->estimator->estimateMessage($withArgs),
        );
    }

    public function testThinkingContentIsMeasuredLikeText(): void
    {
        $short = new AssistantMessage(new Thinking('a'));
        $long = new AssistantMessage(new Thinking(str_repeat('reasoning ', 200)));

        self::assertGreaterThan($this->estimator->estimateMessage($short), $this->estimator->estimateMessage($long));
    }

    public function testOpaqueContentFallsBackToAFixedCost(): void
    {
        $message = new UserMessage(new Image('data', 'image/png'));

        self::assertGreaterThan(100, $this->estimator->estimateMessage($message));
    }

    public function testToolCallMessageCountsItsResultText(): void
    {
        $toolCall = new ToolCall('call_1', 'rss_list_entries', []);
        $short = Message::ofToolCall($toolCall, 'ok');
        $long = Message::ofToolCall($toolCall, str_repeat('x', 3_000));

        self::assertGreaterThan($this->estimator->estimateMessage($short), $this->estimator->estimateMessage($long));
    }

    public function testEstimateBagSumsEveryMessage(): void
    {
        $a = new UserMessage(new Text('hello'));
        $b = new AssistantMessage(new Text('world'));
        $bag = new MessageBag($a, $b);

        self::assertSame(
            $this->estimator->estimateMessage($a) + $this->estimator->estimateMessage($b),
            $this->estimator->estimateBag($bag),
        );
    }

    public function testFromCharsRoundsUpConservatively(): void
    {
        self::assertGreaterThanOrEqual(1, $this->estimator->fromChars(0));
        self::assertGreaterThan(0, $this->estimator->fromChars(1));
    }
}

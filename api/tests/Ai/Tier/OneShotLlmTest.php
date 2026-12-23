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

namespace App\Tests\Ai\Tier;

use App\Ai\Tier\OneShotLlm;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

/**
 * The one-shot calls write titles and memory folds, whose whole point is a short, clean string —
 * a model that inlines its chain of thought must not have it end up in either.
 */
final class OneShotLlmTest extends TestCase
{
    private function llm(string $response, ?LoggerInterface $logger = null): OneShotLlm
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn(new TextResult($response));

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(
            new DeferredResult($converter, $this->createStub(RawResultInterface::class)),
        );

        return new OneShotLlm($platform, 'one-shot-model', logger: $logger);
    }

    public function testTheTokensOfACallReachItsMeter(): void
    {
        $result = new TextResult('Title');
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 120, completionTokens: 8, cachedTokens: 100));
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn($result);
        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturn(new DeferredResult($converter, $this->createStub(RawResultInterface::class)));
        $metered = [];

        new OneShotLlm($platform, 'm', meter: static function (int ...$tokens) use (&$metered): void {
            $metered = $tokens;
        })->invoke('title this');

        self::assertSame([120, 8, 100], $metered);
    }

    public function testThrowsWhenNoModelIsConfigured(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"advanced.memory.model"');

        (new OneShotLlm(null, null))->invoke('title this');
    }

    public function testStripsAnInlineThinkBlock(): void
    {
        self::assertSame('Weekly digest', $this->llm('<think>The user asked for…</think>Weekly digest')->invoke('title this'));
    }

    public function testStripsAThinkBlockSeparatedFromTheAnswerByBlankLines(): void
    {
        self::assertSame('Weekly digest', $this->llm("<think>reasoning</think>\n\nWeekly digest")->invoke('title this'));
    }

    // callers degrade cleanly on '': the title falls back to the user message, a fold no-ops
    public function testAnUnterminatedThinkBlockYieldsNothing(): void
    {
        self::assertSame('', $this->llm('<think>I never stop thinking')->invoke('title this'));
    }

    /**
     * The caller only ever sees '' and reports it as "the call may have failed", which sends you
     * looking at the network when the model simply never stopped thinking. Naming it here is the
     * difference between a five-minute fix and an afternoon.
     */
    public function testABudgetSpentEntirelyOnReasoningIsNamedInTheLog(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')
            ->with(self::stringContains('spent its whole budget reasoning'), self::anything());

        $this->llm('<think>I never stop thinking', $logger)->invoke('title this', 400);
    }

    /**
     * The other way to end up with '': the endpoint returned nothing at all. Reported distinctly,
     * because it points somewhere else entirely — the answer never left the server, rather than
     * being eaten here.
     */
    public function testAnEmptyCompletionIsNotBlamedOnThinking(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')
            ->with(self::stringContains('returned an empty completion'), self::anything());

        self::assertSame('', $this->llm('   ', $logger)->invoke('title this'));
    }

    public function testLeavesAPlainAnswerAlone(): void
    {
        self::assertSame('Weekly digest', $this->llm("  Weekly digest\n")->invoke('title this'));
    }

    /**
     * Captures what actually reaches the platform. Splitting the memory-extraction rules out of the
     * user turn is only worth anything if they travel as a real system message — on a small model,
     * an instruction sharing a turn with 3 000 chars of transcript reads as one more piece of
     * context.
     *
     * @param array<string, mixed> $modelOptions
     *
     * @return array{messages: list<MessageInterface>, options: array<string, mixed>}
     */
    private function capture(callable $call, array $modelOptions = []): array
    {
        $captured = ['messages' => [], 'options' => []];

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn(new TextResult('Weekly digest'));

        $platform = $this->createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(
            function (string $model, mixed $input, array $options = []) use (&$captured, $converter): DeferredResult {
                $captured = ['messages' => array_values($input->getMessages()), 'options' => $options];

                return new DeferredResult($converter, $this->createStub(RawResultInterface::class));
            },
        );

        $call(new OneShotLlm($platform, 'one-shot-model', $modelOptions));

        return $captured;
    }

    public function testTheSystemPromptTravelsAsASystemMessageBeforeTheUserOne(): void
    {
        $messages = $this->capture(
            static fn (OneShotLlm $llm) => $llm->invoke('the transcript', null, 'the rules'),
        )['messages'];

        self::assertCount(2, $messages);
        self::assertInstanceOf(SystemMessage::class, $messages[0]);
        self::assertInstanceOf(UserMessage::class, $messages[1]);
        self::assertSame('the rules', $messages[0]->getContent());
    }

    /** the three other callers pass no system message and must keep the bag they always had */
    public function testNoSystemMessageIsAddedWhenNoneIsGiven(): void
    {
        $messages = $this->capture(static fn (OneShotLlm $llm) => $llm->invoke('title this'))['messages'];

        self::assertCount(1, $messages);
        self::assertInstanceOf(UserMessage::class, $messages[0]);
    }

    /**
     * The whole point of the per-call layer: memory extraction pins a temperature of 0 without
     * dragging the conversation titles and memory folds sharing this model along with it.
     */
    public function testAPerCallOptionOverridesTheModelsOwn(): void
    {
        $options = $this->capture(
            static fn (OneShotLlm $llm) => $llm->invoke('extract', null, null, ['temperature' => 0]),
            ['temperature' => 0.3],
        )['options'];

        self::assertSame(0, $options['temperature']);
    }

    public function testTheCallersMaxTokensOutranksAPerCallOption(): void
    {
        $options = $this->capture(
            static fn (OneShotLlm $llm) => $llm->invoke('extract', 400, null, ['max_tokens' => 99]),
            ['max_tokens' => 12],
        )['options'];

        self::assertSame(400, $options['max_tokens']);
    }
}

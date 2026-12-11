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

namespace App\Tests\Ai\Reasoning;

use App\Ai\Reasoning\ThinkTagFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the inline `<think>` splitter. Deltas are pushed one by one on purpose: the
 * hard cases are all about a tag straddling two of them.
 */
final class ThinkTagFilterTest extends TestCase
{
    /**
     * @param list<string> $chunks
     *
     * @return array{text: string, reasoning: string}
     */
    private static function feed(ThinkTagFilter $filter, array $chunks): array
    {
        $text = '';
        $reasoning = '';

        foreach ($chunks as $chunk) {
            $split = $filter->push($chunk);
            $text .= $split['text'];
            $reasoning .= $split['reasoning'];
        }

        $flushed = $filter->finish();

        return ['text' => $text.$flushed['text'], 'reasoning' => $reasoning.$flushed['reasoning']];
    }

    public function testSplitsAThinkBlockFromTheAnswer(): void
    {
        $out = self::feed(new ThinkTagFilter(), ['<think>Let me check.</think>The answer.']);

        self::assertSame('The answer.', $out['text']);
        self::assertSame('Let me check.', $out['reasoning']);
    }

    public function testHandlesAnOpeningTagSplitAcrossDeltas(): void
    {
        $out = self::feed(new ThinkTagFilter(), ['<thi', 'nk>x</think>y']);

        self::assertSame('y', $out['text']);
        self::assertSame('x', $out['reasoning']);
    }

    public function testHandlesAClosingTagSplitAcrossDeltas(): void
    {
        $out = self::feed(new ThinkTagFilter(), ['<think>reason', 'ing</thi', 'nk>answer']);

        self::assertSame('answer', $out['text']);
        self::assertSame('reasoning', $out['reasoning']);
    }

    public function testPassesPlainTextThroughUntouched(): void
    {
        $out = self::feed(new ThinkTagFilter(), ['Hello ', 'world.']);

        self::assertSame('Hello world.', $out['text']);
        self::assertSame('', $out['reasoning']);
    }

    // a normal answer must not be held back: the first byte already rules an opener out
    public function testEmitsPlainTextOnTheVeryFirstPush(): void
    {
        $filter = new ThinkTagFilter();

        self::assertSame('Hello', $filter->push('Hello')['text']);
    }

    public function testSkipsWhitespaceBeforeTheOpeningTag(): void
    {
        $out = self::feed(new ThinkTagFilter(), ["\n  <think>t</think>answer"]);

        self::assertSame('answer', $out['text']);
        self::assertSame('t', $out['reasoning']);
    }

    public function testKeepsWhitespaceWhenNoTagFollowsIt(): void
    {
        $out = self::feed(new ThinkTagFilter(), [' Hello']);

        self::assertSame(' Hello', $out['text']);
    }

    public function testStripsWhitespaceBetweenTheClosingTagAndTheAnswer(): void
    {
        $out = self::feed(new ThinkTagFilter(), ["<think>t</think>\n\nThe answer."]);

        self::assertSame('The answer.', $out['text']);
    }

    public function testAnUnterminatedThinkBlockIsEntirelyReasoning(): void
    {
        $out = self::feed(new ThinkTagFilter(), ['<think>I never stop thinking']);

        self::assertSame('', $out['text']);
        self::assertSame('I never stop thinking', $out['reasoning']);
    }

    public function testAnIncompleteOpeningTagIsLiteralText(): void
    {
        // the whole stream was "<thi" — nothing ever opened, so it is just text
        $out = self::feed(new ThinkTagFilter(), ['<thi']);

        self::assertSame('<thi', $out['text']);
        self::assertSame('', $out['reasoning']);
    }

    public function testATagLikePrefixThatDivergesIsFlushedAsText(): void
    {
        $out = self::feed(new ThinkTagFilter(), ['<thanks for asking']);

        self::assertSame('<thanks for asking', $out['text']);
        self::assertSame('', $out['reasoning']);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function tagVariantProvider(): iterable
    {
        yield 'thinking' => ['<thinking>', '</thinking>'];
        yield 'pipe-delimited' => ['<|begin_of_thinking|>', '<|end_of_thinking|>'];
        yield 'mismatched pair' => ['<|begin_of_thinking|>', '</think>'];
        yield 'uppercase' => ['<THINK>', '</THINK>'];
    }

    #[DataProvider('tagVariantProvider')]
    public function testRecognisesEveryTagVariant(string $opener, string $closer): void
    {
        $out = self::feed(new ThinkTagFilter(), [$opener.'trace'.$closer.'answer']);

        self::assertSame('answer', $out['text']);
        self::assertSame('trace', $out['reasoning']);
    }

    // the buffer only grows while the head is an ambiguous opener prefix, so a long chunk of
    // prose is emitted whole on its own push rather than accumulating
    public function testALongPlainChunkIsNotBuffered(): void
    {
        $filter = new ThinkTagFilter();
        $long = str_repeat('a', 100_000);

        self::assertSame($long, $filter->push($long)['text']);
    }

    public function testResetReArmsDetectionAfterAToolCall(): void
    {
        $filter = new ThinkTagFilter();
        $filter->push('First round.');
        $filter->finish();
        $filter->reset();

        $out = self::feed($filter, ['<think>second round</think>done']);

        self::assertSame('done', $out['text']);
        self::assertSame('second round', $out['reasoning']);
    }

    public function testWithoutResetASecondRoundsThinkTagIsNotDetected(): void
    {
        // documents why AssistantStreamer re-arms the filter: once in passthrough it stays there
        $filter = new ThinkTagFilter();
        $filter->push('First round.');

        self::assertSame('<think>x</think>', $filter->push('<think>x</think>')['text']);
    }

    public function testFinishIsIdempotent(): void
    {
        $filter = new ThinkTagFilter();
        $filter->push('<think>held');

        self::assertSame('held', $filter->finish()['reasoning']);
        self::assertSame('', $filter->finish()['reasoning']);
    }

    public function testPushingAnEmptyChunkIsANoOp(): void
    {
        $filter = new ThinkTagFilter();

        self::assertSame(['text' => '', 'reasoning' => ''], $filter->push(''));
    }

    public function testSplitCompleteTextSeparatesBothParts(): void
    {
        $out = ThinkTagFilter::splitCompleteText('<think>x</think>Title');

        self::assertSame('Title', $out['text']);
        self::assertSame('x', $out['reasoning']);
    }

    public function testSplitCompleteTextYieldsNoTextForAnUnterminatedBlock(): void
    {
        $out = ThinkTagFilter::splitCompleteText('<think>never closed');

        self::assertSame('', $out['text']);
        self::assertSame('never closed', $out['reasoning']);
    }

    public function testSplitCompleteTextLeavesAPlainStringAlone(): void
    {
        self::assertSame('A conversation title', ThinkTagFilter::splitCompleteText('A conversation title')['text']);
    }
}

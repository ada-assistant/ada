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

namespace App\Tests\Memory;

use App\Entity\ChatMessage;
use App\Entity\ScheduledTaskRun;
use App\Memory\TranscriptRenderer;
use App\Schedule\TaskRunQuote;
use PHPUnit\Framework\TestCase;

/**
 * The extraction prompt is calibrated against this exact shape — including the space before the
 * colon — and instructs the model to ignore "Assistant : " lines as a source of facts. A change
 * here silently changes what the model believes it is reading.
 */
final class TranscriptRendererTest extends TestCase
{
    private static function makeMessage(string $role, string $content): ChatMessage
    {
        return (new ChatMessage())->setRole($role)->setContent($content);
    }

    public function testRendersRoleLabels(): void
    {
        $rendered = (new TranscriptRenderer())->render([
            self::makeMessage('user', 'Hello'),
            self::makeMessage('assistant', 'Hi there'),
        ], 500);

        $this->assertSame("User : Hello\nAssistant : Hi there", $rendered);
    }

    public function testAnAuthoredMessageKeepsItsAuthorAndIsBudgetedWithIt(): void
    {
        $renderer = new TranscriptRenderer();
        $message = self::makeMessage('user', 'Hello')->setAuthorName('Léa');

        $this->assertSame('User : [Léa] Hello', $renderer->render([$message], 500));
        $this->assertSame(mb_strlen('[Léa] Hello'), $renderer->lengthOf($message, 500));
    }

    public function testAnyNonUserRoleRendersAsAssistant(): void
    {
        $rendered = (new TranscriptRenderer())->render([self::makeMessage('system', 'Boot')], 500);

        $this->assertSame('Assistant : Boot', $rendered);
    }

    public function testTruncatesPerMessageNotOverall(): void
    {
        $rendered = (new TranscriptRenderer())->render([
            self::makeMessage('user', str_repeat('a', 50)),
            self::makeMessage('user', str_repeat('b', 50)),
        ], 10);

        // both rows survive; each is capped on its own
        $this->assertSame("User : aaaaaaaaaa\nUser : bbbbbbbbbb", $rendered);
    }

    public function testEmptyInputRendersEmptyString(): void
    {
        $this->assertSame('', (new TranscriptRenderer())->render([], 500));
    }

    /**
     * The extraction pass reads the assistant's lines only to disambiguate what the user meant, so
     * it gives them a much tighter cap. At a shared one, a chatty assistant ate the conversation's
     * whole budget and evicted the messages the pass exists to mine.
     */
    public function testTheAssistantCanBeGivenATighterCapThanTheUser(): void
    {
        $rendered = (new TranscriptRenderer())->render([
            self::makeMessage('user', str_repeat('a', 50)),
            self::makeMessage('assistant', str_repeat('b', 50)),
        ], 20, 5);

        $this->assertSame('User : '.str_repeat('a', 20)."\nAssistant : bbbbb", $rendered);
    }

    /** the fold still wants both roles at the same cap, and gets it by passing one argument */
    public function testASingleCapStaysSymmetric(): void
    {
        $rendered = (new TranscriptRenderer())->render([
            self::makeMessage('user', str_repeat('a', 50)),
            self::makeMessage('assistant', str_repeat('b', 50)),
        ], 10);

        $this->assertSame("User : aaaaaaaaaa\nAssistant : bbbbbbbbbb", $rendered);
    }

    /**
     * The one that matters: a caller budgeting a window off a different rule than the rendering
     * uses builds a budget that lies, and here it lies by advancing a watermark over content the
     * model was never served.
     */
    public function testLengthOfMatchesWhatRenderProduces(): void
    {
        $renderer = new TranscriptRenderer();

        foreach ([
            self::makeMessage('user', str_repeat('a', 50)),
            self::makeMessage('assistant', str_repeat('b', 50)),
            self::makeMessage('user', 'short'),
            self::makeMessage('assistant', 'ok'),
        ] as $message) {
            $role = 'user' === $message->getRole() ? 'User' : 'Assistant';
            $body = mb_substr($renderer->render([$message], 20, 5), mb_strlen("{$role} : "));

            $this->assertSame($renderer->lengthOf($message, 20, 5), mb_strlen($body));
        }
    }

    public function testAQuotedTaskResultNeverReachesTheTranscript(): void
    {
        $renderer = new TranscriptRenderer();
        $content = (new TaskRunQuote(new ScheduledTaskRun(), 'Price watch', new \DateTimeImmutable('2026-12-20T08:00:12+01:00'), 'The price is now 399 €'))->appendTo('Why did it drop?');
        $message = self::makeMessage('user', $content);

        $this->assertSame('User : Why did it drop?', $renderer->render([$message], 500));
        $this->assertSame(mb_strlen('Why did it drop?'), $renderer->lengthOf($message, 500));
        $this->assertSame('User : [Léa] Why did it drop?', $renderer->render([$message->setAuthorName('Léa')], 500));
    }
}

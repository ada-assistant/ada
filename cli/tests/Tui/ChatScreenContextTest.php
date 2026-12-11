<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\MonthlyUsage;
use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * The context gauge in the status bar, and what announces that the context changed.
 */
final class ChatScreenContextTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testAServerAnswerFillsTheGaugeAgainstTheServersBudget(): void
    {
        $h = $this->connected();
        $h->submit('hello');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '']);

        $h->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Hi', 'usage' => ['prompt_tokens' => 40_000, 'completion_tokens' => 90, 'cached_tokens' => 0, 'context_tokens' => 17_600]]);

        self::assertStringContainsString('⚠ ctx 18k/22k', $h->screen());
        self::assertCount(1, $h->session->calls('me'), 'the budget is asked once');

        $h->emit(['type' => 'turn_complete']);
        $h->submit('again');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's2', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 's2', 'content' => 'Ok', 'usage' => ['context_tokens' => 5_000]]);

        self::assertStringContainsString('ctx 5k/22k', $h->screen());
        self::assertCount(1, $h->session->calls('me'));
    }

    public function testAnAnswerWithoutUsageLeavesTheGaugeAlone(): void
    {
        $h = $this->connected();
        $h->submit('hello');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Hi']);

        self::assertStringNotContainsString('ctx', $h->screen());
        self::assertSame([], $h->session->calls('me'));
    }

    public function testAServerThatCannotSayItsBudgetStillShowsTheSize(): void
    {
        $h = $this->connected();
        $h->session->throwOn('me', new ApiProblemException(500, 'oops', 'down'));
        $h->submit('hello');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '']);

        $h->emit(['type' => 'assistant_final', 'stream_id' => 's1', 'content' => 'Hi', 'usage' => ['context_tokens' => 5_000]]);

        self::assertStringContainsString('ctx 5k ·', $h->screen());
    }

    public function testAResumedConversationShowsItsLastSize(): void
    {
        $h = $this->connected();
        $h->session->nextConversation = $this->snapshot(contextTokens: 5_000);

        $h->submit('/resume some-uuid');

        self::assertStringContainsString('ctx 5k/22k', $h->screen());
    }

    public function testAResumedConversationWithoutASizeShowsNoGauge(): void
    {
        $h = $this->connected();
        $h->session->nextConversation = $this->snapshot(contextTokens: null);

        $h->submit('/resume some-uuid');

        self::assertStringNotContainsString('ctx', $h->screen());
    }

    public function testAFoldAnnouncedByTheServerEmptiesTheGauge(): void
    {
        $h = $this->connected();
        $h->emit(['type' => 'assistant_start', 'stream_id' => 'g', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 'g', 'content' => 'Hi', 'usage' => ['context_tokens' => 3_000]]);
        self::assertStringContainsString('ctx 3k/22k', $h->screen());

        $h->emit(['type' => 'conversation_compacted', 'folded' => 6]);

        self::assertStringNotContainsString('ctx', $h->screen());
        self::assertStringContainsString('Older messages were folded into the conversation summary (6).', $h->screen());
    }

    public function testANewConversationStartsWithAnEmptyGauge(): void
    {
        $h = $this->connected();
        $h->emit(['type' => 'assistant_start', 'stream_id' => 'g', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 'g', 'content' => 'Hi', 'usage' => ['context_tokens' => 3_000]]);

        $h->submit('/new');

        self::assertStringNotContainsString('ctx', $h->screen());
    }

    public function testStatusReportsTheContextAndTheMonthlyUsage(): void
    {
        $h = $this->connected();
        $h->emit(['type' => 'assistant_start', 'stream_id' => 'g', 'content' => '']);
        $h->emit(['type' => 'assistant_final', 'stream_id' => 'g', 'content' => 'Hi', 'usage' => ['context_tokens' => 14_200]]);

        $h->submit('/status');

        self::assertStringContainsString('context: 14k / 22k tokens (last request)', $h->screen());
        self::assertStringContainsString('monthly usage: 120k / 1M in · 30k / 200k out, resets 2026-11-01', $h->screen());
    }

    private function snapshot(?int $contextTokens): ConversationSnapshot
    {
        return new ConversationSnapshot('some-uuid', 9, 'Chat', 'fast', null, 'private', 'jwt', ['topic'], [], [], contextTokens: $contextTokens);
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root)->connect();
        $h->session->me = new MeInfo('Ada', 'ada@example.test', 'MacBook', 'darwin-arm64', null, 22_000, new MonthlyUsage(120_000, 1_000_000, 30_000, 200_000, '2026-11-01T00:00:00+00:00'));

        return $h;
    }
}

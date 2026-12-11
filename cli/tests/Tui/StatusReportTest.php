<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\MonthlyUsage;
use Ada\Cli\Tui\StatusReport;
use PHPUnit\Framework\TestCase;

final class StatusReportTest extends TestCase
{
    public function testConnectedReportNamesEverything(): void
    {
        $markdown = (new StatusReport(
            root: '/work/project',
            readOnly: true,
            tools: ['fs_list', 'fs_read'],
            tier: 'expert',
            tierIsPublic: false,
            turnInFlight: true,
            server: 'https://ada.example.org',
            deviceSlug: 'macbook',
            me: new MeInfo('Ada Lovelace', 'ada@example.org', 'MacBook', 'darwin-arm64', null),
            conversation: new ConversationSnapshot('uuid-1', 1, 'Refactor', null, null, 'private', 'j', [], [], []),
        ))->toMarkdown();

        foreach (['- server: ada.example.org', '- device: MacBook (darwin-arm64)', '- user: Ada Lovelace', '- tier: expert (private)', '- root: /work/project', '- tools: fs_list, fs_read (read-only)', '- conversation: Refactor (uuid-1)', '- turn: running'] as $line) {
            self::assertStringContainsString($line, $markdown);
        }
        self::assertStringNotContainsString('upgrade', $markdown);
    }

    public function testTheContextAndTheMonthlyUsageAreReported(): void
    {
        $markdown = (new StatusReport(
            '/w',
            false,
            [],
            'expert',
            false,
            false,
            'https://ada.example.org',
            'macbook',
            new MeInfo('Ada', 'a@b.c', 'MacBook', 'linux', null, 22_000, new MonthlyUsage(120_000, 1_000_000, 30_000, 200_000, '2026-11-01T00:00:00+00:00')),
            conversation: new ConversationSnapshot('uuid-1', 1, 'Refactor', null, null, 'private', 'j', [], [], []),
            contextUsed: 14_200,
            contextBudget: 22_000,
        ))->toMarkdown();

        self::assertStringContainsString('- context: 14k / 22k tokens (last request)', $markdown);
        self::assertStringContainsString('- monthly usage: 120k / 1M in · 30k / 200k out, resets 2026-11-01', $markdown);
    }

    public function testWithoutACeilingOrAnyUsageTheLinesSayLess(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'expert', false, false, 'https://ada.example.org', 'macbook', new MeInfo('Ada', 'a@b.c', 'MacBook', 'linux', null), contextUsed: 900))->toMarkdown();

        self::assertStringContainsString('- context: 900 tokens (last request)', $markdown);
        self::assertStringNotContainsString('monthly usage', $markdown);
    }

    public function testAResetDateThatIsNotADateIsLeftOut(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'expert', false, false, 'https://ada.example.org', 'macbook', new MeInfo('Ada', 'a@b.c', 'MacBook', 'linux', null, null, new MonthlyUsage(1, 2, 3, 4, "x\e[31mred"))))->toMarkdown();

        self::assertStringContainsString('- monthly usage: 1 / 2 in · 3 / 4 out', $markdown);
        self::assertStringNotContainsString('resets', $markdown);
        self::assertStringNotContainsString("\e", $markdown);
    }

    public function testDisconnectedReportStillSaysWhatItKnows(): void
    {
        $markdown = (new StatusReport('/work/project', false, [], 'default', false, false))->toMarkdown();

        self::assertStringContainsString('not connected — type /login', $markdown);
        self::assertStringContainsString('- tools: none', $markdown);
        self::assertStringContainsString('- root: /work/project', $markdown);
        self::assertStringNotContainsString('conversation', $markdown);
        self::assertStringNotContainsString('- user', $markdown);
    }

    public function testAFailedWhoAmIIsReportedNotThrown(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'default', false, false, 'https://ada.example.org', 'macbook', meProblem: 'timeout'))->toMarkdown();

        self::assertStringContainsString('- device: macbook', $markdown);
        self::assertStringContainsString('- user: unavailable (timeout)', $markdown);
    }

    public function testAnAvailableUpdateIsMentionedNextToTheVersion(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'default', false, false, version: '1.0.0', availableUpdate: '1.2.0'))->toMarkdown();

        self::assertStringContainsString('- version: 1.0.0 (v1.2.0 is available — run `ada --update`)', $markdown);
    }

    public function testADevelopmentBuildIsNeverWarned(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'default', false, false, 'https://ada.example.org', 'macbook', new MeInfo(null, 'a@b.c', '', 'linux', '99.0.0'), version: '0.0.0-dev'))->toMarkdown();

        self::assertStringNotContainsString('requires ada-cli', $markdown);
    }

    public function testAnOutdatedCliGetsAWarning(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'default', false, false, 'https://ada.example.org', 'macbook', new MeInfo(null, 'a@b.c', '', 'linux', '99.0.0'), version: '1.0.0'))->toMarkdown();

        self::assertStringContainsString('requires ada-cli 99.0.0 or newer (running 1.0.0)', $markdown);
        self::assertStringContainsString('ada --update', $markdown);
        self::assertStringContainsString('- device: macbook (linux)', $markdown);
        self::assertStringContainsString('- user: a@b.c', $markdown);
    }

    public function testAConversationWithoutATitleIsUntitled(): void
    {
        $markdown = (new StatusReport('/w', false, [], 'default', false, false, 'https://ada.example.org', 'm', conversation: new ConversationSnapshot('u-2', 2, null, null, null, 'private', 'j', [], [], [])))->toMarkdown();

        self::assertStringContainsString('- conversation: untitled (u-2)', $markdown);
        self::assertStringContainsString('- turn: idle', $markdown);
    }
}

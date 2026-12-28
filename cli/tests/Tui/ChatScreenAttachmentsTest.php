<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenAttachmentsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==';

    public function testAttachShowsAStatusLineThatSendingEmpties(): void
    {
        $h = $this->connected();
        self::assertStringNotContainsString('attached', $h->screen());

        $h->submit('/attach notes.csv');
        self::assertStringContainsString('1 file attached: notes.csv', $h->screen());

        $h->submit('/attach "my report.txt"');
        self::assertStringContainsString('2 files attached: notes.csv, my report.txt', $h->screen());

        $h->submit('what do they say?');

        self::assertSame(['notes.csv', 'my report.txt'], array_map(static fn ($a): string => $a->name, $h->session->attachmentsSent[0]));
        self::assertSame('what do they say?', $h->session->calls('startConversation')[0][0] ?? null);
        self::assertStringNotContainsString('files attached', $h->screen());

        $h->emit(['type' => 'turn_complete'])->tick();
        $h->submit('and now?');
        self::assertSame([], $h->session->attachmentsSent[1]);
    }

    public function testASecretIsRefusedAndNothingWaits(): void
    {
        $h = $this->connected();

        $h->submit('/attach .env');

        self::assertStringContainsString('refused by local policy', $h->screen());
        self::assertStringNotContainsString('attached', $h->screen());
    }

    public function testClearDropsTheWaitingFiles(): void
    {
        $h = $this->connected();
        $h->submit('/attach notes.csv');

        $h->submit('/attach clear');
        $h->submit('hello');

        self::assertSame([], $h->session->attachmentsSent[0]);
        self::assertStringNotContainsString('attached', $h->screen());
    }

    public function testAttachWithoutAnArgumentListsWhatWaits(): void
    {
        $h = $this->connected();
        self::assertStringContainsString('Usage', $h->submit('/attach')->screen());

        $h->submit('/attach notes.csv');
        self::assertStringContainsString('Waiting for your next message', $h->submit('/attach')->screen());
    }

    public function testAFailedSendKeepsTheFilesAndHandsTheDraftBack(): void
    {
        $h = $this->connected();
        $h->submit('/attach notes.csv');
        $h->session->throwOn('startConversation', new \RuntimeException('server unavailable'));

        $h->submit('please read');

        self::assertStringContainsString('Error sending your message', $h->screen());
        self::assertStringContainsString('1 file attached: notes.csv', $h->screen());
        self::assertStringContainsString('please read', $h->screen());
    }

    public function testAFailedSendWithoutFilesHandsTheDraftBackToo(): void
    {
        $h = $this->connected();
        $h->session->throwOn('startConversation', new \RuntimeException('server unavailable'));

        $h->submit('a long question nobody wants to type twice');
        // the draft is back in the input: Enter alone sends it again
        $h->enter();

        self::assertSame(array_fill(0, 2, ['a long question nobody wants to type twice', null]), $h->session->calls('startConversation'));
    }

    public function testAnImageStaysHomeWhenTheTierCannotSee(): void
    {
        $h = $this->connected();
        $h->session->tiers = [new Tier('blind', 'Blind', '', true, 'private', [], false)];
        $h->submit('/attach shot.png');

        $h->submit('look at this');

        self::assertSame([], $h->session->calls('startConversation'));
        self::assertStringContainsString('cannot read images', $h->screen());
        self::assertStringContainsString('1 file attached: shot.png', $h->screen());
    }

    public function testFilesStayHomeWhenTheTierIsNotPrivate(): void
    {
        $h = $this->connected();
        $h->session->tiers = [new Tier('open', 'Open', '', true, 'public', [], true)];
        $h->submit('/attach notes.csv');

        $h->submit('read it');

        self::assertSame([], $h->session->calls('startConversation'));
        self::assertStringContainsString('not private', $h->screen());
        self::assertStringContainsString('1 file attached: notes.csv', $h->screen());
    }

    public function testAStoredTierTheServerNoLongerOffersFallsBackToItsDefault(): void
    {
        $h = $this->connected();
        $h->runtime->settings->setDefaultTier('gone');
        $h->session->tiers = [new Tier('open', 'Open', '', true, 'public', [], true)];
        $h->submit('/attach notes.csv');

        $h->submit('read it');

        self::assertSame([], $h->session->calls('startConversation'));
        self::assertStringContainsString('not private', $h->screen());
    }

    public function testTheLimitsOfTheServerAreAskedOnceAndApplied(): void
    {
        $h = $this->connected();
        $h->session->me = new \Ada\Cli\Api\Dto\MeInfo('Ada', 'ada@example.test', 'dev', 'darwin', null, null, null, new \Ada\Cli\Api\Dto\UploadLimits(4, 5, 100));

        $h->submit('/attach notes.csv');

        self::assertStringContainsString('limit for one file', $h->screen());
    }

    public function testTheFilesPassedOnTheCommandLineWaitForTheFirstMessage(): void
    {
        $h = $this->connected();

        $h->screen->requestAttachments(['notes.csv', '.env']);

        self::assertStringContainsString('1 file attached: notes.csv', $h->screen());
        self::assertStringContainsString('refused by local policy', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/notes.csv', "a,b\n1,2");
        file_put_contents($this->root.'/my report.txt', 'hello');
        file_put_contents($this->root.'/shot.png', base64_decode(self::PNG));
        file_put_contents($this->root.'/.env', 'SECRET=1');

        return TuiHarness::boot($this->root)->connect();
    }
}

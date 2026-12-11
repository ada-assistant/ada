<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Auth\InteractiveLogin;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tui\Login\LoginFlowController;
use Ada\Cli\Tui\Login\LoginStep;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LoginFlowControllerTest extends TestCase
{
    private const string DEVICE_CODE = '{"device_code":"dc","user_code":"WDJB-MJHT","verification_uri":"https://ada.example.org/devices/verify","verification_uri_complete":"https://ada.example.org/devices/verify?user_code=WDJBMJHT","expires_in":600,"interval":5}';

    /** @var list<string> */
    private array $said = [];

    /** @var list<string|null> */
    private array $activity = [];

    private FrozenClock $clock;

    public function testWithoutAServerItAsksForOneAndStaysActive(): void
    {
        $flow = $this->flow([]);

        self::assertSame(LoginStep::NeedsServer, $flow->begin(null));
        self::assertTrue($flow->isActive());
        self::assertStringContainsString('No server configured', $this->said[0]);
        self::assertNull($flow->server());
    }

    public function testARejectedServerExplainsWhyAndAsksAgain(): void
    {
        $flow = $this->flow([]);
        $flow->begin(null);

        self::assertSame(LoginStep::NeedsServer, $flow->provideServer('http://ada.example.org'));

        self::assertCount(3, $this->said);
        self::assertStringContainsString('No server configured', $this->said[2]);
        self::assertNull($flow->server());
    }

    public function testStartingShowsTheCodeAndWaits(): void
    {
        $flow = $this->flow([new MockResponse(self::DEVICE_CODE)]);

        self::assertSame(LoginStep::Started, $flow->begin('https://ada.example.org'));

        self::assertSame('https://ada.example.org', $flow->server());
        self::assertStringContainsString('WDJB-MJHT', $this->said[0]);
        self::assertSame(['Waiting for approval…'], $this->activity);
    }

    public function testAFailedStartKeepsTheServerAndEndsTheFlow(): void
    {
        $flow = $this->flow([new MockResponse('nope', ['http_code' => 500])]);

        self::assertSame(LoginStep::Failed, $flow->begin('https://ada.example.org'));

        self::assertFalse($flow->isActive());
        self::assertSame('https://ada.example.org', $flow->server());
        self::assertStringContainsString('Could not start the login flow', $this->said[0]);
    }

    public function testApprovalYieldsCredentialsAndEndsTheFlow(): void
    {
        $flow = $this->flow([
            new MockResponse(self::DEVICE_CODE),
            new MockResponse('{"access_token":"ada_tok","device":{"public_id":"pub","slug":"laptop"}}'),
        ]);
        $flow->begin('https://ada.example.org');
        $this->clock->advance(6);

        $credentials = $flow->pump();

        self::assertNotNull($credentials);
        self::assertSame('ada_tok', $credentials->token);
        self::assertFalse($flow->isActive());
        self::assertNull(end($this->activity));
    }

    public function testATransportErrorBacksOffForFiveSeconds(): void
    {
        $polls = 0;
        $flow = $this->flow([
            new MockResponse(self::DEVICE_CODE),
            static function () use (&$polls): never {
                ++$polls;

                throw new \RuntimeException('network down');
            },
            static function () use (&$polls): MockResponse {
                ++$polls;

                return new MockResponse('{"error":"authorization_pending"}', ['http_code' => 400]);
            },
        ]);
        $flow->begin('https://ada.example.org');
        $this->clock->advance(6);

        self::assertNull($flow->pump());
        self::assertSame(1, $polls);
        self::assertSame('Waiting for approval… (connection issue, retrying)', end($this->activity));

        $this->clock->advance(4.9);
        $flow->pump();
        self::assertSame(1, $polls, 'still backing off');

        $this->clock->advance(0.2);
        $flow->pump();
        self::assertSame(2, $polls);
        self::assertTrue($flow->isActive());
    }

    public function testADeniedFlowSaysSoAndEnds(): void
    {
        $flow = $this->flow([
            new MockResponse(self::DEVICE_CODE),
            new MockResponse('{"error":"access_denied"}', ['http_code' => 400]),
        ]);
        $flow->begin('https://ada.example.org');
        $this->clock->advance(6);

        self::assertNull($flow->pump());

        self::assertFalse($flow->isActive());
        self::assertNull(end($this->activity));
        self::assertNotSame([], $this->said);
    }

    public function testCancelEndsTheFlowAndStopsTheIndicator(): void
    {
        $flow = $this->flow([new MockResponse(self::DEVICE_CODE)]);
        $flow->begin('https://ada.example.org');

        $flow->cancel();

        self::assertFalse($flow->isActive());
        self::assertNull(end($this->activity));
        self::assertNull($flow->pump());
    }

    /**
     * @param list<MockResponse|callable> $responses
     */
    private function flow(array $responses): LoginFlowController
    {
        $this->said = [];
        $this->activity = [];
        // InteractiveLogin::start() stamps its deadlines from the real clock: start from there
        $this->clock = new FrozenClock(microtime(true));
        $client = new MockHttpClient($responses);

        return new LoginFlowController(
            $this->clock,
            insecure: false,
            say: function (string $line): void {
                $this->said[] = $line;
            },
            activity: function (?string $message): void {
                $this->activity[] = $message;
            },
            openBrowser: false,
            loginFactory: static fn (): InteractiveLogin => new InteractiveLogin($client),
        );
    }
}

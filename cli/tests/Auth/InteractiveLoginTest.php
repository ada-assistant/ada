<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Auth;

use Ada\Cli\Auth\DeviceFlowDeniedException;
use Ada\Cli\Auth\DeviceFlowExpiredException;
use Ada\Cli\Auth\InteractiveLogin;
use Ada\Cli\Auth\LoginStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class InteractiveLoginTest extends TestCase
{
    private const string DEVICE_CODE_RESPONSE = <<<'JSON'
        {
            "device_code": "the-device-code",
            "user_code": "WDJB-MJHT",
            "verification_uri": "https://ada.example.org/devices/verify",
            "verification_uri_complete": "https://ada.example.org/devices/verify?user_code=WDJBMJHT",
            "expires_in": 600,
            "interval": 5
        }
        JSON;

    public function testSetServerRejectsAPlainHttpNonLocalServer(): void
    {
        $login = new InteractiveLogin();

        self::assertFalse($login->setServer('http://ada.example.org'));
        self::assertSame(LoginStatus::Failed, $login->status());
        self::assertNotNull($login->error());
    }

    public function testSetServerAcceptsHttps(): void
    {
        $login = new InteractiveLogin();

        self::assertTrue($login->setServer('https://ada.example.org'));
        self::assertSame(LoginStatus::NeedsServer, $login->status());
        self::assertNull($login->error());
    }

    public function testStartRequestsADeviceCodeAndAwaitsApproval(): void
    {
        $login = new InteractiveLogin(new MockHttpClient([new MockResponse(self::DEVICE_CODE_RESPONSE)]));
        $login->setServer('https://ada.example.org');

        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        self::assertSame(LoginStatus::AwaitingApproval, $login->status());
        self::assertSame('WDJB-MJHT', $login->userCode());
        self::assertSame('https://ada.example.org/devices/verify', $login->verificationUri());
    }

    public function testOpenBrowserReturnsFalseBeforeADeviceCodeWasRequested(): void
    {
        $login = new InteractiveLogin();

        self::assertFalse($login->openBrowser());
    }

    public function testOnlyAPageOfTheServerIsHandedToTheSystemOpener(): void
    {
        self::assertTrue(InteractiveLogin::isPageOf('https://ada.example.org/devices/verify?user_code=WDJBMJHT', 'https://ada.example.org'));
        self::assertTrue(InteractiveLogin::isPageOf('http://localhost:8000/devices/verify', 'http://localhost:8000'));

        foreach (['-aCalculator', 'file:///tmp/x.command', '/tmp/x.command', 'https://evil.example/devices/verify', 'http://ada.example.org/devices/verify', 'https://ada.example.org:8443/x', 'javascript:alert(1)', ''] as $uri) {
            self::assertFalse(InteractiveLogin::isPageOf($uri, 'https://ada.example.org'), $uri);
        }
    }

    public function testPollIsANoOpBeforeTheNextPollIsDue(): void
    {
        $login = new InteractiveLogin(new MockHttpClient([new MockResponse(self::DEVICE_CODE_RESPONSE)]));
        $login->setServer('https://ada.example.org');
        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        // no MockResponse queued beyond the device-code one — a network call here would throw
        self::assertNull($login->poll(microtime(true)));
        self::assertSame(LoginStatus::AwaitingApproval, $login->status());
    }

    public function testPollReturnsCredentialsAfterAuthorizationPending(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse(self::DEVICE_CODE_RESPONSE),
            new MockResponse(json_encode(['error' => 'authorization_pending'], \JSON_THROW_ON_ERROR), ['http_code' => 400]),
            new MockResponse(json_encode([
                'access_token' => 'ada_the-token',
                'token_type' => 'Bearer',
                'device' => ['public_id' => 'device-uuid', 'slug' => 'my-laptop', 'name' => 'My laptop'],
            ], \JSON_THROW_ON_ERROR)),
        ]);

        $login = new InteractiveLogin($httpClient);
        $login->setServer('https://ada.example.org');
        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        $now = microtime(true);

        self::assertNull($login->poll($now + 5)); // authorization_pending
        self::assertNull($login->poll($now + 6)); // not due yet

        $credentials = $login->poll($now + 10);

        self::assertNotNull($credentials);
        self::assertSame('ada_the-token', $credentials->token);
        self::assertSame('my-laptop', $credentials->slug);
        self::assertSame('device-uuid', $credentials->devicePublicId);
        self::assertSame('https://ada.example.org', $credentials->server);
        self::assertSame(LoginStatus::Connected, $login->status());
    }

    public function testPollRecoversFromSlowDown(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse(self::DEVICE_CODE_RESPONSE),
            new MockResponse(json_encode(['error' => 'slow_down'], \JSON_THROW_ON_ERROR), ['http_code' => 400]),
            new MockResponse(json_encode([
                'access_token' => 'ada_the-token',
                'device' => ['public_id' => 'id', 'slug' => 'slug', 'name' => 'name'],
            ], \JSON_THROW_ON_ERROR)),
        ]);

        $login = new InteractiveLogin($httpClient);
        $login->setServer('https://ada.example.org');
        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        $now = microtime(true);

        self::assertNull($login->poll($now + 5)); // slow_down -> interval becomes 10
        self::assertNull($login->poll($now + 10)); // still within the widened interval

        $credentials = $login->poll($now + 15);

        self::assertNotNull($credentials);
        self::assertSame('ada_the-token', $credentials->token);
    }

    public function testPollThrowsWhenDenied(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse(self::DEVICE_CODE_RESPONSE),
            new MockResponse(json_encode(['error' => 'access_denied'], \JSON_THROW_ON_ERROR), ['http_code' => 400]),
        ]);

        $login = new InteractiveLogin($httpClient);
        $login->setServer('https://ada.example.org');
        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        $this->expectException(DeviceFlowDeniedException::class);

        try {
            $login->poll(microtime(true) + 5);
        } finally {
            self::assertSame(LoginStatus::Failed, $login->status());
        }
    }

    public function testPollThrowsWhenTheServerReportsExpiry(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse(self::DEVICE_CODE_RESPONSE),
            new MockResponse(json_encode(['error' => 'expired_token'], \JSON_THROW_ON_ERROR), ['http_code' => 400]),
        ]);

        $login = new InteractiveLogin($httpClient);
        $login->setServer('https://ada.example.org');
        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        $this->expectException(DeviceFlowExpiredException::class);
        $login->poll(microtime(true) + 5);
    }

    public function testPollThrowsImmediatelyWhenTheLocalDeadlineHasAlreadyPassed(): void
    {
        $httpClient = new MockHttpClient([new MockResponse(json_encode([
            'device_code' => 'the-device-code',
            'user_code' => 'WDJB-MJHT',
            'verification_uri' => 'https://ada.example.org/devices/verify',
            'verification_uri_complete' => 'https://ada.example.org/devices/verify?user_code=WDJBMJHT',
            'expires_in' => -1,
            'interval' => 1,
        ], \JSON_THROW_ON_ERROR))]);

        $login = new InteractiveLogin($httpClient);
        $login->setServer('https://ada.example.org');
        $login->start('my-laptop', 'darwin-arm64', '1.0.0');

        $this->expectException(DeviceFlowExpiredException::class);
        // no further MockResponse queued — the deadline check must trip before any network call
        $login->poll(microtime(true));
    }
}

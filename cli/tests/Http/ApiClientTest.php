<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Http;

use Ada\Cli\Http\ApiClient;
use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Http\UpgradeRequiredException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ApiClientTest extends TestCase
{
    public function testRefusesAPlainHttpNonLocalServer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ApiClient('http://ada.example.org');
    }

    public function testAcceptsPlainHttpOnLocalhost(): void
    {
        $client = new ApiClient('http://localhost:8080');

        self::assertSame('http://localhost:8080', $client->getServer());
    }

    public function testAcceptsHttps(): void
    {
        $client = new ApiClient('https://ada.example.org');

        self::assertSame('https://ada.example.org', $client->getServer());
    }

    public function testTheSessionIdTravelsOnEveryRequestWhenGiven(): void
    {
        $headers = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers): MockResponse {
            $headers[] = $options['normalized_headers']['x-ada-session'][0] ?? null;

            return new MockResponse('{}');
        });

        $with = new ApiClient('https://ada.example.org', 't', $http, sessionId: 'sid-1');
        $with->get('/api/cli/me');
        $with->post('/api/cli/heartbeat', []);
        (new ApiClient('https://ada.example.org', 't', $http))->get('/api/cli/me');

        self::assertSame(['X-Ada-Session: sid-1', 'X-Ada-Session: sid-1', null], $headers);
    }

    public function testThrowsSessionRevokedOn401(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 401])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        $this->expectException(SessionRevokedException::class);
        $client->get('/api/cli/me');
    }

    public function testThrowsUpgradeRequiredOn426(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 426])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        $this->expectException(UpgradeRequiredException::class);
        $client->get('/api/cli/me');
    }

    public function testA426TellsTheUserHowToUpgrade(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 426])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        try {
            $client->get('/api/cli/me');
            self::fail('expected an UpgradeRequiredException');
        } catch (UpgradeRequiredException $e) {
            self::assertStringContainsString('ada --update', $e->getMessage());
        }
    }

    public function testADevelopmentBuildIgnoresTheMinimumVersionTheServerAdvertises(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('{"ok":true}', [
            'response_headers' => ['X-Ada-Cli-Min-Version' => '99.0.0'],
        ])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        self::assertSame(['ok' => true], $client->get('/api/cli/me'));
    }

    public function testAuthorizationPendingIsReturnedAsDataNotAnException(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('{"error":"authorization_pending"}', ['http_code' => 400]),
        ]);
        $client = new ApiClient('https://ada.example.org', null, $httpClient);

        $data = $client->post('/api/cli/device/token', ['grant_type' => 'x', 'device_code' => 'y']);

        self::assertSame('authorization_pending', $data['error']);
    }

    public function testAProblemJsonErrorThrowsWithItsCodeAndDetail(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('{"status":429,"detail":"Too Many Requests","code":"too_many_requests"}', [
            'http_code' => 429,
            'response_headers' => ['Content-Type' => 'application/problem+json'],
        ])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        try {
            $client->post('/api/cli/conversations', ['message' => 'hi']);
            self::fail('A problem+json answer must throw.');
        } catch (ApiProblemException $e) {
            self::assertSame(429, $e->status);
            self::assertSame('too_many_requests', $e->problemCode);
            self::assertSame('Too Many Requests', $e->getMessage());
        }
    }

    public function testAProblemJsonServerErrorAlsoThrowsTheTypedException(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('{"status":500,"code":"server_error"}', [
            'http_code' => 500,
            'response_headers' => ['Content-Type' => 'application/problem+json'],
        ])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        $this->expectException(ApiProblemException::class);
        $client->get('/api/cli/me');
    }

    public function testAGenuineServerErrorThrows(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('boom', ['http_code' => 500])]);
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        $this->expectException(\RuntimeException::class);
        $client->get('/api/cli/me');
    }

    public function testInsecureDisablesCertificateVerification(): void
    {
        $recorder = new RecordingHttpClient(new MockHttpClient([new MockResponse('{}')]));
        new ApiClient('https://ada.example.org', client: $recorder, insecure: true);

        self::assertFalse($recorder->lastOptions['verify_peer']);
        self::assertFalse($recorder->lastOptions['verify_host']);
    }

    public function testSecureByDefaultLeavesCertificateVerificationUntouched(): void
    {
        $recorder = new RecordingHttpClient(new MockHttpClient([new MockResponse('{}')]));
        new ApiClient('https://ada.example.org', client: $recorder);

        self::assertArrayNotHasKey('verify_peer', $recorder->lastOptions);
        self::assertArrayNotHasKey('verify_host', $recorder->lastOptions);
    }

    public function testAPostLaterAnswersOnlyOnceTheServerHas(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = [$method, $url, $options['timeout'] ?? null];

            return new MockResponse(['', '{"folded":', '2}'], ['response_headers' => ['content-type' => 'application/json']]);
        });
        $client = new ApiClient('https://ada.example.org', 'ada_token', $httpClient);

        $call = $client->postLater('/api/cli/conversations/u/compact', [], 300.0);

        self::assertSame(['POST', 'https://ada.example.org/api/cli/conversations/u/compact', 300.0], $captured);
        $result = null;
        for ($i = 0; $i < 10 && null === $result; ++$i) {
            $result = $call->poll();
        }
        self::assertSame(['folded' => 2], $result);
    }

    public function testAPostLaterReadsAProblemLikeAnyOtherCall(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('{"code":"turn_in_progress","detail":"A turn is running."}', ['http_code' => 409, 'response_headers' => ['content-type' => 'application/problem+json']])]);
        $call = (new ApiClient('https://ada.example.org', 'ada_token', $httpClient))->postLater('/x', [], 5.0);

        $this->expectException(ApiProblemException::class);
        $this->expectExceptionMessage('A turn is running.');
        for ($i = 0; $i < 10; ++$i) {
            $call->poll();
        }
    }

    public function testAPostLaterOn401MeansTheSessionIsRevoked(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 401])]);
        $call = (new ApiClient('https://ada.example.org', 'ada_token', $httpClient))->postLater('/x', [], 5.0);

        $this->expectException(SessionRevokedException::class);
        for ($i = 0; $i < 10; ++$i) {
            $call->poll();
        }
    }
}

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

namespace App\Tests\Tool\Web;

use App\Ai\Citation\CitationRegistry;
use App\Http\ArticleExtractor;
use App\Tool\Web\WebFetchTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class WebFetchToolTest extends TestCase
{
    private function makeTool(?HttpClientInterface $client = null): WebFetchTool
    {
        return new WebFetchTool(
            $client ?? new NoPrivateNetworkHttpClient(new MockHttpClient(static fn (): MockResponse => throw new \LogicException('No request expected.'))),
            new ArticleExtractor(new NullLogger()),
            new CitationRegistry(),
        );
    }

    // --- Schema / protocol guards ---

    public function testRejectsHttpUrl(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Only HTTPS');

        $this->makeTool()('http://example.com/');
    }

    public function testRejectsFtpUrl(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Only HTTPS');

        $this->makeTool()('ftp://example.com/file.txt');
    }

    // --- SSRF guards (private / reserved IP ranges) ---

    public function testRejectsLoopbackIpv4(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://127.0.0.1/');
    }

    public function testRejectsLoopbackIpv4AltRange(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://127.0.0.2/');
    }

    public function testRejectsPrivateClassC(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://192.168.1.1/admin');
    }

    public function testRejectsPrivateClassA(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://10.0.0.1/secret');
    }

    public function testRejectsPrivateClassB(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://172.16.0.1/internal');
    }

    public function testRejectsAwsMetadataIp(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://169.254.169.254/latest/meta-data/');
    }

    public function testRejectsIpv6Loopback(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('private or reserved');

        $this->makeTool()('https://[::1]/');
    }

    // --- Happy path with mocked HTTP client ---

    public function testExtractsReadableTextFromHtmlByDefault(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = [$method, $url];

            return new MockResponse('<html><body><p>OK</p></body></html>', ['response_headers' => ['content-type' => 'text/html; charset=utf-8']]);
        });

        $result = $this->makeTool($client)('https://1.1.1.1/');
        $this->assertSame([['GET', 'https://1.1.1.1/']], $requested);

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertSame(200, $data['status']);
        $this->assertSame('OK', $data['body']);
        $this->assertFalse($data['truncated']);
    }

    public function testASuccessfulFetchIsNumberedForCitationButAnErrorIsNot(): void
    {
        $ok = $this->createStub(ResponseInterface::class);
        $ok->method('getStatusCode')->willReturn(200);
        $ok->method('getHeaders')->willReturn(['content-type' => ['text/html']]);
        $ok->method('getContent')->willReturn('<html><body><p>OK</p></body></html>');
        $missing = $this->createStub(ResponseInterface::class);
        $missing->method('getStatusCode')->willReturn(404);
        $missing->method('getHeaders')->willReturn(['content-type' => ['text/html']]);
        $missing->method('getContent')->willReturn('<html><body><p>Nope</p></body></html>');

        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturnOnConsecutiveCalls($missing, $ok);
        $tool = $this->makeTool($client);

        self::assertArrayNotHasKey('ref', json_decode($tool('https://1.1.1.1/missing'), true));
        self::assertSame('[1]', json_decode($tool('https://1.1.1.1/'), true)['ref']);
    }

    public function testReturnsRawMarkupWhenExtractIsFalse(): void
    {
        $client = $this->responding('<html><body><p>OK</p></body></html>', 'text/html; charset=utf-8');

        $result = $this->makeTool($client)('https://1.1.1.1/', extract: false);

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertSame('<html><body><p>OK</p></body></html>', $data['body']);
    }

    public function testTruncatesHtmlBodyBeyondTheCharacterCap(): void
    {
        $huge = '<p>'.str_repeat('word ', 20_000).'</p>';

        $client = $this->responding($huge, 'text/html');

        $result = $this->makeTool($client)('https://1.1.1.1/');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertTrue($data['truncated']);
        $this->assertLessThanOrEqual(15_000, mb_strlen($data['body']));
        $this->assertArrayHasKey('note', $data);
    }

    public function testOnlyWhitelistedResponseHeadersAreReturned(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getHeaders')->willReturn([
            'content-type' => ['text/html'],
            'set-cookie' => ['session=secret'],
            'x-request-id' => ['abc123'],
        ]);
        $response->method('getContent')->willReturn('');

        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($response);

        $result = $this->makeTool($client)('https://1.1.1.1/');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertArrayHasKey('content-type', $data['headers']);
        $this->assertArrayNotHasKey('set-cookie', $data['headers']);
        $this->assertArrayNotHasKey('x-request-id', $data['headers']);
    }

    public function testDefaultsToGetWhenTheModelOmitsTheMethod(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getHeaders')->willReturn([]);
        $response->method('getContent')->willReturn('');

        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->with('GET', 'https://1.1.1.1/', $this->anything())
            ->willReturn($response);

        $this->makeTool($client)(url: 'https://1.1.1.1/');
    }

    public function testUsesTheExplicitMethod(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(201);
        $response->method('getHeaders')->willReturn([]);
        $response->method('getContent')->willReturn('');

        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->with('POST', 'https://1.1.1.1/', $this->anything())
            ->willReturn($response);

        $this->makeTool($client)('https://1.1.1.1/', 'POST', body: '{"a":1}');
    }

    public function testPassesTimeoutToHttpClient(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getHeaders')->willReturn([]);
        $response->method('getContent')->willReturn('');

        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())
            ->method('request')
            ->with(
                'GET',
                'https://1.1.1.1/',
                $this->callback(static fn (array $opts): bool => 15 === $opts['timeout'])
            )
            ->willReturn($response);

        $this->makeTool($client)('https://1.1.1.1/', timeout: 15);
    }

    public function testDecodesJsonResponseBody(): void
    {
        $client = $this->responding('{"key":"value"}', 'application/json');

        $result = $this->makeTool($client)('https://1.1.1.1/api');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertIsArray($data['body']);
        $this->assertSame('value', $data['body']['key']);
    }

    public function testDegradesToTruncatedStringWhenJsonBodyIsTooLarge(): void
    {
        $huge = json_encode(['items' => array_fill(0, 5_000, 'x')], \JSON_THROW_ON_ERROR);

        $client = $this->responding($huge, 'application/json');

        $result = $this->makeTool($client)('https://1.1.1.1/api');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertIsString($data['body']);
        $this->assertStringStartsWith('{"items":["x"', $data['body']);
        $this->assertTrue($data['truncated']);
        $this->assertArrayHasKey('note', $data);
    }

    public function testKeepsOnlyTheBeginningOfAVeryLargeBody(): void
    {
        $client = new MockHttpClient(new MockResponse(array_fill(0, 7, str_repeat('a', 1024 * 1024)), ['response_headers' => ['content-type' => 'application/json']]));

        $result = $this->makeTool($client)('https://1.1.1.1/big');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        $this->assertTrue($data['truncated']);
        $this->assertSame(15_000, mb_strlen($data['body']));
    }

    private function responding(string $body, string $contentType): MockHttpClient
    {
        return new MockHttpClient(new MockResponse($body, ['response_headers' => ['content-type' => $contentType]]));
    }
}

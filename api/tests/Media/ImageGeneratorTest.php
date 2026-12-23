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

namespace App\Tests\Media;

use App\Enum\MediaKind;
use App\Media\ImageGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ImageGeneratorTest extends TestCase
{
    use MediaTestHelpers;

    /**
     * @param array<string, mixed> $options
     */
    private function generator(MockHttpClient $client, array $options = [], ?string $apiKey = 'secret', ?MockHttpClient $downloads = null): ImageGenerator
    {
        return new ImageGenerator($this->endpoint(MediaKind::Image, $client, $options, $apiKey, $downloads));
    }

    public function testItIsNotConfiguredWithoutAModelOrABaseUrl(): void
    {
        $client = new MockHttpClient();

        self::assertFalse(new ImageGenerator($this->inertEndpoint(MediaKind::Image))->isConfigured());
        self::assertTrue($this->generator($client)->isConfigured());
    }

    public function testItThrowsWhenCalledUnconfigured(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No image model is configured');

        new ImageGenerator($this->inertEndpoint(MediaKind::Image))->generate('a cat');
    }

    public function testTheUsageAProviderReportsIsWeightedAndBilled(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => self::PNG_BASE64]], 'usage' => ['input_tokens' => 40, 'output_tokens' => 1000, 'total_tokens' => 1040]]));
        $generator = new ImageGenerator($this->endpoint(MediaKind::Image, $client, quotaCost: 5000, quotaMultiplier: 1.5));

        self::assertSame(['input' => 60, 'output' => 1500], \array_slice($generator->generate('a cat')['cost'], 0, 2));
    }

    public function testTheCostKeepsWhatTheProviderReportedForTheHistory(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => self::PNG_BASE64]], 'usage' => ['input_tokens' => 40, 'output_tokens' => 1000]]));
        $cost = new ImageGenerator($this->endpoint(MediaKind::Image, $client, quotaMultiplier: 2.0))->generate('a cat')['cost'];

        self::assertSame([40, 1000, 80, 2000], [$cost['raw_input'], $cost['raw_output'], $cost['input'], $cost['output']]);
    }

    public function testAProviderWithoutUsageBillsTheFixedCost(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => self::PNG_BASE64]]]));
        $generator = new ImageGenerator($this->endpoint(MediaKind::Image, $client, quotaCost: 2000, quotaMultiplier: 3.0));

        self::assertSame(['input' => 0, 'output' => 2000], \array_slice($generator->generate('a cat')['cost'], 0, 2));
    }

    public function testAZeroUsageIsNotReportedUsage(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => self::PNG_BASE64]], 'usage' => ['input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0]]));
        $generator = new ImageGenerator($this->endpoint(MediaKind::Image, $client, quotaCost: 2000));

        self::assertSame(['input' => 0, 'output' => 2000], \array_slice($generator->generate('a cat')['cost'], 0, 2));
    }

    public function testATotalAloneIsBilledAsOutput(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => self::PNG_BASE64]], 'usage' => ['total_tokens' => 800]]));

        self::assertSame(['input' => 0, 'output' => 800], \array_slice(new ImageGenerator($this->endpoint(MediaKind::Image, $client))->generate('a cat')['cost'], 0, 2));
    }

    public function testItPostsTheOpenAiRequestAndDecodesTheBase64Image(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return $this->json(['data' => [['b64_json' => self::PNG_BASE64]]]);
        });

        $result = $this->generator($client, ['size' => '512x512', 'quality' => 'high'])->generate('a lighthouse', ['size' => '1024x1024']);

        self::assertSame('image/png', $result['mime']);
        self::assertSame(base64_decode(self::PNG_BASE64), $result['bytes']);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://media.example/v1/images/generations', $captured['url']);
        self::assertContains('Authorization: Bearer secret', $captured['options']['headers']);
        // the call's arguments win over the model's options, the model name and the prompt are not overridable
        self::assertSame(
            ['size' => '1024x1024', 'quality' => 'high', 'model' => 'the-model', 'prompt' => 'a lighthouse', 'n' => 1],
            json_decode($captured['options']['body'], true),
        );
    }

    #[DataProvider('baseUrls')]
    public function testItAppendsTheEndpointToTheBaseUrlWhateverItsSuffix(string $baseUrl): void
    {
        $url = null;
        $client = new MockHttpClient(function (string $method, string $requested) use (&$url) {
            $url = $requested;

            return $this->json(['data' => [['b64_json' => self::PNG_BASE64]]]);
        });

        new ImageGenerator($this->endpoint(MediaKind::Image, $client, [], 'k', null, $baseUrl))->generate('a cat');

        self::assertSame('https://media.example/v1/images/generations', $url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function baseUrls(): iterable
    {
        yield 'bare host' => ['https://media.example'];
        yield 'trailing slash' => ['https://media.example/'];
        yield 'with /v1' => ['https://media.example/v1'];
        yield 'with /v1/' => ['https://media.example/v1/'];
    }

    public function testAnExplicitPathReplacesTheDefaultOne(): void
    {
        $url = null;
        $client = new MockHttpClient(function (string $method, string $requested) use (&$url) {
            $url = $requested;

            return $this->json(['data' => [['b64_json' => self::PNG_BASE64]]]);
        });

        new ImageGenerator($this->endpoint(MediaKind::Image, $client, [], 'k', null, 'https://gemini.example/v1beta/openai/', '/images/generations'))->generate('a cat');

        self::assertSame('https://gemini.example/v1beta/openai/images/generations', $url);
    }

    public function testItSendsNoAuthorizationHeaderWithoutAKey(): void
    {
        $headers = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$headers) {
            $headers = $options['headers'];

            return $this->json(['data' => [['b64_json' => self::PNG_BASE64]]]);
        });

        $this->generator($client, [], '')->generate('a cat');

        foreach ($headers as $header) {
            self::assertStringNotContainsStringIgnoringCase('authorization', $header);
        }
    }

    public function testItDownloadsAnImageReturnedByUrl(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['url' => 'https://93.184.216.34/out.png']]]));
        $downloads = new MockHttpClient(new MockResponse(base64_decode(self::PNG_BASE64)));

        $result = $this->generator($client, [], 'k', $downloads)->generate('a cat');

        self::assertSame('image/png', $result['mime']);
    }

    public function testItReportsAFailedDownload(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['url' => 'https://93.184.216.34/out.png']]]));
        $downloads = new MockHttpClient(new MockResponse('nope', ['http_code' => 404]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404');

        $this->generator($client, [], 'k', $downloads)->generate('a cat');
    }

    public function testItRefusesAnSvg(): void
    {
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>';
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => base64_encode($svg)]]]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a supported image');

        $this->generator($client)->generate('a cat');
    }

    public function testItRefusesAnImageThatIsTooLarge(): void
    {
        $big = base64_decode(self::PNG_BASE64).str_repeat("\0", MediaKind::Image->maxBytes());
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => base64_encode($big)]]]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large');

        $this->generator($client)->generate('a cat');
    }

    public function testItExplainsAProviderError(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['error' => ['message' => 'Content policy violation']], 400));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('refused the request (HTTP 400): Content policy violation');

        $this->generator($client)->generate('a cat');
    }

    public function testItTruncatesALongProviderError(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['error' => str_repeat('x', 1000)], 500));

        try {
            $this->generator($client)->generate('a cat');
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertLessThan(400, \strlen($e->getMessage()));
        }
    }

    public function testItReportsAnUnreachableProvider(): void
    {
        $client = new MockHttpClient(static fn () => throw new \Symfony\Component\HttpClient\Exception\TransportException('boom'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be reached');

        $this->generator($client)->generate('a cat');
    }

    public function testItReportsAnAnswerWithoutAnImage(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => []]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('returned no image');

        $this->generator($client)->generate('a cat');
    }
}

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
use App\Media\AudioGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AudioGeneratorTest extends TestCase
{
    use MediaTestHelpers;

    /**
     * @param array<string, mixed> $options
     */
    private function generator(MockHttpClient $client, array $options = [], ?string $apiKey = 'secret', ?MockHttpClient $downloads = null): AudioGenerator
    {
        return new AudioGenerator($this->endpoint(MediaKind::Audio, $client, $options, $apiKey, $downloads));
    }

    public function testItIsNotConfiguredWithoutAModel(): void
    {
        self::assertFalse(new AudioGenerator($this->inertEndpoint(MediaKind::Audio))->isConfigured());
        self::assertTrue($this->generator(new MockHttpClient())->isConfigured());
    }

    public function testItThrowsWhenCalledUnconfigured(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No audio model is configured');

        new AudioGenerator($this->inertEndpoint(MediaKind::Audio))->generate('hello');
    }

    public function testItPostsTheSpeechRequestAndKeepsTheBinaryAnswer(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return $this->binary(self::mp3(), 'audio/mpeg');
        });

        $result = $this->generator($client, ['voice' => 'nova', 'response_format' => 'wav'])->generate('Bonjour');

        self::assertSame('audio/mpeg', $result['mime']);
        self::assertSame(self::mp3(), $result['bytes']);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://media.example/v1/audio/speech', $captured['url']);
        self::assertContains('Authorization: Bearer secret', $captured['options']['headers']);
        // the model's options win over the default format, the model name and the text are not overridable
        self::assertSame(
            ['response_format' => 'wav', 'voice' => 'nova', 'model' => 'the-model', 'input' => 'Bonjour'],
            json_decode($captured['options']['body'], true),
        );
    }

    public function testABinaryAnswerBillsTheFixedCostAndAJsonOneItsUsage(): void
    {
        $raw = new MockHttpClient(fn () => $this->binary(self::mp3(), 'audio/mpeg'));
        self::assertSame(['input' => 0, 'output' => 300, 'raw_input' => 0, 'raw_output' => 0, 'model' => ''], new AudioGenerator($this->endpoint(MediaKind::Audio, $raw, quotaCost: 300))->generate('hello')['cost']);

        $json = new MockHttpClient(fn () => $this->json(['audio_data' => base64_encode(self::mp3()), 'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 0, 'total_tokens' => 12]]));
        self::assertSame(['input' => 12, 'output' => 0, 'raw_input' => 12, 'raw_output' => 0, 'model' => ''], new AudioGenerator($this->endpoint(MediaKind::Audio, $json, quotaCost: 300))->generate('hello')['cost']);
    }

    public function testItAsksForMp3WhenTheOptionsSayNothingOfTheFormat(): void
    {
        $body = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$body) {
            $body = json_decode($options['body'], true);

            return $this->binary(self::mp3(), 'audio/mpeg');
        });

        $this->generator($client)->generate('Bonjour');

        self::assertSame('mp3', $body['response_format']);
    }

    public function testItSniffsTheBytesWhateverTheContentType(): void
    {
        $client = new MockHttpClient(fn () => $this->binary(self::wav(), 'application/octet-stream'));

        // finfo reports audio/x-wav, folded onto audio/wav
        self::assertSame('audio/wav', $this->generator($client)->generate('Bonjour')['mime']);
    }

    #[DataProvider('jsonAnswers')]
    public function testItReadsAnAudioCarriedByJson(string $key): void
    {
        $payload = 'data' === $key ? ['data' => [['b64_json' => base64_encode(self::mp3())]]] : [$key => base64_encode(self::mp3())];
        $client = new MockHttpClient(fn () => $this->json($payload));

        self::assertSame('audio/mpeg', $this->generator($client)->generate('Bonjour')['mime']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function jsonAnswers(): iterable
    {
        yield 'Mistral audio_data' => ['audio_data'];
        yield 'bare b64_json' => ['b64_json'];
        yield 'OpenAI-style data[0]' => ['data'];
    }

    public function testItDownloadsAnAudioReturnedByUrl(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['url' => 'https://93.184.216.34/out.mp3']));
        $downloads = new MockHttpClient(new MockResponse(self::mp3()));

        self::assertSame('audio/mpeg', $this->generator($client, [], 'k', $downloads)->generate('Bonjour')['mime']);
    }

    public function testItRefusesAFileThatIsNotAudio(): void
    {
        $client = new MockHttpClient(fn () => $this->binary(self::png(), 'audio/mpeg'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a supported audio');

        $this->generator($client)->generate('Bonjour');
    }

    public function testItRefusesRawPcm(): void
    {
        $client = new MockHttpClient(fn () => $this->binary(str_repeat("\x01\x02", 200), 'audio/pcm'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a supported audio');

        $this->generator($client, ['response_format' => 'pcm'])->generate('Bonjour');
    }

    public function testItRefusesAnAudioThatIsTooLarge(): void
    {
        $client = new MockHttpClient(fn () => $this->binary(self::mp3().str_repeat("\0", MediaKind::Audio->maxBytes()), 'audio/mpeg'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large');

        $this->generator($client)->generate('Bonjour');
    }

    public function testItExplainsAProviderError(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['error' => ['message' => 'Unknown voice']], 400));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('audio provider refused the request (HTTP 400): Unknown voice');

        $this->generator($client)->generate('Bonjour');
    }

    public function testItReportsAnUnreachableProvider(): void
    {
        $client = new MockHttpClient(static fn () => throw new \Symfony\Component\HttpClient\Exception\TransportException('boom'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('audio provider did not answer in time or could not be reached');

        $this->generator($client)->generate('Bonjour');
    }

    public function testItReportsAJsonAnswerWithoutAudio(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => []]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('returned no audio');

        $this->generator($client)->generate('Bonjour');
    }

    public function testAnExplicitPathReplacesTheDefaultOne(): void
    {
        $url = null;
        $client = new MockHttpClient(function (string $method, string $requested) use (&$url) {
            $url = $requested;

            return $this->binary(self::mp3(), 'audio/mpeg');
        });

        new AudioGenerator($this->endpoint(MediaKind::Audio, $client, [], 'k', null, 'https://api.example/openai/', '/audio/speech'))->generate('Bonjour');

        self::assertSame('https://api.example/openai/audio/speech', $url);
    }
}

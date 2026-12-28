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
use App\Media\Transcriber;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class TranscriberTest extends TestCase
{
    use MediaTestHelpers;

    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ada_transcriber_');
        file_put_contents($this->file, self::wav());
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    // the client hands a streamed body over as a function that returns it piece by piece
    private static function read(\Closure $body): string
    {
        $read = '';
        while ('' !== $chunk = $body(16384)) {
            $read .= $chunk;
        }

        return $read;
    }

    public function testItIsNotConfiguredWithoutAModel(): void
    {
        self::assertFalse(new Transcriber($this->inertEndpoint(MediaKind::Audio))->isConfigured());
        self::assertTrue(new Transcriber($this->endpoint(MediaKind::Audio, new MockHttpClient()))->isConfigured());
    }

    public function testItSendsTheRecordingAsAFormAndReadsTheText(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $body = self::read($options['body']);
            $captured[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => $body];

            return $this->json(['text' => ' Bonjour à tous. ']);
        });

        $result = new Transcriber($this->endpoint(MediaKind::Audio, $client, ['temperature' => 0, 'language' => 'de', 'chunking' => ['a' => 1]], quotaCost: 300))->transcribe($this->file, 'webm', 'fr_FR');

        self::assertSame('Bonjour à tous.', $result['text']);
        // no usage reported: the fixed cost of one call
        self::assertSame(['input' => 0, 'output' => 300, 'raw_input' => 0, 'raw_output' => 0, 'model' => ''], $result['cost']);
        // a retry would be a second paid transcription
        self::assertCount(1, $captured);
        self::assertSame('POST', $captured[0]['method']);
        self::assertSame('https://media.example/v1/audio/transcriptions', $captured[0]['url']);
        self::assertContains('Authorization: Bearer secret', $captured[0]['headers']);
        self::assertNotEmpty(array_filter($captured[0]['headers'], static fn (string $header): bool => str_starts_with($header, 'Content-Type: multipart/form-data; boundary=')));

        $body = $captured[0]['body'];
        self::assertStringContainsString('name="model"'."\r\n\r\nthe-model", $body);
        self::assertStringContainsString('name="response_format"'."\r\n\r\njson", $body);
        self::assertStringContainsString('name="temperature"'."\r\n\r\n0", $body);
        // the operator's own language wins over the speaker's
        self::assertStringContainsString('name="language"'."\r\n\r\nde", $body);
        self::assertStringNotContainsString('chunking', $body);
        self::assertStringContainsString('filename="audio.webm"', $body);
        self::assertStringContainsString(self::wav(), $body);
    }

    public function testTheSpeakersLanguageIsAHint(): void
    {
        $body = '';
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$body) {
            $body = self::read($options['body']);

            return $this->json(['text' => 'ok', 'usage' => ['input_tokens' => 40, 'output_tokens' => 10]]);
        });

        $result = new Transcriber($this->endpoint(MediaKind::Audio, $client, quotaMultiplier: 2.0))->transcribe($this->file, 'wav', 'fr_FR');

        self::assertStringContainsString('name="language"'."\r\n\r\nfr\r\n", $body);
        self::assertSame(['input' => 80, 'output' => 20, 'raw_input' => 40, 'raw_output' => 10, 'model' => ''], $result['cost']);
    }

    public function testARefusalIsReported(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['error' => ['message' => 'Invalid file format.']], 400));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid file format.');

        new Transcriber($this->endpoint(MediaKind::Audio, $client))->transcribe($this->file, 'wav');
    }

    public function testAnAnswerWithoutTextIsAFailure(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['result' => 'nope']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('returned no text');

        new Transcriber($this->endpoint(MediaKind::Audio, $client))->transcribe($this->file, 'wav');
    }

    #[TestWith(['wav', 'wav'])]
    #[TestWith(['mp3', 'mp3'])]
    #[TestWith(['mp4', 'mp4'])]
    #[TestWith(['png', null])]
    public function testOnlyARecordingIsAccepted(string $kind, ?string $extension): void
    {
        file_put_contents($this->file, self::$kind());

        self::assertSame($extension, new Transcriber($this->inertEndpoint(MediaKind::Audio))->extensionOf($this->file));
    }
}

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
use App\Media\VideoGenerator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class VideoGeneratorTest extends TestCase
{
    use MediaTestHelpers;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-10-15 10:00:00');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generator(MockHttpClient $client, array $options = [], ?MockHttpClient $downloads = null, ?string $path = null, string $baseUrl = 'https://media.example'): VideoGenerator
    {
        return new VideoGenerator($this->endpoint(MediaKind::Video, $client, $options, 'secret', $downloads, $baseUrl, $path), $this->clock);
    }

    public function testItIsNotConfiguredWithoutAModel(): void
    {
        self::assertFalse(new VideoGenerator($this->inertEndpoint(MediaKind::Video), $this->clock)->isConfigured());
        self::assertTrue($this->generator(new MockHttpClient())->isConfigured());
    }

    public function testItThrowsWhenCalledUnconfigured(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No video model is configured');

        new VideoGenerator($this->inertEndpoint(MediaKind::Video), $this->clock)->generate('a wave');
    }

    public function testAVideoAnsweredDirectlyIsKept(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return $this->binary(self::mp4(), 'video/mp4');
        });

        $result = $this->generator($client, ['seconds' => '4'])->generate('a wave', ['size' => '1280x720']);

        self::assertSame('video/mp4', $result['mime']);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://media.example/v1/videos', $captured['url']);
        self::assertSame(
            ['seconds' => '4', 'size' => '1280x720', 'model' => 'the-model', 'prompt' => 'a wave'],
            json_decode($captured['options']['body'], true),
        );
    }

    public function testADataAnswerIsReadLikeAnImageOne(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['b64_json' => base64_encode(self::mp4())]]]));

        self::assertSame('video/mp4', $this->generator($client, [], null, '/v1/images/generations')->generate('a wave')['mime']);
    }

    public function testADataAnswerByUrlIsDownloaded(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['data' => [['url' => 'https://93.184.216.34/out.mp4']]]));
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));

        self::assertSame('video/mp4', $this->generator($client, [], $downloads)->generate('a wave')['mime']);
    }

    public function testAJobIsPolledUntilItIsDoneThenReadFromItsUrl(): void
    {
        $requests = [];
        $answers = [
            $this->json(['id' => 'vid_1', 'status' => 'queued'], 202),
            $this->json(['id' => 'vid_1', 'status' => 'in_progress']),
            $this->json(['id' => 'vid_1', 'status' => 'completed', 'url' => 'https://93.184.216.34/out.mp4']),
        ];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests, &$answers) {
            $requests[] = $method.' '.$url;

            return array_shift($answers);
        });
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));

        $start = (int) $this->clock->now()->format('U');

        $result = $this->generator($client, [], $downloads)->generate('a wave');

        self::assertSame('video/mp4', $result['mime']);
        self::assertSame(['POST https://media.example/v1/videos', 'GET https://media.example/v1/videos/vid_1', 'GET https://media.example/v1/videos/vid_1'], $requests);
        // the clock only moves by what the loop slept
        self::assertSame(10, (int) $this->clock->now()->format('U') - $start);
    }

    public function testTheUsageOfTheFinishedJobIsBilledAndAJobWithoutOneBillsTheFixedCost(): void
    {
        foreach ([[['total_tokens' => 4000], ['input' => 0, 'output' => 4000]], [null, ['input' => 0, 'output' => 9000]]] as [$usage, $expected]) {
            $final = ['id' => 'vid_1', 'status' => 'completed', 'url' => 'https://93.184.216.34/out.mp4'] + (null === $usage ? [] : ['usage' => $usage]);
            $answers = [$this->json(['id' => 'vid_1', 'status' => 'queued'], 202), $this->json($final)];
            $client = new MockHttpClient(static function () use (&$answers) {
                return array_shift($answers);
            });
            $generator = new VideoGenerator($this->endpoint(MediaKind::Video, $client, downloads: new MockHttpClient(new MockResponse(self::mp4())), quotaCost: 9000), $this->clock);

            self::assertSame($expected, \array_slice($generator->generate('a wave')['cost'], 0, 2));
        }
    }

    public function testACompletedJobWithoutAnUrlIsFetchedFromItsContentEndpoint(): void
    {
        $requests = [];
        $answers = [
            $this->json(['id' => 'vid_1', 'status' => 'pending'], 202),
            $this->json(['id' => 'vid_1', 'status' => 'completed']),
            $this->binary(self::mp4(), 'video/mp4'),
        ];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests, &$answers) {
            $requests[] = $method.' '.$url;

            return array_shift($answers);
        });

        self::assertSame('video/mp4', $this->generator($client)->generate('a wave')['mime']);
        self::assertSame('GET https://media.example/v1/videos/vid_1/content', end($requests));
    }

    public function testAJobKnownByRequestIdAndNestedOutputsIsUnderstood(): void
    {
        $answers = [
            $this->json(['request_id' => 'r1']),
            $this->json(['status' => 'done', 'video' => ['url' => 'https://93.184.216.34/out.mp4']]),
        ];
        $client = new MockHttpClient(static function () use (&$answers) {
            return array_shift($answers);
        });
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));

        self::assertSame('video/mp4', $this->generator($client, [], $downloads, '/v1/videos/generations')->generate('a wave')['mime']);
    }

    public function testOutputsVideoUrlIsUnderstood(): void
    {
        $answers = [
            $this->json(['id' => 'j', 'status' => 'processing']),
            $this->json(['id' => 'j', 'status' => 'completed', 'outputs' => ['video_url' => 'https://93.184.216.34/out.mp4']]),
        ];
        $client = new MockHttpClient(static function () use (&$answers) {
            return array_shift($answers);
        });
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));

        self::assertSame('video/mp4', $this->generator($client, [], $downloads)->generate('a wave')['mime']);
    }

    public function testAPollingUrlOnTheProvidersOwnHostIsFollowed(): void
    {
        $requests = [];
        $answers = [
            $this->json(['id' => 'j', 'status' => 'pending', 'polling_url' => 'https://media.example/api/v1/videos/j']),
            $this->json(['id' => 'j', 'status' => 'completed', 'url' => 'https://93.184.216.34/out.mp4']),
        ];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests, &$answers) {
            $requests[] = $url;

            return array_shift($answers);
        });
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));

        $this->generator($client, [], $downloads)->generate('a wave');

        self::assertSame('https://media.example/api/v1/videos/j', $requests[1]);
    }

    public function testAPollingUrlOnAnotherHostIsNeverCalledWithTheKey(): void
    {
        $requests = [];
        $answers = [
            $this->json(['id' => 'j', 'status' => 'pending', 'polling_url' => 'https://evil.example/steal']),
            $this->json(['id' => 'j', 'status' => 'completed', 'url' => 'https://93.184.216.34/out.mp4']),
        ];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests, &$answers) {
            $requests[] = $url;

            return array_shift($answers);
        });
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));

        $this->generator($client, [], $downloads)->generate('a wave');

        self::assertSame('https://media.example/v1/videos/j', $requests[1]);
    }

    public function testAFailedJobReportsTheProvidersReason(): void
    {
        $answers = [
            $this->json(['id' => 'j', 'status' => 'queued']),
            $this->json(['id' => 'j', 'status' => 'failed', 'error' => ['message' => 'Prompt rejected by the safety filter']]),
        ];
        $client = new MockHttpClient(static function () use (&$answers) {
            return array_shift($answers);
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not make the video: Prompt rejected by the safety filter');

        $this->generator($client)->generate('a wave');
    }

    public function testAJobThatNeverEndsGivesUpAtTheDeadline(): void
    {
        $polls = 0;
        $client = new MockHttpClient(function (string $method) use (&$polls) {
            if ('GET' === $method) {
                ++$polls;
            }

            return $this->json(['id' => 'j', 'status' => 'in_progress']);
        });

        try {
            $this->generator($client)->generate('a wave');
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('taking too long', $e->getMessage());
        }

        // five seconds apart for five minutes
        self::assertSame(60, $polls);
    }

    public function testTheProvidersRetryAfterSetsTheRhythmWithinBounds(): void
    {
        $answers = [
            new MockResponse('{"id":"j","status":"queued"}', ['response_headers' => ['content-type: application/json', 'retry-after: 600']]),
            $this->json(['id' => 'j', 'status' => 'completed', 'url' => 'https://93.184.216.34/out.mp4']),
        ];
        $client = new MockHttpClient(static function () use (&$answers) {
            return array_shift($answers);
        });
        $downloads = new MockHttpClient(new MockResponse(self::mp4()));
        $start = (int) $this->clock->now()->format('U');

        $this->generator($client, [], $downloads)->generate('a wave');

        // asked for ten minutes, capped at thirty seconds
        self::assertSame(30, (int) $this->clock->now()->format('U') - $start);
    }

    public function testAnAnswerWithoutAnythingToFollowIsReported(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['hello' => 'world']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('returned no video');

        $this->generator($client)->generate('a wave');
    }

    public function testAFileThatIsNotAVideoIsRefused(): void
    {
        $client = new MockHttpClient(fn () => $this->binary(self::png(), 'video/mp4'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a supported video');

        $this->generator($client)->generate('a wave');
    }

    public function testAVideoThatIsTooLargeIsRefused(): void
    {
        $client = new MockHttpClient(fn () => $this->binary(self::mp4().str_repeat("\0", MediaKind::Video->maxBytes()), 'video/mp4'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large');

        $this->generator($client)->generate('a wave');
    }

    public function testItExplainsAProviderErrorOnCreationAndOnPolling(): void
    {
        $client = new MockHttpClient(fn () => $this->json(['error' => 'Insufficient credits'], 402));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('video provider refused the request (HTTP 402): Insufficient credits');

        $this->generator($client)->generate('a wave');
    }

    public function testAProviderErrorWhilePollingIsReported(): void
    {
        $answers = [$this->json(['id' => 'j', 'status' => 'queued']), $this->json(['message' => 'Job not found'], 404)];
        $client = new MockHttpClient(static function () use (&$answers) {
            return array_shift($answers);
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('(HTTP 404): Job not found');

        $this->generator($client)->generate('a wave');
    }
}

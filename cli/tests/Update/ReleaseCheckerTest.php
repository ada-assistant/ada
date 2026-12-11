<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Update;

use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Update\ReleaseChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ReleaseCheckerTest extends TestCase
{
    private string $dir;
    private int $requests = 0;
    /** @var array<string, mixed> */
    private array $lastOptions = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-release-checker-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    private function checker(MockResponse|\Closure $response, ?FrozenClock $clock = null, bool $enabled = true, string $current = '1.0.0'): ReleaseChecker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            ++$this->requests;
            $this->lastOptions = $options;
            self::assertSame('https://api.github.com/repos/ada-assistant/ada/releases/latest', $url);

            return $response instanceof \Closure ? $response() : $response;
        });

        return new ReleaseChecker($client, $clock ?? new FrozenClock(), $this->dir.'/update-check.json', $enabled, $current);
    }

    private static function release(string $tag, bool $prerelease = false): MockResponse
    {
        return new MockResponse(json_encode(['tag_name' => $tag, 'prerelease' => $prerelease], \JSON_THROW_ON_ERROR));
    }

    public function testItAnnouncesANewerRelease(): void
    {
        self::assertSame('1.2.0', $this->checker(self::release('1.2.0'))->availableUpdate());
    }

    public function testItSaysNothingWhenUpToDateOrAhead(): void
    {
        self::assertNull($this->checker(self::release('1.0.0'))->availableUpdate());
        self::assertNull($this->checker(self::release('0.9.0'), current: '1.0.0')->availableUpdate());
    }

    public function testItSendsNothingButAGenericUserAgent(): void
    {
        $this->checker(self::release('1.2.0'))->availableUpdate();

        $headers = $this->lastOptions['normalized_headers'];
        self::assertSame(['User-Agent: ada-cli'], $headers['user-agent']);
        self::assertArrayNotHasKey('authorization', $headers);
        self::assertSame(2.0, $this->lastOptions['timeout']);
        self::assertSame(2.0, $this->lastOptions['max_duration']);
    }

    public function testAFreshCacheMeansNoRequest(): void
    {
        $clock = new FrozenClock();
        $this->checker(self::release('1.2.0'), $clock)->availableUpdate();
        $clock->advance(86400 - 1);

        self::assertSame('1.2.0', $this->checker(self::release('9.9.9'), $clock)->availableUpdate());
        self::assertSame(1, $this->requests);
    }

    public function testAStaleCacheIsRefreshed(): void
    {
        $clock = new FrozenClock();
        $this->checker(self::release('1.2.0'), $clock)->availableUpdate();
        $clock->advance(86400);

        self::assertSame('1.3.0', $this->checker(self::release('1.3.0'), $clock)->availableUpdate());
        self::assertSame(2, $this->requests);
    }

    public function testAFailureIsSilentAndNotRetriedBeforeTheNextDay(): void
    {
        $clock = new FrozenClock();
        $failing = static fn (): MockResponse => new MockResponse('', ['http_code' => 404]);

        self::assertNull($this->checker($failing, $clock)->availableUpdate());
        self::assertNull($this->checker($failing, $clock)->availableUpdate());
        self::assertSame(1, $this->requests);
    }

    public function testANetworkErrorIsSilent(): void
    {
        self::assertNull($this->checker(static fn (): MockResponse => new MockResponse('', ['error' => 'timeout']))->availableUpdate());
    }

    public function testGarbageIsIgnored(): void
    {
        self::assertNull($this->checker(new MockResponse('not json'))->availableUpdate());
        self::assertNull($this->checker(new MockResponse('{"tag_name": 12}'))->availableUpdate());
        self::assertNull($this->checker(self::release('latest; rm -rf'))->availableUpdate());
        self::assertNull($this->checker(self::release('v1.2.0'))->availableUpdate());
        self::assertNull($this->checker(self::release('9.0.0', prerelease: true))->availableUpdate());
    }

    public function testDisabledAndDevelopmentBuildsNeverAsk(): void
    {
        self::assertNull($this->checker(self::release('1.2.0'), enabled: false)->availableUpdate());
        self::assertNull($this->checker(self::release('1.2.0'), current: '0.0.0-dev')->availableUpdate());
        self::assertSame(0, $this->requests);
    }

    public function testACorruptOrFutureCacheIsIgnored(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir.'/update-check.json', '{"checked_at": 9999999999, "latest": "9.9.9"}');

        self::assertSame('1.2.0', $this->checker(self::release('1.2.0'))->availableUpdate());
    }

    public function testFetchLatestIgnoresTheCache(): void
    {
        $clock = new FrozenClock();
        $this->checker(self::release('1.2.0'), $clock)->availableUpdate();

        self::assertSame('1.4.0', $this->checker(self::release('1.4.0'), $clock)->fetchLatest());
        self::assertSame(2, $this->requests);
    }
}

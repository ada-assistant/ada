<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Update;

use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Update\ReleaseChecker;
use Ada\Cli\Update\Runtime;
use Ada\Cli\Update\SelfUpdater;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SelfUpdaterTest extends TestCase
{
    private const string NEW_BINARY = "new binary\n";

    private string $dir;
    private string $target;
    /** @var list<string> */
    private array $urls = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada-self-updater-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->target = $this->dir.'/ada';
        file_put_contents($this->target, "old binary\n");
        chmod($this->target, 0o755);
    }

    protected function tearDown(): void
    {
        chmod($this->dir, 0o700);
        array_map(unlink(...), glob($this->dir.'/{*,.ada-update-*}', \GLOB_BRACE) ?: []);
        @rmdir($this->dir);
    }

    private function updater(
        string $latest = '1.2.0',
        ?string $sums = null,
        string $served = self::NEW_BINARY,
        Runtime $runtime = Runtime::StaticBinary,
        string $current = '1.0.0',
        ?string $target = null,
        string $os = 'Darwin',
        string $arch = 'aarch64',
    ): SelfUpdater {
        $sums ??= hash('sha256', self::NEW_BINARY).'  ada-macos-aarch64'."\n".hash('sha256', 'other').'  ada.phar'."\n";
        $client = new MockHttpClient(function (string $method, string $url) use ($latest, $sums, $served): MockResponse {
            $this->urls[] = $url;

            return match (true) {
                str_ends_with($url, '/releases/latest') => new MockResponse(json_encode(['tag_name' => $latest], \JSON_THROW_ON_ERROR)),
                str_ends_with($url, '/SHA256SUMS') => new MockResponse($sums),
                default => new MockResponse($served),
            };
        });

        return new SelfUpdater($client, new ReleaseChecker($client, new FrozenClock(), $this->dir.'/check.json'), $target ?? $this->target, $runtime, $os, $arch, $current);
    }

    public function testItReplacesTheBinaryWithTheVerifiedRelease(): void
    {
        $result = $this->updater()->update();

        self::assertTrue($result->ok, $result->message);
        self::assertSame('Updated ada 1.0.0 → 1.2.0.', $result->message);
        self::assertSame(self::NEW_BINARY, file_get_contents($this->target));
        self::assertSame(0o755, fileperms($this->target) & 0o777);
        self::assertContains('https://github.com/ada-assistant/ada/releases/download/1.2.0/ada-macos-aarch64', $this->urls);
        self::assertSame([], glob($this->dir.'/.ada-update-*'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNothingIsAutoloadedOnceTheBinaryIsReplaced(): void
    {
        $late = [];
        $spy = function (string $class) use (&$late): void {
            if (self::NEW_BINARY === @file_get_contents($this->target)) {
                $late[] = $class;
            }
        };
        $updater = $this->updater();
        spl_autoload_register($spy, true, true);
        $result = $updater->update();
        spl_autoload_unregister($spy);

        self::assertTrue($result->ok, $result->message);
        self::assertSame([], $late);
    }

    public function testAWrongChecksumReplacesNothing(): void
    {
        $result = $this->updater(served: 'tampered')->update();

        self::assertFalse($result->ok);
        self::assertStringContainsString('checksum', $result->message);
        self::assertSame("old binary\n", file_get_contents($this->target));
        self::assertSame([], glob($this->dir.'/.ada-update-*'));
    }

    public function testAnArtifactMissingFromTheSumsReplacesNothing(): void
    {
        $result = $this->updater(sums: hash('sha256', 'x').'  ada-linux-x86_64'."\n")->update();

        self::assertFalse($result->ok);
        self::assertStringContainsString('not listed', $result->message);
        self::assertSame("old binary\n", file_get_contents($this->target));
    }

    public function testItNeverInstallsTheSameOrAnOlderVersion(): void
    {
        foreach (['1.0.0', '0.9.0'] as $latest) {
            $this->urls = [];
            $result = $this->updater(latest: $latest)->update();

            self::assertTrue($result->ok);
            self::assertStringContainsString('already up to date', $result->message);
            self::assertSame("old binary\n", file_get_contents($this->target));
            self::assertCount(1, $this->urls, 'nothing but the release lookup');
        }
    }

    public function testItStopsWhenTheDirectoryIsNotWritable(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('root can write anywhere');
        }

        chmod($this->dir, 0o500);

        $result = $this->updater()->update();

        self::assertFalse($result->ok);
        self::assertStringContainsString('Cannot write', $result->message);
        self::assertStringContainsString('elevated privileges', $result->message);
        self::assertSame("old binary\n", file_get_contents($this->target));
    }

    public function testAHomebrewInstallIsLeftToBrew(): void
    {
        $result = $this->updater(target: '/opt/homebrew/Cellar/ada/1.0.0/bin/ada')->update();

        self::assertFalse($result->ok);
        self::assertStringContainsString('brew upgrade ada', $result->message);
        self::assertSame([], $this->urls);
    }

    public function testASourceCheckoutAndADevelopmentBuildCannotUpdate(): void
    {
        self::assertStringContainsString('source checkout', $this->updater(runtime: Runtime::Source)->update()->message);
        self::assertStringContainsString('development build', $this->updater(current: '0.0.0-dev')->update()->message);
        self::assertSame([], $this->urls);
    }

    public function testThePharIsUpdatedFromTheSamePharArtifact(): void
    {
        $result = $this->updater(sums: hash('sha256', self::NEW_BINARY).'  ada.phar'."\n", runtime: Runtime::Phar, os: 'Windows')->update();

        self::assertTrue($result->ok, $result->message);
        self::assertContains('https://github.com/ada-assistant/ada/releases/download/1.2.0/ada.phar', $this->urls);
    }

    public function testAnUnsupportedPlatformHasNoBuild(): void
    {
        $result = $this->updater(os: 'Windows')->update();

        self::assertFalse($result->ok);
        self::assertStringContainsString('no build', $result->message);
    }

    public function testAnUnreachableReleaseChangesNothing(): void
    {
        $result = $this->updater(latest: 'nonsense')->update();

        self::assertFalse($result->ok);
        self::assertStringContainsString('Cannot reach', $result->message);
        self::assertSame("old binary\n", file_get_contents($this->target));
    }
}

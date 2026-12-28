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

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CaddyfileSecurityHeadersTest extends TestCase
{
    private const HEADERS = [
        'X-Content-Type-Options "nosniff"',
        'X-Frame-Options "DENY"',
        'Referrer-Policy "strict-origin-when-cross-origin"',
        'Permissions-Policy "camera=(), geolocation=(), microphone=(self)"',
        '-Server',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function caddyfiles(): iterable
    {
        yield 'docker' => [self::read('docker/frankenphp/Caddyfile')];
    }

    #[DataProvider('caddyfiles')]
    public function testEveryResponseCarriesTheSecurityHeaders(string $caddyfile): void
    {
        foreach (self::HEADERS as $header) {
            self::assertStringContainsString($header, $caddyfile);
        }
    }

    #[DataProvider('caddyfiles')]
    public function testTheShellCspForbidsScriptsAndFramingOutsideSelf(string $caddyfile): void
    {
        $csp = self::csp($caddyfile);

        self::assertStringContainsString("script-src 'self';", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        // the browser's Sentry SDK reports through the API (/api/web/client-envelope), never to another origin
        self::assertMatchesRegularExpression("/(?:^|; )connect-src 'self'(?:;|$)/", $csp);
        // an artifact's frame is same-origin: nothing else may be framed, and that frame cannot leave for another origin
        self::assertMatchesRegularExpression("/(?:^|; )frame-src 'self'(?:;|$)/", $csp);
        self::assertStringNotContainsString('unsafe-eval', $csp);
        self::assertDoesNotMatchRegularExpression("/script-src[^;]*'unsafe-inline'/", $csp);
    }

    #[DataProvider('caddyfiles')]
    public function testOnlyTheFrameOfAnArtifactMayBeFramed(string $caddyfile): void
    {
        self::assertSame(1, preg_match('/@notArtifactFrame not path_regexp (\S+)\n\s*header @notArtifactFrame X-Frame-Options "DENY"/', $caddyfile, $m));

        $framable = '#'.$m[1].'#';
        self::assertSame(1, preg_match($framable, '/api/web/artifacts/019b2f6e-1d2c-7abc-8def-0123456789ab/frame'));
        foreach (['/', '/api/web/me', '/api/web/artifacts/019b2f6e-1d2c-7abc-8def-0123456789ab', '/api/web/artifacts/019b2f6e-1d2c-7abc-8def-0123456789ab/frame/x', '/x/api/web/artifacts/019b2f6e-1d2c-7abc-8def-0123456789ab/frame', '/api/web/media/019b2f6e-1d2c-7abc-8def-0123456789ab/frame'] as $path) {
            self::assertSame(0, preg_match($framable, $path), $path.' must keep X-Frame-Options');
        }
    }

    #[DataProvider('caddyfiles')]
    public function testAnArtifactLibraryIsAFileOrA404NeverTheShell(string $caddyfile): void
    {
        self::assertSame(1, preg_match('/handle @artifactLib \{(.*?)\n\t\t\}\n/s', $caddyfile, $m), 'a dedicated /artifact-lib/* handle is expected');

        self::assertStringContainsString('@artifactLib path /artifact-lib/*', $caddyfile);
        self::assertStringNotContainsString('try_files', $m[1]);
        self::assertStringContainsString('file_server', $m[1]);
    }

    #[DataProvider('caddyfiles')]
    public function testClientRoutesAreRevalidatedBecauseTheMatcherRunsAfterTheFallback(string $caddyfile): void
    {
        self::assertSame(1, preg_match('/route \{(.*?)file_server/s', $caddyfile, $m), 'the SPA fallback must live in a route');

        $tryFiles = strpos($m[1], 'try_files {path} /index.html');
        $noCache = strpos($m[1], 'header @noCache Cache-Control "no-cache"');
        self::assertNotFalse($tryFiles);
        self::assertNotFalse($noCache);
        self::assertGreaterThan($tryFiles, $noCache, 'no-cache must be matched after try_files rewrote the path');
        self::assertStringContainsString('@noCache path /index.html /theme.js /sw.js /manifest.webmanifest', $m[1]);
    }

    #[DataProvider('caddyfiles')]
    public function testHashedAssetsAreImmutableAndNeverFallBackToTheShell(string $caddyfile): void
    {
        self::assertSame(1, preg_match('/handle @assets \{(.*?)\n\s*\}\n/s', $caddyfile, $m), 'a dedicated /app/* handle is expected');

        self::assertStringContainsString('@assets path /app/*', $caddyfile);
        self::assertStringContainsString('Cache-Control "public, max-age=31536000, immutable"', $m[1]);
        self::assertStringNotContainsString('try_files', $m[1]);
        self::assertStringContainsString('file_server', $m[1]);
    }

    #[DataProvider('caddyfiles')]
    public function testAVanishedAssetIsNotCachedAsImmutable(string $caddyfile): void
    {
        self::assertMatchesRegularExpression('/handle_errors \{\s*@assetError path \/app\/\*\s*header @assetError Cache-Control "no-store"/', $caddyfile);
    }

    public function testTheProductionStackEnablesHsts(): void
    {
        self::assertStringContainsString('Strict-Transport-Security "max-age=31536000"', self::read('compose.prod.yaml'));
    }

    /**
     * The production stack leaves TLS to the reverse proxy in front of it: it must not ask Caddy for a
     * certificate, it must believe the proxy about the scheme (or the session cookie loses Secure
     * and ApiCsrfListener refuses every write), and the hub must expect the public https audience.
     */
    public function testTheProductionStackServesPlainHttpBehindAProxy(): void
    {
        $compose = self::read('compose.prod.yaml');

        self::assertStringContainsString('SERVER_NAME: ":80"', $compose);
        self::assertStringNotContainsString('443', $compose);
        self::assertStringContainsString('SYMFONY_TRUSTED_PROXIES: ${TRUSTED_PROXIES:-private_ranges}', $compose);
        self::assertStringContainsString('MERCURE_EXTRA_DIRECTIVES: resource_identifier https://${ADA_DOMAIN}/.well-known/mercure', $compose);
    }

    private static function csp(string $caddyfile): string
    {
        self::assertSame(1, preg_match('/Content-Security-Policy "([^"]+)"/', $caddyfile, $m), 'a Content-Security-Policy directive is expected');

        return $m[1];
    }

    private static function read(string $path): string
    {
        $content = file_get_contents(\dirname(__DIR__, 3).'/'.$path);
        self::assertIsString($content);

        return $content;
    }
}

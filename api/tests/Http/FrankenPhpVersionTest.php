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

use PHPUnit\Framework\TestCase;

final class FrankenPhpVersionTest extends TestCase
{
    // 1.14.2 ships the request-path, worker-mode and PHP 8.6.1 security fixes (and Mercure 1.x, which the Caddyfile requires)
    private const string MINIMUM = '1.14.2';

    public function testTheDockerImageIsPinnedToAFixedFrankenPhpVersion(): void
    {
        self::assertMatchesRegularExpression('/^FROM dunglas\/frankenphp:\d+\.\d+\.\d+-php[\d.]+-alpine AS base$/m', self::read('docker/frankenphp/Dockerfile'));
        self::assertGreaterThanOrEqual(0, version_compare(self::dockerVersion(), self::MINIMUM));
    }

    private static function dockerVersion(): string
    {
        self::assertSame(1, preg_match('/^FROM dunglas\/frankenphp:(\d+\.\d+\.\d+)-/m', self::read('docker/frankenphp/Dockerfile'), $matches));

        return $matches[1];
    }

    private static function read(string $path): string
    {
        $content = file_get_contents(\dirname(__DIR__, 3).'/'.$path);
        self::assertIsString($content);

        return $content;
    }
}

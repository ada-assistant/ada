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

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

// the production logs are what `docker compose logs` shows: a file under var/ would be invisible there, and silent
final class MonologProdConfigTest extends TestCase
{
    /** @return array<string, array<string, mixed>> */
    private function prodHandlers(): array
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/monolog.yaml');

        return $config['when@prod']['monolog']['handlers'];
    }

    public function testTheMainHandlerWritesJsonLinesOnStderr(): void
    {
        $main = $this->prodHandlers()['main'];

        self::assertSame('stream', $main['type']);
        self::assertSame('php://stderr', $main['path']);
        self::assertSame('monolog.formatter.json', $main['formatter']);
        self::assertSame('%env(default:ada.default_log_level:ADA_LOG_LEVEL)%', $main['level']);
    }

    public function testNoProductionHandlerWritesAFile(): void
    {
        foreach ($this->prodHandlers() as $name => $handler) {
            self::assertStringNotContainsString('logs_dir', (string) ($handler['path'] ?? ''), $name.' writes under var/log');
        }
    }

    public function testTheUrlsOfOutboundRequestsAreNeverLogged(): void
    {
        foreach (['main', 'sentry_breadcrumbs', 'sentry_messages', 'sentry_exceptions'] as $name) {
            self::assertContains('!http_client', $this->prodHandlers()[$name]['channels'], $name);
        }
    }
}

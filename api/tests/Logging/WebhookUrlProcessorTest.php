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

namespace App\Tests\Logging;

use App\Logging\WebhookUrlProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class WebhookUrlProcessorTest extends TestCase
{
    /**
     * @param array<string, mixed> $context
     */
    private function record(string $message, array $context = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, $message, $context);
    }

    public function testTheTokenIsTakenOutOfTheMessageAndTheContext(): void
    {
        $record = (new WebhookUrlProcessor())($this->record('Matched route "{route}".', [
            'route' => 'webhook_task',
            'route_parameters' => ['_route' => 'webhook_task', 'token' => 'S3cretTokenS3cretTokenS3cret'],
            'request_uri' => 'https://ada.test/webhooks/tasks/S3cretTokenS3cretTokenS3cret',
        ]));

        self::assertStringNotContainsString('S3cretToken', json_encode([$record->message, $record->context], \JSON_THROW_ON_ERROR));
        self::assertSame('https://ada.test/webhooks/tasks/<redacted>', $record->context['request_uri']);
        self::assertSame('webhook_task', $record->context['route']);

        $record = (new WebhookUrlProcessor())($this->record('No route found for "GET https://ada.test/webhooks/tasks/S3cretTokenS3cretTokenS3cret"'));

        self::assertStringNotContainsString('S3cretToken', $record->message);
    }

    public function testAnotherRecordIsLeftAlone(): void
    {
        $record = $this->record('Matched route "{route}".', ['route' => 'api_web_me', 'route_parameters' => ['token' => 'reset-token'], 'request_uri' => 'https://ada.test/api/web/me']);

        self::assertSame($record, (new WebhookUrlProcessor())($record));
    }
}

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

use App\Logging\QueryStringProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class QueryStringProcessorTest extends TestCase
{
    /**
     * @param array<string, mixed> $context
     */
    private function record(array $context): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route "{route}".', $context);
    }

    public function testTheQueryStringOfAMatchedRequestIsDropped(): void
    {
        $record = (new QueryStringProcessor())($this->record([
            'route' => 'api_web_feed_discover',
            'request_uri' => 'https://ada.test/api/web/feeds/discover?url=https%3A%2F%2Fprivate.test%2Ffeed%3Fkey%3Ds3cret',
            'method' => 'GET',
        ]));

        self::assertSame('https://ada.test/api/web/feeds/discover', $record->context['request_uri']);
        self::assertSame('api_web_feed_discover', $record->context['route']);
        self::assertSame('GET', $record->context['method']);
    }

    public function testARecordWithoutAQueryStringIsLeftAlone(): void
    {
        $record = $this->record(['request_uri' => 'https://ada.test/api/web/me']);
        self::assertSame($record, (new QueryStringProcessor())($record));

        $record = $this->record(['request_uri' => ['not', 'a', 'string']]);
        self::assertSame($record, (new QueryStringProcessor())($record));
    }
}

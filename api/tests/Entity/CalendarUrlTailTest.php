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

namespace App\Tests\Entity;

use App\Entity\Calendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalendarUrlTailTest extends TestCase
{
    #[DataProvider('urls')]
    public function testOnlyAFileLikeLastSegmentIsExposed(string $url, ?string $expected): void
    {
        self::assertSame($expected, (new Calendar())->setUrl($url)->getUrlTail());
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function urls(): iterable
    {
        yield 'file' => ['https://cal.example.test/private-token/basic.ics', '…/basic.ics'];
        yield 'query is dropped' => ['https://cal.example.test/a/b.ics?secret=abc', '…/b.ics'];
        yield 'token segment' => ['https://cal.example.test/ical/9f8a7b6c5d4e3f2a1b0c', null];
        yield 'trailing slash' => ['https://cal.example.test/feeds/', null];
        yield 'no path' => ['https://cal.example.test', null];
        yield 'too long' => ['https://cal.example.test/'.str_repeat('a', 60).'.ics', null];
    }
}

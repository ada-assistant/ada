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

use App\Http\UrlRedactor;
use PHPUnit\Framework\TestCase;

final class UrlRedactorTest extends TestCase
{
    public function testOnlyTheHostSurvives(): void
    {
        self::assertSame('calendar.example.com', UrlRedactor::host('https://calendar.example.com/private/abc123.ics?token=s3cret'));
        self::assertSame('unknown', UrlRedactor::host('not a url'));
    }

    public function testTheFingerprintIsShortAndStable(): void
    {
        $url = 'https://push.example.com/send/abc';

        self::assertSame(UrlRedactor::fingerprint($url), UrlRedactor::fingerprint($url));
        self::assertSame(12, \strlen(UrlRedactor::fingerprint($url)));
        self::assertNotSame(UrlRedactor::fingerprint($url), UrlRedactor::fingerprint($url.'x'));
    }

    public function testAQuotedUrlIsScrubbedFromAMessage(): void
    {
        $url = 'https://calendar.example.com/private/abc123.ics';

        self::assertSame(
            'Could not resolve host for "<calendar.example.com>"',
            UrlRedactor::scrub(\sprintf('Could not resolve host for "%s"', $url), $url),
        );
        self::assertSame('untouched', UrlRedactor::scrub('untouched', ''));
    }
}

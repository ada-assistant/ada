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

use App\Http\UserAgentSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserAgentSummaryTest extends TestCase
{
    #[DataProvider('userAgents')]
    public function testItNamesTheBrowserAndTheSystem(?string $userAgent, ?string $browser, ?string $os): void
    {
        $summary = UserAgentSummary::of($userAgent);

        self::assertSame($browser, $summary->browser);
        self::assertSame($os, $summary->os);
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string}>
     */
    public static function userAgents(): iterable
    {
        yield 'nothing' => [null, null, null];
        yield 'blank' => ['  ', null, null];
        yield 'a script' => ['curl/8.7.1', null, null];
        yield 'Edge is not Chrome' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36 Edg/142.0.0.0', 'Edge', 'Windows'];
        yield 'Chrome is not Safari' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36', 'Chrome', 'macOS'];
        yield 'Firefox on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/144.0 Mobile/15E148 Safari/605.1.15', 'Firefox', 'iPhone'];
        yield 'Android is not Linux' => ['Mozilla/5.0 (Linux; Android 16; Pixel 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Mobile Safari/537.36', 'Chrome', 'Android'];
    }
}

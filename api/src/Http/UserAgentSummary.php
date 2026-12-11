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

namespace App\Http;

/**
 * A rough browser and system read from a User-Agent, good enough to tell two sessions apart.
 */
final readonly class UserAgentSummary
{
    private function __construct(
        public ?string $browser,
        public ?string $os,
    ) {
    }

    public static function of(?string $userAgent): self
    {
        if (null === $userAgent || '' === trim($userAgent)) {
            return new self(null, null);
        }

        return new self(
            match (true) {
                str_contains($userAgent, 'Edg/') => 'Edge',
                str_contains($userAgent, 'OPR/') => 'Opera',
                str_contains($userAgent, 'Firefox/'), str_contains($userAgent, 'FxiOS/') => 'Firefox',
                str_contains($userAgent, 'CriOS/'), str_contains($userAgent, 'Chrome/') => 'Chrome',
                str_contains($userAgent, 'Safari/') => 'Safari',
                default => null,
            },
            match (true) {
                str_contains($userAgent, 'iPhone') => 'iPhone',
                str_contains($userAgent, 'iPad') => 'iPad',
                str_contains($userAgent, 'Mac OS X') => 'macOS',
                str_contains($userAgent, 'Android') => 'Android',
                str_contains($userAgent, 'Windows') => 'Windows',
                str_contains($userAgent, 'CrOS') => 'ChromeOS',
                str_contains($userAgent, 'Linux') => 'Linux',
                default => null,
            },
        );
    }
}

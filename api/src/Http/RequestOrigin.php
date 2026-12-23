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

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where a request came from, as much as may be kept or told: enough to recognise a place, not a person.
 */
final readonly class RequestOrigin
{
    private function __construct(
        public ?string $browser,
        public ?string $os,
        public ?string $ip,
    ) {
    }

    public static function of(Request $request): self
    {
        $summary = UserAgentSummary::of($request->headers->get('User-Agent'));

        return new self($summary->browser, $summary->os, self::anonymizedIp($request));
    }

    // a /24 or a /48
    public static function anonymizedIp(Request $request): ?string
    {
        $ip = $request->getClientIp();

        return null === $ip ? null : IpUtils::anonymize($ip, 1, 10);
    }
}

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

namespace App\EventListener;

use App\Api\Problem\ApiProblemResponse;
use App\Http\RequestPath;
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * CSRF protection for the cookie-authenticated JSON API, without a token: the browser tells us
 * where a request comes from. `Origin` is sent by fetch POST *and* by navigator.sendBeacon (the
 * read mark fired on pagehide), which a custom-header or double-submit scheme could not support.
 * Runs before the firewall so a forged request is refused before it authenticates.
 */
final class ApiCsrfListener
{
    #[AsEventListener(event: KernelEvents::REQUEST, before: [FirewallListener::class.'::onKernelRequest', TraceableFirewallListener::class.'::onKernelRequest'])]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !RequestPath::isUnder($request, '/api/web') || $request->isMethodSafe()) {
            return;
        }

        if ($this->isSameOrigin($request->headers->get('Sec-Fetch-Site'), $request->headers->get('Origin') ?? $request->headers->get('Referer'), $request->getSchemeAndHttpHost())) {
            return;
        }

        $event->setResponse(ApiProblemResponse::create(Response::HTTP_FORBIDDEN, 'csrf'));
    }

    private function isSameOrigin(?string $fetchSite, ?string $originOrReferer, string $schemeAndHost): bool
    {
        if (null !== $fetchSite) {
            return 'same-origin' === $fetchSite;
        }

        return null !== $originOrReferer && self::originOf($originOrReferer) === $schemeAndHost;
    }

    // scheme, host and port, the way Request::getSchemeAndHttpHost() writes them (default port omitted);
    // `Origin: null` and anything unparseable yield null, which matches nothing
    private static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $default = 'https' === $scheme ? 443 : 80;

        return $scheme.'://'.strtolower($parts['host']).(null === $port || $default === $port ? '' : ':'.$port);
    }
}

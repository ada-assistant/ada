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
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces ADA_CLI_MIN_VERSION on the device API. Runs before the firewall so an outdated client is told
 * to upgrade whether or not it is authenticated. The device authorization flow is exempt: an old client
 * must still be able to read its (RFC 8628) errors. A client that does not say who it is, or a
 * development build, is never refused.
 */
final class CliMinVersionListener
{
    public const HEADER = 'X-Ada-Cli-Min-Version';

    private readonly ?string $minVersion;

    public function __construct(
        #[Autowire('%env(default::ADA_CLI_MIN_VERSION)%')]
        ?string $minVersion = null,
    ) {
        $minVersion = null === $minVersion ? '' : trim($minVersion);
        $this->minVersion = '' === $minVersion ? null : $minVersion;
    }

    #[AsEventListener(event: KernelEvents::REQUEST, before: [FirewallListener::class.'::onKernelRequest', TraceableFirewallListener::class.'::onKernelRequest'])]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $min = $this->minVersion;

        if (null === $min || !$event->isMainRequest() || !self::isCliPath($request) || str_starts_with($request->getPathInfo(), '/api/cli/device/')) {
            return;
        }

        $version = self::clientVersion($request);
        if (null === $version || str_ends_with($version, '-dev') || version_compare($version, $min, '>=')) {
            return;
        }

        $event->setResponse(ApiProblemResponse::create(
            Response::HTTP_UPGRADE_REQUIRED,
            'upgrade_required',
            \sprintf('This server requires ada-cli %s or newer.', $min),
            [self::HEADER => $min],
        ));
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (null === $this->minVersion || !$event->isMainRequest() || !self::isCliPath($event->getRequest())) {
            return;
        }

        $event->getResponse()->headers->set(self::HEADER, $this->minVersion);
    }

    private static function isCliPath(Request $request): bool
    {
        $path = $request->getPathInfo();

        return '/api/cli' === $path || str_starts_with($path, '/api/cli/');
    }

    private static function clientVersion(Request $request): ?string
    {
        return 1 === preg_match('#^ada-cli/(\d\S*)#', (string) $request->headers->get('User-Agent'), $m) ? $m[1] : null;
    }
}

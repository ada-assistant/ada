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

use App\Http\RequestPath;
use App\Security\FreshAuthentication;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Every administration request that changes something needs credentials typed a moment ago: a
 * session left open, or a remember-me cookie, must not be enough to run the instance. Checked
 * here once, so that a route added later cannot forget it.
 */
final readonly class AdminFreshAuthenticationListener
{
    public const string PATH_PREFIX = '/api/web/admin';

    public function __construct(private FreshAuthentication $freshAuthentication)
    {
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER)]
    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->isMethodSafe() || !RequestPath::isUnder($request, self::PATH_PREFIX)) {
            return;
        }

        $this->freshAuthentication->require();
    }
}

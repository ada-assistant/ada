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

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A path that matches no route has no `_format` default, so its 404 would be the HTML error page.
 * Everything under /api answers in JSON, whether or not a route claimed the request.
 */
final class ApiErrorFormatListener
{
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 512)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($event->isMainRequest() && str_starts_with($request->getPathInfo(), '/api/') && !$request->attributes->has('_format')) {
            $request->attributes->set('_format', 'json');
        }
    }
}

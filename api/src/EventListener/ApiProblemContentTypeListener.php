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
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The framework renders the RFC 7807 body but labels it with the request format's mime type
 * (`application/json`); the error sub-request carries the `exception` attribute, so that is where
 * the label is corrected.
 */
final class ApiProblemContentTypeListener
{
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$request->attributes->has('exception') || !str_starts_with($request->getPathInfo(), '/api/') || !$response->isClientError() && !$response->isServerError()) {
            return;
        }

        if (str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')) {
            $response->headers->set('Content-Type', 'application/problem+json');
        }
    }
}

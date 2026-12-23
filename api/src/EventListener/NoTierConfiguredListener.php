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

use App\Ai\Tier\NoTierConfiguredException;
use App\Api\Problem\ApiProblemException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * An instance nobody configured yet answers a clear 409 wherever a tier is needed, instead of a
 * 500: the SPA tells the person to ask an administrator, and an administrator where to go.
 */
final class NoTierConfiguredListener
{
    public const string PROBLEM_CODE = 'not_configured';

    // before the listener that renders the problem
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 64)]
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof NoTierConfiguredException || !str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }

        $event->setThrowable(new ApiProblemException(Response::HTTP_CONFLICT, self::PROBLEM_CODE, 'The assistant is not configured yet: an administrator has to add a model.', $exception));
    }
}

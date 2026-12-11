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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\EventListener\DefaultLogoutListener;

/**
 * The firewall's default logout answer is a redirect to the login page, which a JSON client must
 * not follow. The default listener only answers when no response is set yet, so this one runs first.
 */
#[AsEventListener(dispatcher: 'security.event_dispatcher.main', before: DefaultLogoutListener::class)]
final class ApiLogoutListener
{
    public function __invoke(LogoutEvent $event): void
    {
        if (str_starts_with($event->getRequest()->getPathInfo(), '/api/web/')) {
            $event->setResponse(new Response(status: Response::HTTP_NO_CONTENT));
        }
    }
}

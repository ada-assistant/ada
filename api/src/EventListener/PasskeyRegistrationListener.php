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
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A passkey is a way to sign in that skips the password and the one-time code: the webauthn
 * bundle's own registration routes take a new one only from somebody who signed in a moment ago,
 * never from a session left open.
 */
final readonly class PasskeyRegistrationListener
{
    private const string PATH = '/api/web/profile/passkeys/register';

    public function __construct(private FreshAuthentication $freshAuthentication)
    {
    }

    // after the firewall, which is what knows who is asking
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && RequestPath::isUnder($event->getRequest(), self::PATH)) {
            $this->freshAuthentication->require();
        }
    }
}

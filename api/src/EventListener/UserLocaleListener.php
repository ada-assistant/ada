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

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Applies the signed-in user's language preference.
 *
 * A stored locale that is no longer enabled (a catalog removed since the user picked it) is
 * ignored, so the request keeps the application locale instead of silently rendering English
 * through the translator's fallback under a locale that has no catalog.
 *
 * Must run after the firewall — there is no user before it runs.
 */
#[AsEventListener(event: KernelEvents::REQUEST, after: [FirewallListener::class.'::onKernelRequest', TraceableFirewallListener::class.'::onKernelRequest'])]
final readonly class UserLocaleListener
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        private Security $security,
        private LocaleSwitcher $localeSwitcher,
        #[Autowire('%kernel.enabled_locales%')]
        private array $enabledLocales,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        $locale = $user->getLocale();
        if (null === $locale || !\in_array($locale, $this->enabledLocales, true)) {
            return;
        }

        // both calls are needed: running after the firewall also means running after
        // LocaleAwareListener (15), so setLocale() alone would never reach the translator
        $event->getRequest()->setLocale($locale);
        $this->localeSwitcher->setLocale($locale);
    }
}

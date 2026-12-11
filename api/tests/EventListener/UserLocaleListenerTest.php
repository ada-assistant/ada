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

namespace App\Tests\EventListener;

use App\Entity\User;
use App\EventListener\UserLocaleListener;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Translation\LocaleSwitcher;

final class UserLocaleListenerTest extends TestCase
{
    public function testItSetsBothTheRequestLocaleAndTheSwitcher(): void
    {
        $switcher = $this->switcher();
        $event = $this->event();

        ($this->listener($this->user('fr'), $switcher))($event);

        // the switcher is the load-bearing half: the request alone would never reach the translator
        self::assertSame('fr', $event->getRequest()->getLocale());
        self::assertSame('fr', $switcher->getLocale());
    }

    public function testAUserWithNoPreferenceKeepsTheApplicationLocale(): void
    {
        $switcher = $this->switcher();
        $event = $this->event();

        ($this->listener($this->user(null), $switcher))($event);

        self::assertSame('en', $event->getRequest()->getLocale());
        self::assertSame('en', $switcher->getLocale());
    }

    public function testALocaleThatIsNoLongerEnabledKeepsTheApplicationLocale(): void
    {
        $switcher = $this->switcher();
        $event = $this->event();

        ($this->listener($this->user('nl'), $switcher))($event);

        self::assertSame('en', $event->getRequest()->getLocale());
        self::assertSame('en', $switcher->getLocale());
    }

    public function testAnAnonymousVisitorKeepsTheApplicationLocale(): void
    {
        $switcher = $this->switcher();
        $event = $this->event();

        ($this->listener(null, $switcher))($event);

        self::assertSame('en', $event->getRequest()->getLocale());
        self::assertSame('en', $switcher->getLocale());
    }

    public function testASubRequestIsIgnored(): void
    {
        $switcher = $this->switcher();
        $event = $this->event(HttpKernelInterface::SUB_REQUEST);

        ($this->listener($this->user('fr'), $switcher))($event);

        self::assertSame('en', $switcher->getLocale());
    }

    private function listener(?User $user, LocaleSwitcher $switcher): UserLocaleListener
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new UserLocaleListener($security, $switcher, ['en', 'fr']);
    }

    private function user(?string $locale): User
    {
        return (new User())->setLocale($locale);
    }

    private function switcher(): LocaleSwitcher
    {
        return new LocaleSwitcher('en', []);
    }

    private function event(int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = Request::create('/');
        $request->setLocale('en');

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}

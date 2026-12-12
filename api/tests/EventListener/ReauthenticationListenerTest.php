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
use App\EventListener\ReauthenticationListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final class ReauthenticationListenerTest extends TestCase
{
    public function testAPassportOfAnotherAccountIsRefusedOnAReauthentication(): void
    {
        $this->expectException(BadCredentialsException::class);

        $this->listener(self::user(1), true)->onCheckPassport($this->event(self::user(2)));
    }

    public function testThePassportOfTheSignedInAccountPasses(): void
    {
        $this->listener(self::user(1), true)->onCheckPassport($this->event(self::user(1)));

        $this->addToAssertionCount(1);
    }

    public function testWithoutTheHeaderAnyAccountPasses(): void
    {
        $this->listener(self::user(1), false)->onCheckPassport($this->event(self::user(2)));

        $this->addToAssertionCount(1);
    }

    public function testWithoutASessionAnyAccountPasses(): void
    {
        $this->listener(null, true)->onCheckPassport($this->event(self::user(2)));

        $this->addToAssertionCount(1);
    }

    private static function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }

    private function listener(?User $signedIn, bool $header): ReauthenticationListener
    {
        $storage = new TokenStorage();
        if (null !== $signedIn) {
            $storage->setToken(new UsernamePasswordToken($signedIn, 'main', []));
        }
        $request = new Request();
        if ($header) {
            $request->headers->set(ReauthenticationListener::HEADER, '1');
        }
        $stack = new RequestStack();
        $stack->push($request);

        return new ReauthenticationListener($storage, $stack);
    }

    private function event(User $candidate): CheckPassportEvent
    {
        return new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), new SelfValidatingPassport(new UserBadge('x', static fn () => $candidate)));
    }
}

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

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\UserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UserCheckerTest extends TestCase
{
    public function testABlockedUserIsRefusedBeforeAuthentication(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => "translated:$id");

        try {
            (new UserChecker($translator))->checkPreAuth((new User())->setIsBlocked(true));
            self::fail('A blocked user must be refused.');
        } catch (CustomUserMessageAccountStatusException $e) {
            self::assertSame('translated:security.user_checker.blocked', $e->getMessageKey());
        }
    }

    public function testAnActiveUserPasses(): void
    {
        $checker = new UserChecker($this->createStub(TranslatorInterface::class));

        $checker->checkPreAuth(new User());
        $checker->checkPostAuth(new User());

        $this->expectNotToPerformAssertions();
    }

    public function testAForeignUserImplementationIsIgnored(): void
    {
        $checker = new UserChecker($this->createStub(TranslatorInterface::class));

        $checker->checkPreAuth(new InMemoryUser('someone', null));

        $this->expectNotToPerformAssertions();
    }
}

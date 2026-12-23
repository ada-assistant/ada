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

namespace App\Tests\User;

use App\Config\InstanceConfigStore;
use App\Entity\User;
use App\Entity\WebSession;
use App\Enum\WebSessionMethod;
use App\Factory\UserFactory;
use App\Repository\ResetPasswordRequestRepository;
use App\Repository\UserRepository;
use App\Repository\WebSessionRepository;
use App\User\UserAdministration;
use App\User\UserAdministrationException;
use App\User\UserChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class UserAdministrationTest extends KernelTestCase
{
    public function testItCreatesAnAccountWithoutPassword(): void
    {
        $user = $this->administration()->create(' New@Example.com ', ' Ada ', '', null, true, 10, 20);

        self::assertSame('new@example.com', $user->getEmail());
        self::assertSame('Ada', $user->getFirstName());
        self::assertNull($user->getLastName());
        self::assertFalse($user->hasPassword());
        self::assertTrue($user->isAdmin());
        self::assertSame(10, $user->getInputTokenQuota());
        self::assertSame(20, $user->getOutputTokenQuota());
    }

    public function testANewAccountStartsWithTheInstanceDefaultQuota(): void
    {
        $store = self::getContainer()->get(InstanceConfigStore::class);
        $document = $store->current()->toArray();
        $document['advanced']['quota'] = ['default_input' => 1234];
        $store->save($document, $store->revision());

        $user = $this->administration()->create('new@example.com');
        $given = $this->administration()->create('other@example.com', inputQuota: 5);

        // what is not set keeps the application's own
        self::assertSame([1234, 1_000_000], [$user->getInputTokenQuota(), $user->getOutputTokenQuota()]);
        self::assertSame(5, $given->getInputTokenQuota());
    }

    public function testItRefusesATakenOrInvalidEmailAndANegativeQuota(): void
    {
        UserFactory::createOne(['email' => 'taken@example.com']);
        $user = UserFactory::createOne(['email' => 'user@example.com']);

        $this->assertRefused(UserAdministrationException::EMAIL_TAKEN, fn () => $this->administration()->create('TAKEN@example.com'));
        $this->assertRefused(UserAdministrationException::INVALID_EMAIL, fn () => $this->administration()->create('nope'));
        $this->assertRefused(UserAdministrationException::EMAIL_TAKEN, fn () => $this->administration()->update($user, new UserChanges(email: 'taken@example.com')));
        $this->assertRefused(UserAdministrationException::INVALID_QUOTA, fn () => $this->administration()->update($user, new UserChanges(inputQuota: -1)));

        // its own address, whatever the case, is not taken
        $this->administration()->update($user, new UserChanges(email: 'USER@example.com'));
        self::assertSame('user@example.com', $user->getEmail());
    }

    public function testANewEmailClosesTheSessionsAndAnUnchangedOneDoesNot(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $this->openSession($user);

        $resetRequests = self::getContainer()->get(ResetPasswordRequestRepository::class);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);

        $this->administration()->update($user, new UserChanges(email: 'user@example.com', firstName: 'Ada'));
        self::assertCount(1, $this->sessions()->findByOwner($user));
        self::assertSame(1, $resetRequests->count(['user' => $user]));

        self::assertEmailCount(0);

        // the console has no actor: an administrator all the same
        $this->administration()->update($user, new UserChanges(email: 'moved@example.com'));
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'user@example.com');
        self::assertCount(0, $this->sessions()->findByOwner($user));
        // the link sent to the old address is dead
        self::assertSame(0, $resetRequests->count(['user' => $user]));
    }

    public function testOnlyAnAddressSetByAnotherAccountHoldsThePasswordReset(): void
    {
        $admin = UserFactory::createOne(['email' => 'admin@example.com', 'roles' => ['ROLE_ADMIN']]);
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $administration = $this->administration();

        $administration->update($user, new UserChanges(firstName: 'Ada'), $admin);
        self::assertFalse($administration->holdsPasswordReset($user));

        // the console
        $administration->update($user, new UserChanges(email: 'first@example.com'));
        self::assertFalse($administration->holdsPasswordReset($user));

        $administration->update($user, new UserChanges(email: 'second@example.com'), $user);
        self::assertFalse($administration->holdsPasswordReset($user));

        $administration->update($user, new UserChanges(email: 'third@example.com'), $admin);
        self::assertTrue($administration->holdsPasswordReset($user));
    }

    public function testChangingTheRoleClosesTheSessions(): void
    {
        UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        $user = UserFactory::createOne();
        $this->openSession($user);

        $this->administration()->setAdmin($user, true);

        self::assertTrue($user->isAdmin());
        self::assertCount(0, $this->sessions()->findByOwner($user));

        $this->openSession($user);
        $this->administration()->setAdmin($user, false);

        self::assertFalse($user->isAdmin());
        self::assertCount(0, $this->sessions()->findByOwner($user));
    }

    public function testBlockingClosesTheSessions(): void
    {
        $user = UserFactory::createOne();
        $this->openSession($user);

        $this->administration()->block($user);

        self::assertTrue($user->isBlocked());
        self::assertCount(0, $this->sessions()->findByOwner($user));
    }

    public function testTheLastActiveAdministratorCannotBeDemotedBlockedOrDeleted(): void
    {
        $boss = UserFactory::createOne(['email' => 'boss@example.com', 'roles' => [User::ROLE_ADMIN]]);
        // a blocked administrator cannot sign in: it does not count
        UserFactory::createOne(['roles' => [User::ROLE_ADMIN], 'isBlocked' => true]);

        $this->assertRefused(UserAdministrationException::LAST_ADMIN, fn () => $this->administration()->setAdmin($boss, false));
        $this->assertRefused(UserAdministrationException::LAST_ADMIN, fn () => $this->administration()->block($boss));
        $this->assertRefused(UserAdministrationException::LAST_ADMIN, fn () => $this->administration()->delete($boss));

        self::assertTrue($boss->isAdmin());
        self::assertFalse($boss->isBlocked());
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('boss@example.com'));
    }

    public function testAnAdministratorWithAPeerCanLeave(): void
    {
        $boss = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        $peer = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);

        $this->administration()->setAdmin($boss, false);
        self::assertFalse($boss->isAdmin());

        $this->assertRefused(UserAdministrationException::LAST_ADMIN, fn () => $this->administration()->delete($peer));
    }

    public function testAnInstanceWithoutAdministratorIsLeftAlone(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);

        $this->administration()->block($user);
        $this->administration()->delete($user);

        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('user@example.com'));
    }

    public function testAnAdministratorCannotBlockOrDemoteItselfFromTheWeb(): void
    {
        $boss = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);

        $this->assertRefused(UserAdministrationException::SELF_ACTION, fn () => $this->administration()->block($boss, $boss));
        $this->assertRefused(UserAdministrationException::SELF_ACTION, fn () => $this->administration()->setAdmin($boss, false, $boss));
    }

    private function assertRefused(string $reason, \Closure $action): void
    {
        try {
            $action();
            self::fail(\sprintf('Expected a "%s" refusal.', $reason));
        } catch (UserAdministrationException $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    private function openSession(User $user): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new WebSession($user, hash('sha256', random_bytes(8)), WebSessionMethod::PASSWORD, new \DateTimeImmutable()));
        $em->flush();
    }

    private function administration(): UserAdministration
    {
        return self::getContainer()->get(UserAdministration::class);
    }

    private function sessions(): WebSessionRepository
    {
        return self::getContainer()->get(WebSessionRepository::class);
    }
}

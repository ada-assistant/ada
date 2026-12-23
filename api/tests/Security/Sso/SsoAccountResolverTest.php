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

namespace App\Tests\Security\Sso;

use App\Audit\AuditLogger;
use App\Entity\User;
use App\Entity\UserIdentity;
use App\Factory\UserFactory;
use App\Repository\PasskeyRepository;
use App\Repository\UserIdentityRepository;
use App\Repository\UserRepository;
use App\Security\Sso\SsoAccountPolicy;
use App\Security\Sso\SsoAccountResolver;
use App\Security\Sso\SsoException;
use App\Security\Sso\SsoIdentity;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SsoAccountResolverTest extends KernelTestCase
{
    public function testAKnownIdentitySignsInToItsAccountWhateverTheEmail(): void
    {
        $user = UserFactory::createOne(['email' => 'ada@example.test']);
        $this->link($user, 'sub-1');

        $resolved = $this->resolve(new SsoIdentity('authelia', 'sub-1', 'someone-else@example.test', true), new SsoAccountPolicy(linkByEmail: false));

        self::assertSame($user->getId(), $resolved->getId());
        self::assertNotNull($this->identities()->findOneBySubject('authelia', 'sub-1')->getLastUsedAt());
    }

    public function testTheSameSubjectAtAnotherProviderIsAnotherIdentity(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');

        $this->expectException(SsoException::class);
        $this->resolve(new SsoIdentity('other', 'sub-1'), new SsoAccountPolicy());
    }

    public function testAnAccountNobodySignsInToYetIsLinkedThroughItsVerifiedEmail(): void
    {
        $user = UserFactory::new()->ssoOnly()->create(['email' => 'ada@example.test']);

        $resolved = $this->resolve(new SsoIdentity('authelia', 'sub-1', 'ada@example.test', true), new SsoAccountPolicy());

        self::assertSame($user->getId(), $resolved->getId());
        $link = $this->identities()->findOneBySubject('authelia', 'sub-1');
        self::assertSame($user->getId(), $link->getUser()->getId());
        self::assertSame('ada@example.test', $link->getEmail());
    }

    public function testAnUnverifiedEmailLinksNothing(): void
    {
        UserFactory::createOne(['email' => 'ada@example.test']);

        $this->assertRefused(SsoException::EMAIL_UNVERIFIED, new SsoIdentity('authelia', 'sub-1', 'ada@example.test', false), new SsoAccountPolicy());
        self::assertNull($this->identities()->findOneBySubject('authelia', 'sub-1'));
    }

    public function testAnAccountWithAPasswordIsLeftToItsOwnerToLink(): void
    {
        UserFactory::createOne(['email' => 'ada@example.test']);

        $this->assertRefused(SsoException::LINK_REQUIRED, new SsoIdentity('authelia', 'sub-1', 'ada@example.test', true), new SsoAccountPolicy());
        self::assertNull($this->identities()->findOneBySubject('authelia', 'sub-1'));
    }

    public function testAnAccountThatAlreadyHasAnIdentityIsLeftToItsOwnerToLink(): void
    {
        $this->link(UserFactory::new()->ssoOnly()->create(['email' => 'ada@example.test']), 'sub-1');

        $this->assertRefused(SsoException::LINK_REQUIRED, new SsoIdentity('other', 'sub-2', 'ada@example.test', true), new SsoAccountPolicy());
        self::assertNull($this->identities()->findOneBySubject('other', 'sub-2'));
    }

    public function testABlockedAccountIsNotLinked(): void
    {
        UserFactory::new()->ssoOnly()->create(['email' => 'ada@example.test', 'isBlocked' => true]);

        $this->assertRefused(SsoException::BLOCKED, new SsoIdentity('authelia', 'sub-1', 'ada@example.test', true), new SsoAccountPolicy());
        self::assertNull($this->identities()->findOneBySubject('authelia', 'sub-1'));
    }

    public function testAReauthenticationOnlyAcceptsTheIdentityOfTheAccount(): void
    {
        $user = UserFactory::createOne();
        $other = UserFactory::createOne();
        $this->link($user, 'sub-1');
        $this->link($other, 'sub-2');
        $expected = $this->users()->find($user->getId());

        self::assertSame($user->getId(), $this->resolve(new SsoIdentity('authelia', 'sub-1'), new SsoAccountPolicy(), $expected)->getId());
        $this->assertRefused(SsoException::FAILED, new SsoIdentity('authelia', 'sub-2'), new SsoAccountPolicy(), $expected);
        self::assertNull($this->identities()->findOneBySubject('authelia', 'sub-2')->getLastUsedAt());
        $this->assertRefused(SsoException::FAILED, new SsoIdentity('authelia', 'sub-3', 'new@example.test', true), new SsoAccountPolicy(autoCreate: true), $expected);
        self::assertNull($this->users()->findOneByEmail('new@example.test'));
    }

    public function testASubjectIsAnExactString(): void
    {
        // what a database whose collation ignores case and accents would answer for "ANDRE"
        $near = new UserIdentity(new User(), 'authelia', 'andré');
        $identities = $this->createStub(UserIdentityRepository::class);
        $identities->method('findOneBySubject')->willReturn($near);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $resolver = new SsoAccountResolver($em, $this->users(), $identities, self::getContainer()->get(PasskeyRepository::class), new NullLogger(), self::getContainer()->get(AuditLogger::class));

        try {
            $resolver->resolve(new SsoIdentity('authelia', 'ANDRE', 'andre@example.test', true), new SsoAccountPolicy(autoCreate: true));
            self::fail('A near match must not sign in.');
        } catch (SsoException $e) {
            self::assertSame(SsoException::FAILED, $e->errorCode());
        }
    }

    public function testAnIdentityOnlySignsInUnderTheIssuerItWasMadeWith(): void
    {
        $user = UserFactory::createOne(['email' => 'ada@example.test']);
        $this->link($user, 'sub-1');

        // made before issuers were kept: it takes the one it is first used with
        $this->resolve(new SsoIdentity('authelia', 'sub-1', issuer: 'https://idp.test'), new SsoAccountPolicy());
        self::assertSame('https://idp.test', $this->identities()->findOneBySubject('authelia', 'sub-1')->getIssuer());
        self::assertSame($user->getId(), $this->resolve(new SsoIdentity('authelia', 'sub-1', issuer: 'https://idp.test'), new SsoAccountPolicy())->getId());

        // the same provider id answering for someone else's issuer names other people
        $forged = new SsoIdentity('authelia', 'sub-1', 'ada@example.test', true, issuer: 'https://evil.test');
        $this->assertRefused(SsoException::LINK_REQUIRED, $forged, new SsoAccountPolicy(linkByEmail: true, autoCreate: true));
        $this->assertRefused(SsoException::LINK_REQUIRED, new SsoIdentity('authelia', 'sub-1'), new SsoAccountPolicy());
        self::assertSame('https://idp.test', $this->identities()->findOneBySubject('authelia', 'sub-1')->getIssuer());
    }

    public function testANewIdentityKeepsItsIssuerAndItsOwnerMovesItByAttachingAgain(): void
    {
        $user = $this->users()->find(UserFactory::createOne()->getId());
        $resolver = self::getContainer()->get(SsoAccountResolver::class);

        $resolver->attach($user, new SsoIdentity('authelia', 'sub-1', issuer: 'https://idp.test'));
        self::assertSame('https://idp.test', $this->identities()->findOneBySubject('authelia', 'sub-1')->getIssuer());

        $resolver->attach($user, new SsoIdentity('authelia', 'sub-1', issuer: 'https://moved.test'));
        self::assertSame('https://moved.test', $this->identities()->findOneBySubject('authelia', 'sub-1')->getIssuer());
        self::assertSame($user->getId(), $this->resolve(new SsoIdentity('authelia', 'sub-1', issuer: 'https://moved.test'), new SsoAccountPolicy())->getId());
    }

    public function testAnAccountAttachesAnIdentityWhateverItsEmail(): void
    {
        $user = UserFactory::createOne(['email' => 'ada@example.test']);
        $managed = $this->users()->find($user->getId());
        $resolver = self::getContainer()->get(SsoAccountResolver::class);

        $resolver->attach($managed, new SsoIdentity('authelia', 'sub-1', 'someone-else@idp.test'));
        // asked twice, attached once
        $resolver->attach($managed, new SsoIdentity('authelia', 'sub-1'));

        $links = $this->identities()->findBy(['provider' => 'authelia', 'subject' => 'sub-1']);
        self::assertCount(1, $links);
        self::assertSame($user->getId(), $links[0]->getUser()->getId());
        self::assertSame('someone-else@idp.test', $links[0]->getEmail());
    }

    public function testAnIdentityOfAnotherAccountIsNotAttached(): void
    {
        $this->link(UserFactory::createOne(), 'sub-1');
        $user = $this->users()->find(UserFactory::createOne()->getId());

        try {
            self::getContainer()->get(SsoAccountResolver::class)->attach($user, new SsoIdentity('authelia', 'sub-1'));
            self::fail('The identity belongs to someone else.');
        } catch (SsoException $e) {
            self::assertSame(SsoException::IDENTITY_TAKEN, $e->errorCode());
        }
        self::assertCount(1, $this->identities()->findAll());
    }

    public function testLinkingByEmailCanBeSwitchedOff(): void
    {
        UserFactory::createOne(['email' => 'ada@example.test']);

        $this->assertRefused(SsoException::UNKNOWN_ACCOUNT, new SsoIdentity('authelia', 'sub-1', 'ada@example.test', true), new SsoAccountPolicy(linkByEmail: false));
    }

    public function testNothingIsCreatedUnlessThePolicySaysSo(): void
    {
        $this->assertRefused(SsoException::UNKNOWN_ACCOUNT, new SsoIdentity('authelia', 'sub-1', 'new@example.test', true), new SsoAccountPolicy());
        self::assertNull($this->users()->findOneByEmail('new@example.test'));
    }

    public function testAnAccountIsCreatedWithoutPasswordWhenThePolicyAllowsIt(): void
    {
        $resolved = $this->resolve(
            new SsoIdentity('authelia', 'sub-1', ' new@example.test ', true, 'Grace', 'Hopper'),
            new SsoAccountPolicy(autoCreate: true),
        );

        self::assertSame('new@example.test', $resolved->getEmail());
        self::assertSame('Grace', $resolved->getFirstName());
        self::assertSame('Hopper', $resolved->getLastName());
        self::assertFalse($resolved->hasPassword());
        self::assertSame(['ROLE_USER'], $resolved->getRoles());
        self::assertNotNull($this->identities()->findOneBySubject('authelia', 'sub-1'));
    }

    public function testNoAccountIsCreatedForAnUnverifiedEmail(): void
    {
        $this->assertRefused(SsoException::EMAIL_UNVERIFIED, new SsoIdentity('authelia', 'sub-1', 'new@example.test', false), new SsoAccountPolicy(autoCreate: true));
        self::assertNull($this->users()->findOneByEmail('new@example.test'));
    }

    public function testWithoutAUsableEmailThereIsNothingToLinkOrCreate(): void
    {
        foreach ([null, '', 'not-an-email', str_repeat('a', 180).'@example.test'] as $email) {
            $this->assertRefused(SsoException::UNKNOWN_ACCOUNT, new SsoIdentity('authelia', 'sub-1', $email, true), new SsoAccountPolicy(autoCreate: true));
        }
    }

    private function resolve(SsoIdentity $identity, SsoAccountPolicy $policy, ?User $expected = null): User
    {
        return self::getContainer()->get(SsoAccountResolver::class)->resolve($identity, $policy, $expected);
    }

    private function assertRefused(string $code, SsoIdentity $identity, SsoAccountPolicy $policy, ?User $expected = null): void
    {
        try {
            $this->resolve($identity, $policy, $expected);
        } catch (SsoException $e) {
            self::assertSame($code, $e->errorCode());

            return;
        }

        self::fail('The identity should have been refused.');
    }

    private function link(User $user, string $subject): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new UserIdentity($em->getReference(User::class, $user->getId()), 'authelia', $subject));
        $em->flush();
    }

    private function identities(): UserIdentityRepository
    {
        return self::getContainer()->get(UserIdentityRepository::class);
    }

    private function users(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }
}

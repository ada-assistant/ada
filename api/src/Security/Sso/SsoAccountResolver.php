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

namespace App\Security\Sso;

use App\Audit\AuditLogger;
use App\Entity\User;
use App\Entity\UserIdentity;
use App\Enum\AuditAction;
use App\Repository\PasskeyRepository;
use App\Repository\UserIdentityRepository;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds the account an identity signs in to, or says why there is none. The order is the safe one: the
 * (provider, subject) pair first, then — only when the provider verified the address — the e-mail, then creation.
 * The e-mail only ever finds an account nobody can sign in to yet: the address of a profile is not verified, so
 * an account that has a password, a passkey or an identity is attached by its owner, from the profile (`attach()`).
 * Nothing is written before every refusal had its say.
 */
final readonly class SsoAccountResolver
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $users,
        private UserIdentityRepository $identities,
        private PasskeyRepository $passkeys,
        private LoggerInterface $logger,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param User|null $expected the account a re-authentication is for: any other answer is refused
     *
     * @throws SsoException
     */
    public function resolve(SsoIdentity $identity, SsoAccountPolicy $policy, ?User $expected = null): User
    {
        $linked = $this->find($identity);
        if (null !== $linked) {
            if (!$this->sameIssuer($linked, $identity)) {
                throw new SsoException(SsoException::LINK_REQUIRED, 'The identity was attached under another issuer: its owner attaches it again.');
            }
            $user = $linked->getUser() ?? throw new SsoException(SsoException::UNKNOWN_ACCOUNT);
            if (null !== $expected && $expected->getId() !== $user->getId()) {
                throw new SsoException(SsoException::FAILED, 'The re-authentication answered for another account.');
            }
            $linked->setLastUsedAt(new \DateTimeImmutable());
            $this->em->flush();

            return $user;
        }

        if (null !== $expected) {
            throw new SsoException(SsoException::FAILED, 'The re-authentication answered with an identity the account does not hold.');
        }

        $email = null !== $identity->email ? trim($identity->email) : '';
        if ('' === $email || mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new SsoException(SsoException::UNKNOWN_ACCOUNT, 'The provider gave no usable e-mail address.');
        }

        $existing = $this->users->findOneByEmail($email);
        if (null !== $existing) {
            if (!$policy->linkByEmail) {
                throw new SsoException(SsoException::UNKNOWN_ACCOUNT, 'An account has this address but linking by e-mail is off.');
            }
            // an unverified address proves nothing: anyone could claim it at the provider
            $this->requireVerified($identity);
            if ($existing->isBlocked()) {
                throw new SsoException(SsoException::BLOCKED);
            }
            // someone already signs in to this account, and anyone may have typed this address in their profile
            if ($existing->hasPassword() || $this->passkeys->count(['user' => $existing]) > 0 || $this->identities->count(['user' => $existing]) > 0) {
                throw new SsoException(SsoException::LINK_REQUIRED, 'An account has this address and another way to sign in: its owner attaches the identity.');
            }

            return $this->link($existing, $identity);
        }

        if (!$policy->autoCreate) {
            throw new SsoException(SsoException::UNKNOWN_ACCOUNT, 'No account has this address and creation is off.');
        }
        // an account made for an unverified address could be squatted by someone who does not own it
        $this->requireVerified($identity);

        $user = (new User())
            ->setEmail($email)
            ->setFirstName($this->name($identity->firstName))
            ->setLastName($this->name($identity->lastName));
        $this->em->persist($user);
        $this->logger->info('An account was created from an SSO sign-in.', ['provider' => $identity->provider]);

        $this->link($user, $identity);
        $this->audit->record(AuditAction::ACCOUNT_CREATED, $user, context: ['method' => 'sso', 'provider' => $identity->provider]);

        return $user;
    }

    /**
     * Attaches an identity to the account that asked for it, signed in and from its profile.
     *
     * @throws SsoException
     */
    public function attach(User $user, SsoIdentity $identity): void
    {
        $linked = $this->find($identity);
        if (null === $linked) {
            $this->link($user, $identity);

            return;
        }

        if ($linked->getUser()?->getId() !== $user->getId()) {
            throw new SsoException(SsoException::IDENTITY_TAKEN, 'The identity is attached to another account.');
        }
        // its owner, signed in, vouches for the provider as it is now
        $linked->setIssuer(self::issuer($identity));
        $linked->setLastUsedAt(new \DateTimeImmutable());
        $this->em->flush();
    }

    private function find(SsoIdentity $identity): ?UserIdentity
    {
        $linked = $this->identities->findOneBySubject($identity->provider, $identity->subject);
        // the database compares without case or accents, a subject is an exact string: a near match is someone else
        if (null !== $linked && !hash_equals((string) $linked->getSubject(), $identity->subject)) {
            $this->logger->warning('An SSO subject differs from a stored one only by case, accents or spaces: it cannot sign in.', ['provider' => $identity->provider]);

            throw new SsoException(SsoException::FAILED, 'The subject collides with another one.');
        }

        return $linked;
    }

    // an identity made before issuers were kept takes the one it is first used with; the caller flushes
    private function sameIssuer(UserIdentity $linked, SsoIdentity $identity): bool
    {
        $issuer = self::issuer($identity);
        if (null === $linked->getIssuer()) {
            $linked->setIssuer($issuer);

            return true;
        }

        return null !== $issuer && hash_equals($linked->getIssuer(), $issuer);
    }

    private static function issuer(SsoIdentity $identity): ?string
    {
        return null === $identity->issuer ? null : mb_substr($identity->issuer, 0, 255);
    }

    private function requireVerified(SsoIdentity $identity): void
    {
        if (!$identity->emailVerified) {
            throw new SsoException(SsoException::EMAIL_UNVERIFIED, 'The provider did not verify the e-mail address.');
        }
    }

    private function link(User $user, SsoIdentity $identity): User
    {
        $link = new UserIdentity($user, $identity->provider, $identity->subject, null !== $identity->email ? mb_substr(trim($identity->email), 0, 180) : null);
        $link->setIssuer(self::issuer($identity))->setLastUsedAt(new \DateTimeImmutable());
        $this->em->persist($link);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException $e) {
            // the same first sign-in played twice at once: the other one won, the next attempt finds its work
            throw new SsoException(SsoException::FAILED, 'The identity or the account was created by a concurrent sign-in.', $e);
        }
        $this->logger->info('An SSO identity was linked to an account.', ['provider' => $identity->provider, 'owner_id' => $user->getId()]);
        $this->audit->record(AuditAction::IDENTITY_LINKED, $user, context: ['provider' => $identity->provider]);

        return $user;
    }

    private function name(?string $name): ?string
    {
        $name = null !== $name ? trim($name) : '';

        return '' === $name ? null : mb_substr($name, 0, 100);
    }
}

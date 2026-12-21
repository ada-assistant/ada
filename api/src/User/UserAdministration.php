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

namespace App\User;

use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Notification\NotificationDispatcher;
use App\Quota\TokenQuotaManager;
use App\Repository\UserRepository;
use App\Security\Totp\TotpManager;
use App\Security\WebSessionRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What an administrator does to an account, from the console and from the web alike. An actor is
 * the administrator signed in on the web; the console passes none.
 */
class UserAdministration
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TotpManager $totp,
        private readonly WebSessionRegistry $sessions,
        private readonly TokenQuotaManager $quota,
        private readonly NotificationDispatcher $notifications,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string|null $plainPassword null creates an account without password: its owner chooses one
     *                                   through the welcome link, or signs in through SSO only
     */
    public function create(
        string $email,
        ?string $firstName = null,
        ?string $lastName = null,
        #[\SensitiveParameter] ?string $plainPassword = null,
        bool $admin = false,
        ?int $inputQuota = null,
        ?int $outputQuota = null,
        ?User $actor = null,
    ): User {
        $user = (new User())
            ->setEmail($this->freeEmail($email, null))
            ->setFirstName(self::name($firstName))
            ->setLastName(self::name($lastName))
            ->setAdmin($admin);

        if (null !== $inputQuota) {
            $user->setInputTokenQuota(self::quota($inputQuota));
        }
        if (null !== $outputQuota) {
            $user->setOutputTokenQuota(self::quota($outputQuota));
        }
        if (null !== $plainPassword) {
            $user->setPassword($this->hasher->hashPassword($user, $plainPassword));
        }

        $this->em->persist($user);
        $this->em->flush();
        $this->log('created', $user, $actor);

        return $user;
    }

    public function update(User $user, UserChanges $changes, ?User $actor = null): void
    {
        $emailChanged = false;
        if (null !== $changes->email) {
            $before = $user->getEmail();
            $user->setEmail($this->freeEmail($changes->email, $user));
            $emailChanged = $before !== $user->getEmail();
        }
        if (null !== $changes->firstName) {
            $user->setFirstName(self::name($changes->firstName));
        }
        if (null !== $changes->lastName) {
            $user->setLastName(self::name($changes->lastName));
        }
        if (null !== $changes->inputQuota) {
            $user->setInputTokenQuota(self::quota($changes->inputQuota));
        }
        if (null !== $changes->outputQuota) {
            $user->setOutputTokenQuota(self::quota($changes->outputQuota));
        }

        $this->em->flush();
        // a new address can take the account over through a password reset: whoever held it is signed out,
        // and a link already sent to the old address opens nothing
        if ($emailChanged) {
            $this->sessions->closeEvery($user);
            $this->em->createQuery('DELETE FROM '.ResetPasswordRequest::class.' r WHERE r.user = :user')->setParameter('user', $user)->execute();
        }
        $this->log('updated', $user, $actor);
    }

    public function block(User $user, ?User $actor = null): void
    {
        if ($user->isBlocked()) {
            return;
        }
        $this->refuseOnSelf($user, $actor, 'You cannot block your own account.');

        $this->keepingAnAdmin($user, function () use ($user): void {
            $user->setIsBlocked(true);
            $this->em->flush();
        });
        // an open browser is not asked for its credentials again: blocking has to close it
        $this->sessions->closeEvery($user);
        $this->log('blocked', $user, $actor);
    }

    public function unblock(User $user, ?User $actor = null): void
    {
        if (!$user->isBlocked()) {
            return;
        }

        $user->setIsBlocked(false);
        $this->em->flush();
        $this->log('unblocked', $user, $actor);
    }

    public function setAdmin(User $user, bool $admin, ?User $actor = null): void
    {
        if ($user->isAdmin() === $admin) {
            return;
        }

        $change = function () use ($user, $admin): void {
            $user->setAdmin($admin);
            $this->em->flush();
        };

        if ($admin) {
            $change();
        } else {
            $this->refuseOnSelf($user, $actor, 'You cannot remove your own administrator role.');
            $this->keepingAnAdmin($user, $change);
        }

        // the session token keeps the roles it was opened with (User::isEqualTo() compares the id only)
        $this->sessions->closeEvery($user);
        $this->log($admin ? 'promoted' : 'demoted', $user, $actor);
    }

    public function resetQuota(User $user, ?User $actor = null): void
    {
        $this->quota->resetUsage($user);
        $this->log('quota_reset', $user, $actor);
    }

    public function disableTotp(User $user, ?User $actor = null): void
    {
        if (!$this->totp->isEnabled($user)) {
            return;
        }

        $this->totp->disable($user);
        $this->log('totp_disabled', $user, $actor);

        // the account just lost a protection it chose: its owner must hear of it
        $locale = $user->getLocale();
        $this->notifications->notify(
            $user,
            $this->translator->trans('notification.totp.removed.subject', locale: $locale),
            $this->translator->trans('notification.totp.removed.content', locale: $locale),
            NotificationImportance::HIGH,
            '/profile/security',
            kind: NotificationKind::SYSTEM,
        );
    }

    public function delete(User $user, ?User $actor = null): void
    {
        $id = $user->getId();

        // through the ORM: its cascades reach the conversations, and through them the files on disk
        $this->keepingAnAdmin($user, function () use ($user): void {
            $this->em->remove($user);
            $this->em->flush();
        });
        $this->logger->info('Account deleted.', ['owner_id' => $id, 'actor_id' => $actor?->getId()]);
    }

    /**
     * Runs a change that takes an active administrator away, unless it is the last one. An instance
     * that has no administrator yet is left alone. The administrators' rows are locked meanwhile, so
     * two of them cannot each remove the other.
     */
    private function keepingAnAdmin(User $user, \Closure $change): void
    {
        if (!$user->isAdmin() || $user->isBlocked()) {
            $change();

            return;
        }

        $this->em->wrapInTransaction(function () use ($user, $change): void {
            if ([$user->getId()] === $this->users->findActiveAdminIds(lock: true)) {
                throw new UserAdministrationException(UserAdministrationException::LAST_ADMIN, \sprintf('%s is the last administrator: give the role to someone else first.', $user->getEmail()));
            }

            $change();
        });
    }

    private function refuseOnSelf(User $user, ?User $actor, string $message): void
    {
        if (null !== $actor && $actor->getId() === $user->getId()) {
            throw new UserAdministrationException(UserAdministrationException::SELF_ACTION, $message);
        }
    }

    private function freeEmail(string $email, ?User $except): string
    {
        $email = trim($email);
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new UserAdministrationException(UserAdministrationException::INVALID_EMAIL, \sprintf('"%s" is not a valid email address.', $email));
        }

        $holder = $this->users->findOneByEmail($email);
        if (null !== $holder && $holder->getId() !== $except?->getId()) {
            throw new UserAdministrationException(UserAdministrationException::EMAIL_TAKEN, \sprintf('A user with the email "%s" already exists.', $email));
        }

        return $email;
    }

    private static function name(?string $name): ?string
    {
        return null === $name || '' === trim($name) ? null : trim($name);
    }

    private static function quota(int $quota): int
    {
        if ($quota < 0) {
            throw new UserAdministrationException(UserAdministrationException::INVALID_QUOTA, 'Quotas must be zero or positive.');
        }

        return $quota;
    }

    private function log(string $action, User $user, ?User $actor): void
    {
        $this->logger->info('Account '.$action.'.', ['owner_id' => $user->getId(), 'actor_id' => $actor?->getId()]);
    }
}

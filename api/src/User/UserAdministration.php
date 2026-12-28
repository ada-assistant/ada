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

use App\Artifact\UploadedFileStorage;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Config\InstanceConfigStore;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use App\Quota\TokenQuotaManager;
use App\Repository\ArtifactRepository;
use App\Repository\UserRepository;
use App\Security\SecurityAlerts;
use App\Security\Totp\TotpManager;
use App\Security\WebSessionRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * What an administrator does to an account, from the console and from the web alike. An actor is
 * the administrator signed in on the web; the console passes none.
 */
class UserAdministration
{
    private const int RESET_HOLD_SECONDS = 86400;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TotpManager $totp,
        private readonly WebSessionRegistry $sessions,
        private readonly TokenQuotaManager $quota,
        private readonly SecurityAlerts $alerts,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        private readonly InstanceConfigStore $config,
        private readonly ClockInterface $clock,
        private readonly ArtifactRepository $artifacts,
        private readonly UploadedFileStorage $uploadedFiles,
    ) {
    }

    /**
     * An administrator who gives an account an address of their own could have its password reset sent there. The
     * owner is told at the previous address when it changes: for a day no reset leaves, which is their time to react.
     */
    public function holdsPasswordReset(User $user): bool
    {
        $changedAt = $user->getEmailChangedByAdminAt();

        return null !== $changedAt && $this->clock->now()->getTimestamp() - $changedAt->getTimestamp() < self::RESET_HOLD_SECONDS;
    }

    /**
     * @param string|null      $plainPassword null creates an account without password: its owner chooses one
     *                                        through the welcome link, or signs in through SSO only
     * @param AuditOrigin|null $origin        where from, when it is neither an administrator nor the console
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
        ?AuditOrigin $origin = null,
    ): User {
        $user = (new User())
            ->setEmail($this->freeEmail($email, null))
            ->setFirstName(self::name($firstName))
            ->setLastName(self::name($lastName))
            ->setAdmin($admin);

        $default = $this->config->current()->defaultQuota();
        if (null !== ($inputQuota ??= $default['input'])) {
            $user->setInputTokenQuota(self::quota($inputQuota));
        }
        if (null !== ($outputQuota ??= $default['output'])) {
            $user->setOutputTokenQuota(self::quota($outputQuota));
        }
        if (null !== $plainPassword) {
            $user->setPassword($this->hasher->hashPassword($user, $plainPassword));
        }

        $this->em->persist($user);
        $this->em->flush();
        $this->log('created', $user, $actor);
        $this->journal(AuditAction::ADMIN_USER_CREATED, $user, $actor, ['admin' => $admin], $origin);

        return $user;
    }

    public function update(User $user, UserChanges $changes, ?User $actor = null): void
    {
        $before = (string) $user->getEmail();
        $previous = self::editable($user);
        $emailChanged = false;
        if (null !== $changes->email) {
            $user->setEmail($this->freeEmail($changes->email, $user));
            $emailChanged = $before !== $user->getEmail();
            // the console is the host's owner, who needs no reset to get in
            if ($emailChanged && null !== $actor && $actor->getId() !== $user->getId()) {
                $user->setEmailChangedByAdminAt(\DateTimeImmutable::createFromInterface($this->clock->now()));
            }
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
            $this->alerts->emailChanged($user, $before, $actor);
        }
        $this->log('updated', $user, $actor);

        // the names of what changed, never the values, quotas apart
        $current = self::editable($user);
        $fields = array_keys(array_diff_assoc($current, $previous));
        if ([] !== $fields) {
            $this->journal(AuditAction::ADMIN_USER_UPDATED, $user, $actor, [
                'fields' => implode(',', $fields),
                'input_quota' => \in_array('input_quota', $fields, true) ? $current['input_quota'] : null,
                'output_quota' => \in_array('output_quota', $fields, true) ? $current['output_quota'] : null,
            ]);
        }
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
        $this->journal(AuditAction::ADMIN_USER_BLOCKED, $user, $actor);
    }

    public function unblock(User $user, ?User $actor = null): void
    {
        if (!$user->isBlocked()) {
            return;
        }

        $user->setIsBlocked(false);
        $this->em->flush();
        $this->log('unblocked', $user, $actor);
        $this->journal(AuditAction::ADMIN_USER_UNBLOCKED, $user, $actor);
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
        $this->journal(AuditAction::ADMIN_ROLE_CHANGED, $user, $actor, ['admin' => $admin]);
    }

    public function resetQuota(User $user, ?User $actor = null): void
    {
        $this->quota->resetUsage($user);
        $this->log('quota_reset', $user, $actor);
        $this->journal(AuditAction::ADMIN_QUOTA_RESET, $user, $actor);
    }

    public function disableTotp(User $user, ?User $actor = null): void
    {
        if (!$this->totp->isEnabled($user)) {
            return;
        }

        $this->totp->disable($user);
        $this->log('totp_disabled', $user, $actor);
        $this->journal(AuditAction::ADMIN_TOTP_REMOVED, $user, $actor);

        // the account just lost a protection it chose: its owner must hear of it
        $this->alerts->totpRemoved($user);
    }

    public function delete(User $user, ?User $actor = null): void
    {
        // read before the removal: the entity loses its id, and the line cannot point at an account that is gone
        $target = new AuditTarget('user', $user->getId(), $user->getEmail());
        $id = $user->getId();
        $self = null !== $actor && $actor->getId() === $id;
        $actorLabel = $actor?->getEmail();

        // the database takes the artifacts with the account, so nothing would tell the files of the imported ones
        $uploads = $this->artifacts->findUploadsOf($user);

        // through the ORM: its cascades reach the conversations, and through them the files on disk
        $this->keepingAnAdmin($user, function () use ($user): void {
            $this->em->remove($user);
            $this->em->flush();
        });
        foreach ($uploads as $upload) {
            $this->uploadedFiles->delete($upload);
        }
        $this->logger->info('Account deleted.', ['owner_id' => $id, 'actor_id' => $actor?->getId()]);
        $this->audit->record(
            $self ? AuditAction::ACCOUNT_DELETED : AuditAction::ADMIN_USER_DELETED,
            $self ? null : $actor,
            target: $target,
            origin: null === $actorLabel ? AuditOrigin::CONSOLE : null,
            actorLabel: $actorLabel,
        );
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

    /**
     * No actor: only the console acts that way.
     *
     * @param array<string, mixed> $context
     */
    private function journal(AuditAction $action, User $user, ?User $actor, array $context = [], ?AuditOrigin $origin = null): void
    {
        $this->audit->record($action, $actor, $user, new AuditTarget('user', $user->getId(), $user->getEmail()), $context, origin: $origin ?? (null === $actor ? AuditOrigin::CONSOLE : null));
    }

    /**
     * @return array{email: string, first_name: string, last_name: string, input_quota: int, output_quota: int}
     */
    private static function editable(User $user): array
    {
        return [
            'email' => (string) $user->getEmail(),
            'first_name' => (string) $user->getFirstName(),
            'last_name' => (string) $user->getLastName(),
            'input_quota' => $user->getInputTokenQuota(),
            'output_quota' => $user->getOutputTokenQuota(),
        ];
    }

    private function log(string $action, User $user, ?User $actor): void
    {
        $this->logger->info('Account '.$action.'.', ['owner_id' => $user->getId(), 'actor_id' => $actor?->getId()]);
    }
}

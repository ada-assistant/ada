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

namespace App\Cli;

use App\Entity\DeviceAuthorizationRequest;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\DeviceAuthorizationStatus;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Notification\NotificationDispatcher;
use App\Repository\UserDeviceRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The approving half of the RFC 8628 verification, used by the web API.
 */
final readonly class DeviceApprover
{
    // the id the user's own typed code resolved to, bound to the session so approve/deny cannot be
    // driven by an id that came from anywhere else (the URL alone, guessed or otherwise): the proof
    // of intent is having typed *this* code in *this* session
    public const string PENDING_ID_SESSION_KEY = 'device_verify_pending_id';

    public function __construct(
        private EntityManagerInterface $em,
        private UserDeviceRepository $devices,
        private SluggerInterface $slugger,
        private NotificationDispatcher $notificationDispatcher,
        private TranslatorInterface $translator,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * submit is the only place a user proves intent, by typing the code shown on their own
     * terminal. Requiring approve/deny to be driven by the id that same session just resolved
     * (rather than trusting the id in the URL alone) means a CSRF-token leak would no longer be the
     * only thing standing between an authenticated user and approving a stranger's device.
     */
    public function wasSubmittedIn(SessionInterface $session, DeviceAuthorizationRequest $request): bool
    {
        return $session->get(self::PENDING_ID_SESSION_KEY) === $request->getId();
    }

    /**
     * Issues the device and its token, or returns null when the request is no longer approvable.
     *
     * It is locked and re-read inside the transaction: two concurrent approvals (a double-submit, or
     * two tabs) racing past a PENDING check made on the entity as it was before either holds the
     * lock could otherwise both create a UserDevice, leaving an orphaned device row whose token was
     * never delivered to either response.
     */
    public function approve(DeviceAuthorizationRequest $request, User $user): ?UserDevice
    {
        return $this->em->wrapInTransaction(function () use ($request, $user): ?UserDevice {
            $locked = $this->em->find(DeviceAuthorizationRequest::class, $request->getId(), LockMode::PESSIMISTIC_WRITE);

            $now = new \DateTimeImmutable();
            if (null === $locked || DeviceAuthorizationStatus::PENDING !== $locked->getStatus() || $locked->isExpired($now)) {
                $this->logger?->info('A device authorization could not be approved: it is gone, already decided or expired.', [
                    'authorization_id' => $request->getId(),
                    'owner_id' => $user->getId(),
                    'status' => $locked?->getStatus()->value,
                ]);

                return null;
            }

            $token = 'ada_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

            $device = (new UserDevice())
                ->setUser($user)
                ->setName($locked->getDeviceName())
                ->setSlug($this->uniqueSlug($user, $locked->getDeviceName()))
                ->setPlatform($locked->getPlatform())
                ->setCliVersion($locked->getCliVersion())
                ->setTokenHash(hash('sha256', $token));

            $this->em->persist($device);

            $locked
                ->setStatus(DeviceAuthorizationStatus::APPROVED)
                ->setApprovedBy($user)
                ->setIssuedDevice($device)
                ->setIssuedToken($token);

            $this->em->flush();

            $this->logger?->info('A device was approved and its token issued.', ['device_id' => $device->getId(), 'owner_id' => $user->getId(), 'platform' => $device->getPlatform(), 'cli_version' => $device->getCliVersion()]);

            $this->notificationDispatcher->notify(
                $user,
                $this->translator->trans('notification.device.approved.subject', ['name' => $device->getName()]),
                $this->translator->trans('notification.device.approved.content', ['name' => $device->getName(), 'platform' => $device->getPlatform()]),
                NotificationImportance::MEDIUM,
                kind: NotificationKind::SYSTEM,
            );

            return $device;
        });
    }

    private function uniqueSlug(User $user, string $name): string
    {
        $base = strtolower((string) $this->slugger->slug($name));
        $base = '' !== $base ? $base : 'device';
        $slug = $base;
        $suffix = 2;

        while ($this->devices->slugExistsForUser($user, $slug)) {
            $slug = $base.'-'.$suffix;
            ++$suffix;
        }

        return $slug;
    }
}

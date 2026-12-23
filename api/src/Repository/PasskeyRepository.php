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

namespace App\Repository;

use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Entity\Passkey;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Security\Webauthn\PasskeyLabelGuesser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\RequestStack;
use Webauthn\Bundle\Repository\CanSaveCredentialRecord;
use Webauthn\Bundle\Repository\CredentialRecordRepositoryInterface;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * @extends ServiceEntityRepository<Passkey>
 */
class PasskeyRepository extends ServiceEntityRepository implements CredentialRecordRepositoryInterface, CanSaveCredentialRecord
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly RequestStack $requestStack,
        private readonly PasskeyLabelGuesser $labelGuesser,
        private readonly AuditLogger $audit,
    ) {
        parent::__construct($registry, Passkey::class);
    }

    public function findOneByCredentialId(string $publicKeyCredentialId): ?CredentialRecord
    {
        return $this->findOneBy(['publicKeyCredentialId' => $publicKeyCredentialId]);
    }

    /**
     * @return list<CredentialRecord>
     */
    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        return $this->findBy(['userHandle' => $publicKeyCredentialUserEntity->id]);
    }

    /**
     * @return list<Passkey>
     */
    public function findAllForUser(User $user): array
    {
        return $this->findBy(['user' => $user], ['createdAt' => 'ASC']);
    }

    // called both at registration (new credential) and, load-bearing, at every successful login
    // (the assertion validator resaves the anti-replay counter each time) — the existing row must
    // be updated rather than duplicated on that second path.
    public function saveCredentialRecord(CredentialRecord $credentialRecord): void
    {
        $em = $this->getEntityManager();

        $existing = $this->findOneBy(['publicKeyCredentialId' => $credentialRecord->publicKeyCredentialId]);
        if ($existing instanceof Passkey) {
            $existing->syncFrom($credentialRecord);
            $existing->setLastUsedAt(new \DateTimeImmutable());
            $em->flush();

            return;
        }

        $user = $em->find(User::class, (int) $credentialRecord->userHandle);
        if (!$user instanceof User) {
            return;
        }

        $userAgent = $this->requestStack->getCurrentRequest()?->headers->get('User-Agent');
        $passkey = Passkey::fromCredentialRecord($credentialRecord, $user, $this->labelGuesser->guess($userAgent));
        $em->persist($passkey);
        $em->flush();
        $this->audit->record(AuditAction::PASSKEY_ADDED, $user, target: new AuditTarget('passkey', $passkey->getId(), $passkey->getLabel()));
    }
}

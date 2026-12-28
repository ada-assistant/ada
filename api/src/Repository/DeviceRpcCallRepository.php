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

use App\Entity\DeviceRpcCall;
use App\Entity\UserDevice;
use App\Security\SecretCipher;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeviceRpcCall>
 */
class DeviceRpcCallRepository extends ServiceEntityRepository
{
    // a worker says it still waits every WAITING_BEAT_SECONDS; past the TTL it is taken for dead
    public const int WAITING_BEAT_SECONDS = 5;
    public const int WAITING_TTL_SECONDS = 20;

    public function __construct(
        ManagerRegistry $registry,
        private readonly SecretCipher $cipher,
    ) {
        parent::__construct($registry, DeviceRpcCall::class);
    }

    // used by the controller handling POST /api/cli/rpc — a single lookup per request, the
    // identity map is irrelevant here
    public function findByDeviceAndRequestId(UserDevice $device, string $requestId): ?DeviceRpcCall
    {
        return $this->findOneBy(['device' => $device, 'requestId' => $requestId]);
    }

    /**
     * Persists a request row immediately (App\Mcp\Transport\ReverseTransport::send()) — a
     * different PHP process (the php container answering POST /api/cli/rpc) must be able to find
     * it as soon as the message is published on Mercure, so this cannot wait for the turn's own
     * eventual flush.
     *
     * `App\Mcp\Transport\ReverseTransport` sends every request under a random id, so two
     * connections never meet on one (device, requestId). Clearing a leftover row first is only a
     * net: `pollResponses()` deletes a row the moment it consumes the response, so anything still
     * here was never polled for and nothing depends on it.
     *
     * @param array<string, mixed> $request
     */
    public function create(UserDevice $device, string $requestId, array $request): void
    {
        $em = $this->getEntityManager();

        $em->createQueryBuilder()
            ->delete(DeviceRpcCall::class, 'c')
            ->andWhere('c.device = :device')
            ->andWhere('c.requestId = :requestId')
            ->setParameter('device', $device)
            ->setParameter('requestId', $requestId)
            ->getQuery()
            ->execute();

        $em->persist((new DeviceRpcCall())->setDevice($device)->setRequestId($requestId)->setRequest($request));
        $em->flush();
    }

    /**
     * Deletes the row for a request once App\Mcp\Transport\ReverseTransport has consumed its
     * response — nothing needs it after that (the worker only ever polls its own request ids
     * once), and clearing it here is what lets create() reuse the id on the device's next turn
     * without racing App\MessageHandler\PurgeExpiredDeviceRpcCallsHandler's own nightly sweep.
     * Raw DBAL, for the same reason pollResponse() is: a different PHP process may still be
     * writing to a sibling row, and going through the ORM here would risk the identity map masking
     * that.
     */
    public function deleteAnswered(int $deviceId, string $requestId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM device_rpc_call WHERE device_id = ? AND request_id = ?',
            [$deviceId, $requestId],
        );
    }

    /**
     * What a worker still waits on, oldest first (GET /api/cli/rpc/pending). Bounded: a turn has one
     * call in flight, a delegated sub-task a few.
     *
     * @return list<DeviceRpcCall>
     */
    public function findUnanswered(UserDevice $device, \DateTimeImmutable $now, int $limit = 20): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.device = :device')
            ->andWhere('c.response IS NULL')
            // its worker said so moments ago (stillWaiting()): one that died left nobody to read the answer
            ->andWhere('c.waitedAt >= :alive')
            ->setParameter('device', $device)
            ->setParameter('alive', $now->modify(\sprintf('-%d seconds', self::WAITING_TTL_SECONDS)))
            ->orderBy('c.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    // a targeted write from the worker's polling loop: the entity is not loaded there
    public function stillWaiting(int $deviceId, string $requestId, \DateTimeImmutable $now): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE device_rpc_call SET waited_at = :now WHERE device_id = :device AND request_id = :request AND response IS NULL',
            ['now' => $now, 'device' => $deviceId, 'request' => $requestId],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * Raw DBAL, deliberately bypassing the ORM: App\Mcp\Transport\ReverseTransport calls this in a
     * tight polling loop from a single long-lived PHP process (the worker blocked in a tool call).
     * Doctrine's identity map would cache the row from the first SELECT and never see the write a
     * different process (the php container answering POST /api/cli/rpc) makes to the same row.
     * Returns the raw JSON response body — the caller feeds it straight back into the SDK's own
     * message parsing (BaseTransport::handleMessage()), so decoding it here would be pure waste.
     * The raw read bypasses EncryptedStringType's own decryption (only the ORM triggers it), so
     * the ciphertext is decrypted by hand here — the same call convertToPHPValue() would make.
     */
    public function pollResponse(int $deviceId, string $requestId): ?string
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT response FROM device_rpc_call WHERE device_id = ? AND request_id = ? AND response IS NOT NULL',
            [$deviceId, $requestId],
        );

        if (false === $row || null === $row['response']) {
            return null;
        }

        return $this->cipher->decrypt((string) $row['response']);
    }

    // keeps device_rpc_call from growing forever — every tool call an appareil ever makes leaves a
    // row; run daily by MemoryMaintenanceSchedule, mirroring deleteExpiredOlderThan() on
    // DeviceAuthorizationRequestRepository
    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        return $this->createQueryBuilder('c')
            ->delete()
            ->andWhere('c.createdAt < :threshold')
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->execute();
    }
}

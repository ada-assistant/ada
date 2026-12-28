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

namespace App\Tests\Repository;

use App\Factory\UserFactory;
use App\Repository\PasskeyRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * saveCredentialRecord() is called by the vendor authenticator on every successful login, not
 * only at registration — the repository must update the existing row rather than duplicate it.
 */
#[ResetDatabase]
final class PasskeyRepositoryTest extends KernelTestCase
{
    public function testSaveCredentialRecordCalledTwiceWithTheSameIdUpdatesInsteadOfDuplicating(): void
    {
        $user = UserFactory::createOne();
        $credentialId = random_bytes(16);

        $this->repository()->saveCredentialRecord($this->credentialRecord($credentialId, (string) $user->getId(), 0));
        $this->repository()->saveCredentialRecord($this->credentialRecord($credentialId, (string) $user->getId(), 1));

        $passkeys = $this->repository()->findAllForUser($user);
        self::assertCount(1, $passkeys);
        self::assertSame(1, $passkeys[0]->counter);
        self::assertNotNull($passkeys[0]->getLastUsedAt());
        // a sign-in saves the counter again: only the registration is an event
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM audit_event WHERE action = 'passkey.added'"));
    }

    public function testSaveCredentialRecordKeepsTheRelyingPartyAndAFullRangeCounter(): void
    {
        $user = UserFactory::createOne();
        $record = $this->credentialRecord(random_bytes(16), (string) $user->getId(), 4_294_967_295);
        $record->rpId = 'ada.example.com';

        $this->repository()->saveCredentialRecord($record);
        $this->em()->clear();

        $passkey = $this->repository()->findBy([])[0];
        self::assertSame('ada.example.com', $passkey->rpId);
        self::assertSame(4_294_967_295, $passkey->counter);
    }

    public function testDeletingTheUserCascadesToItsPasskeys(): void
    {
        $user = UserFactory::createOne();
        $this->repository()->saveCredentialRecord(
            $this->credentialRecord(random_bytes(16), (string) $user->getId(), 0),
        );

        // force a fresh hydration: an entity still in the identity map keeps the plain
        // ArrayCollection its constructor set, which cascadeRemove() sees as already-empty —
        // only a Doctrine-hydrated PersistentCollection lazy-loads on cascade.
        $em = $this->em();
        $em->clear();

        $managedUser = $em->find(\App\Entity\User::class, $user->getId());
        self::assertNotNull($managedUser);
        $em->remove($managedUser);
        $em->flush();

        self::assertSame([], $this->repository()->findBy([]));
    }

    private function credentialRecord(string $id, string $userHandle, int $counter): CredentialRecord
    {
        return CredentialRecord::create(
            $id,
            'public-key',
            ['internal'],
            'none',
            EmptyTrustPath::create(),
            Uuid::v4(),
            random_bytes(32),
            $userHandle,
            $counter,
        );
    }

    private function repository(): PasskeyRepository
    {
        /* @var PasskeyRepository */
        return self::getContainer()->get(PasskeyRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        /* @var EntityManagerInterface */
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

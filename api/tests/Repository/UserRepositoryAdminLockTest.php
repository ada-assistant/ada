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

use App\Entity\User;
use App\Factory\UserFactory;
use App\Repository\UserRepository;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[Group('postgres')]
// a second connection is the point of this class: inside DAMA's transaction it would wait forever
#[SkipDatabaseRollback]
#[ResetDatabase]
final class UserRepositoryAdminLockTest extends KernelTestCase
{
    protected function setUp(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM "user"');
    }

    public function testOnlyAdministratorsWhoCanSignInAreCounted(): void
    {
        $boss = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        UserFactory::createOne(['roles' => [User::ROLE_ADMIN], 'isBlocked' => true]);
        UserFactory::createOne();

        self::assertSame([$boss->getId()], self::getContainer()->get(UserRepository::class)->findActiveAdminIds());
    }

    public function testTheRowsStayLockedUntilTheTransactionEnds(): void
    {
        $connection = $this->em()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Row locks are PostgreSQL\'s: SQLite locks the whole file.');
        }

        $boss = UserFactory::createOne(['roles' => [User::ROLE_ADMIN]]);
        $other = DriverManager::getConnection($connection->getParams());

        $connection->beginTransaction();
        try {
            self::getContainer()->get(UserRepository::class)->findActiveAdminIds(lock: true);

            // two administrators removing each other at once: the second one waits here, and reads the first one's result
            try {
                $other->fetchOne('SELECT id FROM "user" WHERE id = ? FOR UPDATE NOWAIT', [$boss->getId()]);
                self::fail('The row should be locked.');
            } catch (DriverException $e) {
                self::assertStringContainsString('could not obtain lock', $e->getMessage());
            }
        } finally {
            $connection->rollBack();
        }

        self::assertSame($boss->getId(), (int) $other->fetchOne('SELECT id FROM "user" WHERE id = ? FOR UPDATE NOWAIT', [$boss->getId()]));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

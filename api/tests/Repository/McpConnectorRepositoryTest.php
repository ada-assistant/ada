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

use App\Entity\McpConnector;
use App\Enum\McpAuthMode;
use App\Factory\McpConnectorFactory;
use App\Factory\UserFactory;
use App\Repository\McpConnectorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\save;

#[ResetDatabase]
final class McpConnectorRepositoryTest extends KernelTestCase
{
    private function repository(): McpConnectorRepository
    {
        return self::getContainer()->get(McpConnectorRepository::class);
    }

    /**
     * @return list<array{name: string, title: null, description: null, input_schema: array<string, mixed>, read_only: bool}>
     */
    private function snapshot(): array
    {
        return [['name' => 't', 'title' => null, 'description' => null, 'input_schema' => [], 'read_only' => true]];
    }

    public function testTokensAreWrittenByATargetedUpdateAndStoredEncrypted(): void
    {
        $connector = McpConnectorFactory::createOne();
        $expires = new \DateTimeImmutable('2030-01-01 00:00:00');

        $this->repository()->persistTokens((int) $connector->getId(), 'access-secret', 'refresh-secret', $expires);

        $raw = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAssociative('SELECT access_token, refresh_token FROM mcp_connector WHERE id = ?', [$connector->getId()]);
        self::assertNotFalse($raw);
        self::assertStringNotContainsString('access-secret', (string) $raw['access_token']);
        self::assertStringNotContainsString('refresh-secret', (string) $raw['refresh_token']);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stored = $em->find(McpConnector::class, $connector->getId());
        self::assertSame('access-secret', $stored->getAccessToken());
        self::assertSame('refresh-secret', $stored->getRefreshToken());
        self::assertEquals($expires, $stored->getTokenExpiresAt());
    }

    public function testSigningOutIsAlsoATargetedUpdate(): void
    {
        $connector = McpConnectorFactory::createOne();
        $this->repository()->persistTokens((int) $connector->getId(), 'a', 'r', null);

        $this->repository()->persistTokens((int) $connector->getId(), null, null, null);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertFalse($em->find(McpConnector::class, $connector->getId())->isConnected());
    }

    public function testLockTokensReadsWhatAnotherProcessJustWroteNotTheIdentityMap(): void
    {
        $connector = McpConnectorFactory::createOne();
        $connector->setTokens('stale', 'stale-refresh', null);
        save($connector);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $em->getConnection()->beginTransaction();
        $this->repository()->persistTokens((int) $connector->getId(), 'fresh', 'fresh-refresh', null);
        $stored = $this->repository()->lockTokens((int) $connector->getId());
        $missing = $this->repository()->lockTokens(999999);
        $em->getConnection()->commit();

        self::assertSame(['access' => 'fresh', 'refresh' => 'fresh-refresh', 'expires_at' => null], $stored);
        self::assertNull($missing);
    }

    public function testOnlyTheOwnersUsableConnectorsAreOfferedToTheModel(): void
    {
        $owner = UserFactory::createOne();
        McpConnectorFactory::createOne(['owner' => $owner, 'slug' => 'b', 'toolsSnapshot' => $this->snapshot()]);
        McpConnectorFactory::createOne(['owner' => $owner, 'slug' => 'a', 'toolsSnapshot' => $this->snapshot()]);
        McpConnectorFactory::createOne(['owner' => $owner, 'slug' => 'never-read']);
        McpConnectorFactory::createOne(['owner' => $owner, 'slug' => 'not-signed-in', 'authMode' => McpAuthMode::OAUTH_NOW, 'toolsSnapshot' => $this->snapshot()]);
        McpConnectorFactory::createOne(['slug' => 'someone-elses', 'toolsSnapshot' => $this->snapshot()]);

        $usable = $this->repository()->findUsableByOwner($owner);

        self::assertSame(['a', 'b'], array_map(static fn (McpConnector $c): ?string => $c->getSlug(), $usable));
    }

    public function testASlugIsTakenOnlyForItsOwner(): void
    {
        $owner = UserFactory::createOne();
        McpConnectorFactory::createOne(['owner' => $owner, 'slug' => 'cookbook']);

        self::assertTrue($this->repository()->slugExistsForUser($owner, 'cookbook'));
        self::assertFalse($this->repository()->slugExistsForUser(UserFactory::createOne(), 'cookbook'));
    }

    public function testTheSyncStateIsRecordedByATargetedUpdate(): void
    {
        $connector = McpConnectorFactory::createOne();

        $this->repository()->persistSyncState((int) $connector->getId(), new \DateTimeImmutable('2030-01-01'), 'auth_required', 4);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stored = $em->find(McpConnector::class, $connector->getId());
        self::assertSame('auth_required', $stored->getLastError());
        self::assertSame(4, $stored->getItemCount());
    }
}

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

use App\Entity\UserPushSubscription;
use App\Factory\UserFactory;
use App\Repository\UserPushSubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class UserPushSubscriptionRepositoryTest extends KernelTestCase
{
    private const ENDPOINT = 'https://push.example.test/a';

    public function testRejectionsAreCountedPerEndpointAndCleared(): void
    {
        $this->subscribe(self::ENDPOINT);
        $this->subscribe('https://push.example.test/b');
        $repository = $this->repository();

        self::assertSame(1, $repository->recordRejection(self::ENDPOINT));
        self::assertSame(2, $repository->recordRejection(self::ENDPOINT));
        self::assertSame(0, $this->storedCount('https://push.example.test/b'));

        $repository->clearRejections(self::ENDPOINT);

        self::assertSame(0, $this->storedCount(self::ENDPOINT));
    }

    public function testAnUnknownEndpointCountsNothing(): void
    {
        self::assertSame(0, $this->repository()->recordRejection('https://push.example.test/unknown'));
    }

    private function subscribe(string $endpoint): void
    {
        $this->repository()->save(
            (new UserPushSubscription())->setUser(UserFactory::createOne())->setEndpoint($endpoint)->setP256dh('p')->setAuth('a'),
        );
    }

    private function storedCount(string $endpoint): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $this->repository()->findOneBy(['endpoint' => $endpoint])->getRejectionCount();
    }

    private function repository(): UserPushSubscriptionRepository
    {
        return self::getContainer()->get(UserPushSubscriptionRepository::class);
    }
}

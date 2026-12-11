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

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Repository\MemoryFactRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Database-level facts no unit test can see: the SQL-side privacy filter every caller relies on
 * (no repository method here defaults $levels — see the class docblock), the freeze that keeps a
 * conversation from seeing a fact born after it, and the theme-then-fact render order the prompt
 * block depends on.
 */
#[ResetDatabase]
final class MemoryFactRepositoryTest extends KernelTestCase
{
    public function testFindByOwnerFiltersByPrivacyInSql(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->createTheme($user, 'Work');
        $this->createFact($theme, 'Uses Symfony', PrivacyLevel::PUBLIC, '-2 hours');
        $this->createFact($theme, 'Negotiating a severance', PrivacyLevel::PRIVATE, '-1 hour');

        $publicOnly = $this->repository()->findByOwner($user, [PrivacyLevel::PUBLIC]);
        self::assertCount(1, $publicOnly);
        self::assertSame('Uses Symfony', $publicOnly[0]->getContent());

        $both = $this->repository()->findByOwner($user, [PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE]);
        self::assertCount(2, $both);
    }

    public function testFindByOwnerOrdersByThemeThenByFact(): void
    {
        $user = UserFactory::createOne();
        $food = $this->createTheme($user, 'Food', '-2 days');
        $work = $this->createTheme($user, 'Work', '-1 day');

        $this->createFact($work, 'Uses Symfony', PrivacyLevel::PUBLIC, '-1 hour');
        $this->createFact($food, 'Is vegetarian', PrivacyLevel::PUBLIC, '-30 minutes');
        $this->createFact($food, 'Likes espresso', PrivacyLevel::PUBLIC, '-10 minutes');

        $facts = $this->repository()->findByOwner($user, [PrivacyLevel::PUBLIC]);

        // Food's theme is older than Work's, so its facts come first, oldest fact first — despite
        // "Uses Symfony" having an earlier createdAt than either Food fact
        self::assertSame(
            ['Is vegetarian', 'Likes espresso', 'Uses Symfony'],
            array_map(static fn (MemoryFact $f): string => (string) $f->getContent(), $facts),
        );
    }

    public function testAsOfHidesAFactBornAfterTheConversation(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->createTheme($user, 'Work', '-2 days');
        $this->createFact($theme, 'Old fact', PrivacyLevel::PUBLIC, '-2 days');
        $this->createFact($theme, 'New fact', PrivacyLevel::PUBLIC, '-1 hour');

        $facts = $this->repository()->findByOwner($user, [PrivacyLevel::PUBLIC], new \DateTimeImmutable('-1 day'));

        self::assertCount(1, $facts);
        self::assertSame('Old fact', $facts[0]->getContent());
    }

    public function testAsOfAlsoAppliesToTheThemeItself(): void
    {
        // a theme born after the freeze point must vanish even though its facts predate it —
        // cannot happen in practice (a fact cannot exist before its theme), but the query must not
        // rely on that assumption
        $user = UserFactory::createOne();
        $theme = $this->createTheme($user, 'Work', '-1 hour');
        $this->createFact($theme, 'A fact', PrivacyLevel::PUBLIC, '-2 days');

        $facts = $this->repository()->findByOwner($user, [PrivacyLevel::PUBLIC], new \DateTimeImmutable('-1 day'));

        self::assertSame([], $facts);
    }

    public function testFindByThemeFiltersByPrivacyAndOwner(): void
    {
        $user = UserFactory::createOne();
        $other = UserFactory::createOne(['email' => 'other@example.com']);
        $theme = $this->createTheme($user, 'Work');
        $otherTheme = $this->createTheme($other, 'Work');

        $this->createFact($theme, 'Public fact', PrivacyLevel::PUBLIC);
        $this->createFact($theme, 'Private fact', PrivacyLevel::PRIVATE);
        $this->createFact($otherTheme, 'Someone else entirely', PrivacyLevel::PUBLIC);

        $repository = $this->repository();
        self::assertCount(1, $repository->findByTheme($theme, [PrivacyLevel::PUBLIC]));
        self::assertCount(2, $repository->findByTheme($theme, [PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE]));
        self::assertCount(0, $repository->findByTheme($otherTheme, [PrivacyLevel::PRIVATE]));
    }

    public function testCountByOwnerFiltersByPrivacy(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->createTheme($user, 'Work');
        $this->createFact($theme, 'Public fact', PrivacyLevel::PUBLIC);
        $this->createFact($theme, 'Private fact', PrivacyLevel::PRIVATE);

        self::assertSame(1, $this->repository()->countByOwner($user, [PrivacyLevel::PUBLIC]));
        self::assertSame(2, $this->repository()->countByOwner($user, [PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE]));
    }

    public function testDeleteByIdsRemovesOnlyTheGivenRows(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->createTheme($user, 'Work');
        $kept = $this->createFact($theme, 'Kept', PrivacyLevel::PUBLIC);
        $deleted = $this->createFact($theme, 'Deleted', PrivacyLevel::PUBLIC);

        $this->repository()->deleteByIds([(int) $deleted->getId()]);

        $remaining = $this->repository()->findByOwner($user, [PrivacyLevel::PUBLIC]);
        self::assertCount(1, $remaining);
        self::assertSame((int) $kept->getId(), $remaining[0]->getId());
    }

    public function testDeleteByIdsIsANoOpOnAnEmptyList(): void
    {
        $this->repository()->deleteByIds([]);

        $this->addToAssertionCount(1);
    }

    private function repository(): MemoryFactRepository
    {
        $repository = self::getContainer()->get(MemoryFactRepository::class);
        \assert($repository instanceof MemoryFactRepository);

        return $repository;
    }

    private function createTheme(User $owner, string $name, string $createdAt = '-1 hour'): MemoryTheme
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        $theme = (new MemoryTheme())->setOwner($owner)->setName($name);
        $em->persist($theme);
        $em->flush();

        $em->createQuery(\sprintf('UPDATE %s t SET t.createdAt = :createdAt WHERE t.id = :id', MemoryTheme::class))
            ->setParameter('createdAt', new \DateTimeImmutable($createdAt))
            ->setParameter('id', $theme->getId())
            ->execute();

        return $theme;
    }

    private function createFact(MemoryTheme $theme, string $content, PrivacyLevel $privacy, string $createdAt = '-1 hour'): MemoryFact
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        $fact = (new MemoryFact())->setContent($content)->setPrivacy($privacy);
        $theme->addFact($fact);
        $em->persist($fact);
        $em->flush();

        $em->createQuery(\sprintf('UPDATE %s f SET f.createdAt = :createdAt WHERE f.id = :id', MemoryFact::class))
            ->setParameter('createdAt', new \DateTimeImmutable($createdAt))
            ->setParameter('id', $fact->getId())
            ->execute();

        return $fact;
    }
}

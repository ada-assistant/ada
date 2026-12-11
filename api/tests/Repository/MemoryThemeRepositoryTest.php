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
use App\Factory\UserFactory;
use App\Repository\MemoryThemeRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Database-level facts no unit test can see: the render order the prompt block depends on, the
 * freeze that keeps a conversation from seeing a theme born after it, and the unique constraint
 * that stops the same facts appearing twice in the block.
 */
#[ResetDatabase]
final class MemoryThemeRepositoryTest extends KernelTestCase
{
    public function testThemesAreReturnedOldestFirstSoANewOneAppends(): void
    {
        $user = UserFactory::createOne();

        $old = $this->createTheme($user, 'Work', '- Works at Acme', '-2 days');
        $recent = $this->createTheme($user, 'Food', '- Is vegetarian', '-1 hour');

        $themes = $this->repository()->findByOwner($user);

        self::assertSame(
            [(int) $old->getId(), (int) $recent->getId()],
            array_map(static fn (MemoryTheme $t): int => (int) $t->getId(), $themes),
        );
    }

    public function testAsOfHidesAThemeBornAfterTheConversation(): void
    {
        $user = UserFactory::createOne();

        $this->createTheme($user, 'Work', '- Works at Acme', '-2 days');
        $this->createTheme($user, 'Food', '- Is vegetarian', '-1 hour');

        $themes = $this->repository()->findByOwner($user, new \DateTimeImmutable('-1 day'));

        self::assertCount(1, $themes);
        self::assertSame('Work', $themes[0]->getName());
    }

    public function testAnotherOwnersThemesAreNeverReturned(): void
    {
        $user = UserFactory::createOne();
        $other = UserFactory::createOne(['email' => 'other@example.com']);

        $this->createTheme($user, 'Work', '- Works at Acme', '-1 hour');
        $this->createTheme($other, 'Work', '- Works elsewhere', '-1 hour');

        self::assertCount(1, $this->repository()->findByOwner($user));
        self::assertSame(1, $this->repository()->countByOwner($user));
    }

    public function testTheNameIsUniquePerOwner(): void
    {
        $user = UserFactory::createOne();
        $this->createTheme($user, 'Work', '- Works at Acme', '-1 hour');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->createTheme($user, 'Work', '- A second one', '-1 hour');
    }

    public function testLookupByNameIsCaseInsensitive(): void
    {
        // the consolidation matches themes case-insensitively, so the UI must refuse a clash the
        // same way — two "Work" themes would carry the same facts twice into the prompt
        $user = UserFactory::createOne();
        $this->createTheme($user, 'Work', '- Works at Acme', '-1 hour');

        self::assertNotNull($this->repository()->findOneByOwnerAndName($user, 'work'));
        self::assertNull($this->repository()->findOneByOwnerAndName($user, 'Food'));
    }

    private function repository(): MemoryThemeRepository
    {
        $repository = self::getContainer()->get(MemoryThemeRepository::class);
        \assert($repository instanceof MemoryThemeRepository);

        return $repository;
    }

    private function createTheme(User $owner, string $name, string $content, string $createdAt): MemoryTheme
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        $theme = (new MemoryTheme())->setOwner($owner)->setName($name);
        $theme->addFact((new MemoryFact())->setContent(ltrim($content, '- ')));
        $em->persist($theme);
        $em->flush();

        // PrePersist stamps "now" for every row, so the order has to be forced out of band. No
        // clear() afterwards: it would detach $owner and the next persist would see a new entity.
        // Both the ordering and the asOf filter are evaluated in SQL, so the stale in-memory
        // createdAt does not matter here.
        $em->createQuery(\sprintf('UPDATE %s t SET t.createdAt = :createdAt WHERE t.id = :id', MemoryTheme::class))
            ->setParameter('createdAt', new \DateTimeImmutable($createdAt))
            ->setParameter('id', $theme->getId())
            ->execute();

        return $theme;
    }
}

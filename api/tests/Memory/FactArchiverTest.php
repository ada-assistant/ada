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

namespace App\Tests\Memory;

use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Enum\ArchiveReason;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Memory\FactArchiver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class FactArchiverTest extends KernelTestCase
{
    public function testAnArchivedFactLeavesItsThemeAndKeepsItsContentAndLevel(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = UserFactory::createOne();
        $theme = (new MemoryTheme())->setOwner($em->getReference(\App\Entity\User::class, $user->getId()))->setName('Voiture');
        $keep = (new MemoryFact())->setContent('Possède une Golf de 2017 qui a 120 000 km');
        $drop = (new MemoryFact())->setContent('Possède une Golf de 2017')->setPrivacy(PrivacyLevel::PUBLIC)->setObservedAt(new \DateTimeImmutable('2026-03-04'));
        $theme->addFact($keep);
        $theme->addFact($drop);
        $em->persist($theme);
        $em->flush();

        (new FactArchiver($em))->archive($drop, ArchiveReason::DUPLICATE, $keep->getContent());
        $em->flush();
        $em->clear();

        $archived = $em->getRepository(MemoryFactArchive::class)->findAll();
        self::assertCount(1, $archived);
        self::assertSame('Voiture', $archived[0]->getThemeName());
        self::assertSame('Possède une Golf de 2017', $archived[0]->getContent());
        self::assertSame(PrivacyLevel::PUBLIC, $archived[0]->getPrivacy());
        self::assertSame('2026-03-04', $archived[0]->getObservedAt()?->format('Y-m-d'));
        self::assertSame(ArchiveReason::DUPLICATE, $archived[0]->getReason());
        self::assertSame('Possède une Golf de 2017 qui a 120 000 km', $archived[0]->getReplacedBy());
        self::assertSame(1, $em->getRepository(MemoryFact::class)->count([]));
    }
}

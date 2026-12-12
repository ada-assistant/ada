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

namespace App\Tests\MessageHandler;

use App\Entity\MemoryFactArchive;
use App\Entity\User;
use App\Enum\ArchiveReason;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Message\PurgeMemoryArchive;
use App\MessageHandler\PurgeMemoryArchiveHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PurgeMemoryArchiveHandlerTest extends KernelTestCase
{
    public function testOnlyTheFactsArchivedLongEnoughAgoAreRemoved(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $em->getReference(User::class, UserFactory::createOne()->getId());

        foreach (['old', 'recent'] as $content) {
            $em->persist(new MemoryFactArchive($owner, 'Voiture', $content, PrivacyLevel::PRIVATE, null, ArchiveReason::DUPLICATE, null));
        }
        $em->flush();
        $em->getConnection()->executeStatement('UPDATE memory_fact_archive SET archived_at = :old WHERE content = \'old\'', ['old' => (new \DateTimeImmutable('-31 days'))->format('Y-m-d H:i:s')]);
        $em->clear();

        self::getContainer()->get(PurgeMemoryArchiveHandler::class)(new PurgeMemoryArchive());
        $em->clear();

        self::assertSame(['recent'], array_map(static fn (MemoryFactArchive $a): string => $a->getContent(), $em->getRepository(MemoryFactArchive::class)->findAll()));
    }
}

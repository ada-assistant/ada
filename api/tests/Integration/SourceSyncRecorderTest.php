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

namespace App\Tests\Integration;

use App\Entity\Calendar;
use App\Entity\Feed;
use App\Factory\CalendarFactory;
use App\Factory\FeedFactory;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SourceSyncRecorderTest extends KernelTestCase
{
    private SourceSyncRecorder $recorder;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->recorder = $container->get(SourceSyncRecorder::class);
        $this->em = $container->get(EntityManagerInterface::class);
    }

    public function testASourceNotYetSavedCarriesTheStateInItself(): void
    {
        $calendar = new Calendar();

        $this->recorder->succeeded($calendar, 12);

        self::assertNotNull($calendar->getLastCheckedAt());
        self::assertNull($calendar->getLastError());
        self::assertSame(12, $calendar->getItemCount());
    }

    public function testASavedSourceIsUpdatedWithoutBeingDirtied(): void
    {
        $calendar = CalendarFactory::createOne();
        $updatedAt = $calendar->getUpdatedAt();
        $id = $calendar->getId();

        $this->recorder->succeeded($calendar, 7);

        self::assertFalse($this->em->getUnitOfWork()->isScheduledForUpdate($calendar));
        self::assertNull($calendar->getLastCheckedAt(), 'the entity in memory is left alone');

        $this->em->clear();
        $stored = self::getContainer()->get(CalendarRepository::class)->find($id);
        self::assertNotNull($stored->getLastCheckedAt());
        self::assertSame(7, $stored->getItemCount());
        self::assertSame($updatedAt->format(\DATE_ATOM), $stored->getUpdatedAt()->format(\DATE_ATOM));
    }

    public function testAFailureKeepsTheLastCountAndStoresTheReason(): void
    {
        $feed = FeedFactory::createOne();
        $id = $feed->getId();
        $this->recorder->succeeded($feed, 5);
        $this->recorder->failed($feed, 'HTTP 404');

        $this->em->clear();
        $stored = self::getContainer()->get(FeedRepository::class)->find($id);

        self::assertSame('HTTP 404', $stored->getLastError());
        self::assertSame(5, $stored->getItemCount());
    }

    public function testASuccessClearsThePreviousError(): void
    {
        $feed = FeedFactory::createOne();
        $id = $feed->getId();
        $this->recorder->failed($feed, 'unreachable');
        $this->recorder->succeeded($feed, 3);

        $this->em->clear();
        $stored = self::getContainer()->get(FeedRepository::class)->find($id);

        self::assertNull($stored->getLastError());
        self::assertSame(3, $stored->getItemCount());
    }

    public function testTheReasonIsTruncated(): void
    {
        $feed = new Feed();

        $this->recorder->failed($feed, str_repeat('x', 400));

        self::assertSame(255, mb_strlen((string) $feed->getLastError()));
    }
}

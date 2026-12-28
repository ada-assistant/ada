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

namespace App\Tests\DataFixtures;

use App\Config\InstanceConfigStore;
use App\DataFixtures\AppFixtures;
use App\DataFixtures\E2eFixtures;
use App\Entity\Artifact;
use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Security\Totp\TotpManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class E2eFixturesTest extends KernelTestCase
{
    public function testEveryDateIsCountedFromOneInstantAndEveryAddressIsKnown(): void
    {
        $em = $this->load();
        $now = new \DateTimeImmutable(E2eFixtures::NOW);

        $rich = $em->getRepository(Conversation::class)->findOneBy(['uuid' => Uuid::fromString(E2eFixtures::CONVERSATION_RICH)]);
        self::assertInstanceOf(Conversation::class, $rich);
        self::assertSame('Sourdough schedule', $rich->getTitle());
        self::assertSame($now->modify('-20 minutes')->getTimestamp(), $rich->getLastActivityAt()?->getTimestamp());

        // nothing is dated from the day the fixtures were loaded, nor named by a random id
        $instants = [];
        foreach ($em->getRepository(Conversation::class)->findAll() as $conversation) {
            $instants[$conversation->getOwner()?->getEmail()][] = $conversation->getLastActivityAt()?->getTimestamp();
            self::assertLessThanOrEqual($now->getTimestamp(), $conversation->getLastActivityAt()?->getTimestamp(), (string) $conversation->getTitle());
            self::assertStringStartsWith('0195f000-0000-7000-8000-', $conversation->getUuid()->toRfc4122(), (string) $conversation->getTitle());
        }
        // a listing sorts on the last activity: two conversations at the same instant would swap from one load to the next
        foreach ($instants as $owner => $times) {
            self::assertSame($times, array_unique($times), 'Two conversations of '.$owner.' share an instant.');
        }
        self::assertSame(
            array_map(static fn (int $n): string => \sprintf(E2eFixtures::ARTIFACT, $n), [1, 2, 3, 4, 5, 6]),
            array_map(static fn (Artifact $a): string => $a->getUuid()->toRfc4122(), $em->getRepository(Artifact::class)->findBy([], ['id' => 'ASC'])),
        );

        $weekly = $em->getRepository(ScheduledTask::class)->findOneBy(['title' => 'Weekly tech digest']);
        self::assertSame('2026-03-16T09:00:00+00:00', $weekly?->getNextRunAt()?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testTheAccountsSignInWithTheSharedPasswordAndTheirSecondFactor(): void
    {
        $em = $this->load();
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $users = $em->getRepository(User::class);

        $admin = $users->findOneBy(['email' => 'admin@example.com']);
        self::assertInstanceOf(User::class, $admin);
        self::assertTrue($admin->isAdmin());
        self::assertTrue($hasher->isPasswordValid($admin, E2eFixtures::PASSWORD));
        self::assertTrue($users->findOneBy(['email' => 'blocked@example.com'])?->isBlocked());

        $totp = $users->findOneBy(['email' => 'totp@example.com']);
        self::assertInstanceOf(User::class, $totp);
        self::assertTrue(self::getContainer()->get(TotpManager::class)->isEnabled($totp));
    }

    public function testEveryTierAnswersFromTheScriptedProvider(): void
    {
        $this->load();
        $config = self::getContainer()->get(InstanceConfigStore::class)->current()->toArray();

        self::assertSame(['mock'], array_keys($config['platforms']));
        self::assertSame('http://llm-mock:8080', $config['platforms']['mock']['base_url']);
        self::assertSame(['fast', 'smart', 'private'], array_keys($config['agents']));
    }

    public function testTheSuiteAndTheFixturesAgreeOnWhatTheyShare(): void
    {
        $data = (string) file_get_contents(self::getContainer()->getParameter('ada.root_dir').'/e2e/support/data.ts');

        foreach ([E2eFixtures::PASSWORD, E2eFixtures::TOTP_SECRET, E2eFixtures::CONVERSATION_RICH, E2eFixtures::CONVERSATION_ARTIFACTS, E2eFixtures::CONVERSATION_CLI, E2eFixtures::CONVERSATION_APPROVAL, E2eFixtures::CONVERSATION_ERROR, E2eFixtures::CONVERSATION_UNREAD, \sprintf(E2eFixtures::ARTIFACT, 1)] as $shared) {
            self::assertStringContainsString("'".$shared."'", $data);
        }
        self::assertSame(1, preg_match("/NOW = '([^']+)'/", $data, $match));
        self::assertEquals(new \DateTimeImmutable(E2eFixtures::NOW), new \DateTimeImmutable($match[1]));
    }

    public function testTheDemoAndTheSuiteAreLoadedApart(): void
    {
        self::assertSame(['e2e'], E2eFixtures::getGroups());
        self::assertSame(['demo'], AppFixtures::getGroups());
    }

    private function load(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(E2eFixtures::class)->load($em);
        $em->clear();

        return $em;
    }
}

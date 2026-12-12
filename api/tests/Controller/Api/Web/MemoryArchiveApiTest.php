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

namespace App\Tests\Controller\Api\Web;

use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\ArchiveReason;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MemoryArchiveApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->user = UserFactory::createOne();
        $this->client->loginUser($this->user);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function theme(User $owner, string $name, string ...$facts): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em()->getReference(User::class, $owner->getId()))->setName($name);
        foreach ($facts as $fact) {
            $theme->addFact((new MemoryFact())->setContent($fact));
        }
        $this->em()->persist($theme);
        $this->em()->flush();

        return $theme;
    }

    private function archived(User $owner, string $theme, string $content, PrivacyLevel $level = PrivacyLevel::PUBLIC): MemoryFactArchive
    {
        $row = new MemoryFactArchive($this->em()->getReference(User::class, $owner->getId()), $theme, $content, $level, new \DateTimeImmutable('2026-03-04'), ArchiveReason::DUPLICATE, 'Possède une Golf de 2017 qui a 120 000 km');
        $this->em()->persist($row);
        $this->em()->flush();

        return $row;
    }

    public function testAThemeListsItsMergedFactsAndCountsThem(): void
    {
        $theme = $this->theme($this->user, 'Voiture', 'Possède une Golf de 2017 qui a 120 000 km');
        $this->archived($this->user, 'Voiture', 'Possède une Golf de 2017');
        $this->archived($this->user, 'Autre thème', 'Not this one');
        $this->archived(UserFactory::createOne(), 'Voiture', 'Someone else');

        $list = $this->api($this->client, 'GET', '/api/web/memory/themes/'.$theme->getId().'/archive');
        $memory = $this->api($this->client, 'GET', '/api/web/memory');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $list['archive']);
        self::assertSame('Possède une Golf de 2017', $list['archive'][0]['content']);
        self::assertSame('duplicate', $list['archive'][0]['reason']);
        self::assertSame('Possède une Golf de 2017 qui a 120 000 km', $list['archive'][0]['replaced_by']);
        self::assertSame(1, $memory['themes'][0]['archived_count']);
    }

    public function testRestoringPutsTheFactBackAtItsLevelAndForgetsTheArchive(): void
    {
        $theme = $this->theme($this->user, 'Voiture', 'Possède une Golf de 2017 qui a 120 000 km');
        $row = $this->archived($this->user, 'Voiture', 'Possède une Seat', PrivacyLevel::PUBLIC);

        $restored = $this->api($this->client, 'POST', '/api/web/memory/archive/'.$row->getId().'/restore');

        self::assertResponseIsSuccessful();
        self::assertSame($theme->getId(), $restored['id']);
        self::assertSame(0, $restored['archived_count']);
        self::assertSame(['Possède une Golf de 2017 qui a 120 000 km', 'Possède une Seat'], array_column($restored['facts'], 'content'));
        self::assertSame('public', $restored['facts'][1]['privacy']);
        self::assertSame(0, $this->em()->getRepository(MemoryFactArchive::class)->count([]));
    }

    public function testAFactWhoseThemeIsGoneWaitsInOtherAsPrivate(): void
    {
        $row = $this->archived($this->user, 'Disparu', 'Possède une Seat', PrivacyLevel::PUBLIC);

        $restored = $this->api($this->client, 'POST', '/api/web/memory/archive/'.$row->getId().'/restore');

        self::assertResponseIsSuccessful();
        self::assertTrue($restored['catch_all']);
        self::assertSame(['Possède une Seat'], array_column($restored['facts'], 'content'));
        self::assertSame(['private'], array_column($restored['facts'], 'privacy'));
        self::assertNull(self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($this->user, 'Disparu'));
    }

    public function testAnotherUsersArchiveCannotBeReadNorRestored(): void
    {
        $theirs = $this->theme(UserFactory::createOne(), 'Voiture');
        $row = $this->archived($theirs->getOwner(), 'Voiture', 'Secret');

        $this->api($this->client, 'GET', '/api/web/memory/themes/'.$theirs->getId().'/archive');
        self::assertResponseStatusCodeSame(403);

        $this->api($this->client, 'POST', '/api/web/memory/archive/'.$row->getId().'/restore');
        self::assertResponseStatusCodeSame(403);

        $this->api($this->client, 'POST', '/api/web/memory/archive/999999/restore');
        self::assertResponseStatusCodeSame(404);
    }
}

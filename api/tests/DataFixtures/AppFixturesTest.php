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
use App\Entity\Artifact;
use App\Entity\ChatMessage;
use App\Enum\ArtifactAuthor;
use App\File\SlideDeck;
use App\Repository\ArtifactVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AppFixturesTest extends KernelTestCase
{
    public function testTheDemoAccountHasOneArtifactOfEachTypeShownByItsConversation(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(AppFixtures::class)->load($em);
        $em->clear();

        $artifacts = $em->getRepository(Artifact::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(['document', 'slides', 'html', 'svg', 'diagram', 'code'], array_map(static fn (Artifact $a): string => $a->getType()->value, $artifacts));

        $versions = self::getContainer()->get(ArtifactVersionRepository::class);
        // the document was edited by hand once: there is a history to browse and to restore
        self::assertSame(2, $artifacts[0]->getCurrentVersion());
        self::assertSame(ArtifactAuthor::USER, $versions->findVersion($artifacts[0])?->getAuthor());
        $deck = SlideDeck::parse((string) $versions->findVersion($artifacts[1])?->getContent());
        self::assertSame('brand', $deck->theme);
        self::assertCount(3, $deck->slides);
        // the page only loads what Ada serves
        self::assertSame(0, preg_match('#https?://#', (string) $versions->findVersion($artifacts[2])?->getContent()));

        $steps = [];
        foreach ($em->getRepository(ChatMessage::class)->findBy(['conversation' => $artifacts[0]->getConversation()]) as $message) {
            $steps = [...$steps, ...($message->getSteps() ?? [])];
        }
        self::assertSame(
            array_map(static fn (Artifact $a): array => [$a->getUuid()->toRfc4122(), $a->getCurrentVersion()], $artifacts),
            array_map(static fn (array $step): array => [$step['artifact']['id'], $step['artifact']['version']], $steps),
        );
    }

    public function testAConfigurationReadBeforeThePurgeDoesNotRefuseTheLoad(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $store = self::getContainer()->get(InstanceConfigStore::class);
        $store->save(['platforms' => ['local' => ['base_url' => 'http://localhost:11434', 'api_key' => 'k']]], $store->revision());
        self::assertSame(1, $store->revision());
        $em->getConnection()->executeStatement('DELETE FROM instance_config');

        self::getContainer()->get(AppFixtures::class)->load($em);

        self::assertArrayHasKey('agents', $store->current()->toArray());
    }
}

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

namespace App\Tests\Controller\Api;

use App\Ai\Tier\ConfiguredTiers;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class CliTierControllerTest extends WebTestCase
{
    public function testTiersListsTheConfiguredAgentsInDeclarationOrder(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $token = $this->createDevice($user);

        $client->request('GET', '/api/cli/tiers', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        // config.test.json declares fast, medium, private in that order
        self::assertSame(['fast', 'medium', 'private'], array_column($data['tiers'], 'name'));
        self::assertTrue($data['tiers'][0]['is_default']);
    }

    public function testTiersAreTheOnesTheCliOffersWithTheDefaultOfThatSurface(): void
    {
        $client = self::createClient();
        // the flagged default is web-only: the CLI's default is the first tier it offers
        self::getContainer()->set(ConfiguredTiers::class, new ConfiguredTiers([
            'tiny' => ['platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'Tiny', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true, 'surfaces' => ['web'], 'inline_memory' => true, 'vision' => false],
            'big' => ['platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'Big', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => false, 'surfaces' => ['web', 'cli'], 'inline_memory' => true, 'vision' => false],
            'local' => ['platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'Local', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => false, 'surfaces' => ['cli'], 'inline_memory' => true, 'vision' => false],
        ]));
        $token = $this->createDevice(UserFactory::createOne());

        $client->request('GET', '/api/cli/tiers', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['big', 'local'], array_column($data['tiers'], 'name'));
        self::assertSame([true, false], array_column($data['tiers'], 'is_default'));
    }

    private function createDevice(User $user): string
    {
        $token = 'ada_test-token-'.bin2hex(random_bytes(8));

        $device = (new UserDevice())
            ->setUser($user)
            ->setName('Test device')
            ->setSlug('test-device-'.bin2hex(random_bytes(4)))
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', $token));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $em->persist($device);
        $em->flush();

        return $token;
    }
}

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

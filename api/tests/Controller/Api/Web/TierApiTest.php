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

use App\Ai\Tier\ConfiguredTiers;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TierApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/tiers');

        self::assertResponseStatusCodeSame(401);
    }

    public function testItListsTheConfiguredTiersInDeclarationOrder(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/tiers');

        self::assertResponseIsSuccessful();
        // config.test.json declares fast, medium, private in that order
        self::assertSame(['fast', 'medium', 'private'], array_column($data['tiers'], 'name'));
        self::assertTrue($data['tiers'][0]['is_default']);
        self::assertSame(['name', 'label', 'description', 'is_default', 'privacy', 'reasoning', 'vision', 'withheld_private_fact_count', 'context_budget'], array_keys($data['tiers'][0]));
    }

    public function testItListsOnlyTheTiersTheWebOffers(): void
    {
        $client = self::createClient();
        self::getContainer()->set(ConfiguredTiers::class, new ConfiguredTiers([
            'tiny' => ['platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'Tiny', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => true, 'surfaces' => ['cli'], 'inline_memory' => true, 'vision' => false],
            'big' => ['platform' => 'p', 'model' => 'm', 'options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'Big', 'description' => '', 'quota_multiplier' => 1.0, 'is_default' => false, 'surfaces' => ['web'], 'inline_memory' => true, 'vision' => false],
        ]));
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/tiers');

        self::assertSame(['big'], array_column($data['tiers'], 'name'));
        self::assertSame([true], array_column($data['tiers'], 'is_default'));
    }

    public function testItFlagsTheDefaultReasoningMode(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/tiers');

        // config.test.json declares off, balanced, deep on the model behind "medium", none flagged: the first wins
        $modes = array_column($data['tiers'][1]['reasoning'], 'is_default', 'name');
        self::assertSame(['off' => true, 'balanced' => false, 'deep' => false], $modes);
    }

    public function testItSaysHowMuchContextEachTierTakes(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/tiers');

        // config.test.json sets no budget: every tier falls back to the installation's default
        self::assertSame(['fast' => 128_000, 'medium' => 128_000, 'private' => 128_000], array_column($data['tiers'], 'context_budget', 'name'));
    }

    public function testItSaysWhichTiersReadImages(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/tiers');

        // config.test.json gives vision to the model behind "medium" only
        self::assertSame(['fast' => false, 'medium' => true, 'private' => false], array_column($data['tiers'], 'vision', 'name'));
    }

    public function testItCountsThePrivateFactsEachTierCannotRead(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $theme = (new MemoryTheme())->setOwner($user)->setName('Work');
        $theme->addFact((new MemoryFact())->setContent('Hates meetings')->setPrivacy(PrivacyLevel::PRIVATE));
        $theme->addFact((new MemoryFact())->setContent('Builds apps')->setPrivacy(PrivacyLevel::PUBLIC));
        $em->persist($theme);
        $em->flush();

        $data = $this->api($client, 'GET', '/api/web/tiers');

        $counts = array_column($data['tiers'], 'withheld_private_fact_count', 'name');
        self::assertSame(1, $counts['fast']);
        self::assertSame(0, $counts['private']);
    }
}

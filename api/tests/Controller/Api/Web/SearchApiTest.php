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

use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SearchApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/search/palette');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnEmptyQueryAnswersWithTheRecentConversationsAndNoProject(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'chat'])->markActivity(new \DateTimeImmutable('-1 hour'));
        ConversationFactory::new()->scheduled()->create(['owner' => $user, 'title' => 'task'])->markActivity(new \DateTimeImmutable('-1 minute'));
        ConversationFactory::createOne(['title' => 'someone else']);
        ProjectFactory::createOne(['owner' => $user]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $data = $this->api($client, 'GET', '/api/web/search/palette');

        self::assertResponseIsSuccessful();
        self::assertSame(['task', 'chat'], array_column($data['conversations'], 'title'));
        self::assertTrue($data['conversations'][0]['scheduled']);
        self::assertSame([], $data['projects']);
    }

    public function testAnArchivedConversationIsOnlyFoundBySearching(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'shelved notes', 'archivedAt' => new \DateTimeImmutable()]);

        self::assertSame([], $this->api($client, 'GET', '/api/web/search/palette')['conversations']);
        self::assertSame(['shelved notes'], array_column($this->api($client, 'GET', '/api/web/search/palette?q=shelved')['conversations'], 'title'));
    }

    public function testAQueryMatchesConversationsAndProjectsOfTheCurrentUserOnly(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Holiday plans']);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Budget']);
        ConversationFactory::createOne(['title' => 'Holiday of someone else']);
        $project = ProjectFactory::createOne(['owner' => $user, 'name' => 'Holiday project']);
        ProjectFactory::createOne(['name' => 'Holiday of someone else']);

        $data = $this->api($client, 'GET', '/api/web/search/palette?q=holiday');

        self::assertSame(['Holiday plans'], array_column($data['conversations'], 'title'));
        self::assertSame([['id' => $project->getId(), 'name' => 'Holiday project']], $data['projects']);
    }
}

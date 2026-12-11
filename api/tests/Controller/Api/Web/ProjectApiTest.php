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

use App\Entity\Conversation;
use App\Entity\Project;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ProjectApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/projects');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListCarriesActivityAndSortsOnRequest(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $busy = ProjectFactory::createOne(['owner' => $user, 'name' => 'Zeta']);
        ProjectFactory::createOne(['owner' => $user, 'name' => 'Alpha']);
        ProjectFactory::createOne(['name' => 'Not mine']);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'project' => $busy]);
        $conversation->markActivity(new \DateTimeImmutable('+1 minute'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $recent = $this->api($client, 'GET', '/api/web/projects');

        self::assertResponseIsSuccessful();
        self::assertSame(['Zeta', 'Alpha'], array_column($recent['projects'], 'name'));
        self::assertSame(1, $recent['projects'][0]['conversation_count']);
        self::assertNotNull($recent['projects'][0]['last_activity_at']);

        $byName = $this->api($client, 'GET', '/api/web/projects?sort=name');

        self::assertSame(['Alpha', 'Zeta'], array_column($byName['projects'], 'name'));

        $unknownSort = $this->api($client, 'GET', '/api/web/projects?sort=bogus');

        self::assertSame(['Zeta', 'Alpha'], array_column($unknownSort['projects'], 'name'));
    }

    public function testCreate(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $data = $this->api($client, 'POST', '/api/web/projects', ['name' => ' Roadmap ', 'description' => '', 'instructions' => 'Be terse']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Roadmap', $data['name']);
        self::assertNull($data['description'], 'an empty optional field is stored as null');
        self::assertNull($data['context']);
        self::assertSame('Be terse', $data['instructions']);
        $project = self::getContainer()->get(EntityManagerInterface::class)->find(Project::class, $data['id']);
        self::assertSame($user->getId(), $project?->getOwner()?->getId());
    }

    public function testCreateValidates(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/projects', ['name' => '  ', 'description' => str_repeat('x', 256)]);

        self::assertResponseStatusCodeSame(422);
        self::assertEqualsCanonicalizing(['name', 'description'], array_column($data['violations'], 'propertyPath'));
    }

    public function testShowListsTheProjectConversations(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $project = ProjectFactory::createOne(['owner' => $user, 'name' => 'P']);
        ConversationFactory::createOne(['owner' => $user, 'project' => $project, 'title' => 'in']);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'out']);

        $data = $this->api($client, 'GET', '/api/web/projects/'.$project->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('P', $data['project']['name']);
        self::assertSame(['in'], array_column($data['conversations'], 'title'));
        self::assertSame($project->getId(), $data['conversations'][0]['project_id']);
    }

    public function testUpdateReplacesTheProject(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $project = ProjectFactory::createOne(['owner' => $user, 'name' => 'Old']);

        $data = $this->api($client, 'PUT', '/api/web/projects/'.$project->getId(), ['name' => 'New']);

        self::assertResponseIsSuccessful();
        self::assertSame('New', $data['name']);
        self::assertNull($data['context'], 'a field left out of a PUT is cleared');
    }

    public function testDeleteKeepsTheConversations(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $project = ProjectFactory::createOne(['owner' => $user]);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'project' => $project]);
        $projectId = $project->getId();

        $this->api($client, 'DELETE', '/api/web/projects/'.$projectId);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(Project::class, $projectId));
        // detaching is the foreign key's ON DELETE SET NULL, which SQLite does not enforce in tests
        self::assertNotNull($em->find(Conversation::class, $conversation->getId()));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>|null}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'show' => ['GET', null];
        yield 'update' => ['PUT', ['name' => 'x']];
        yield 'delete' => ['DELETE', null];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('foreignAccessCases')]
    public function testAnotherOwnersProjectIsForbidden(string $method, ?array $body): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $project = ProjectFactory::createOne();

        $this->api($client, $method, '/api/web/projects/'.$project->getId(), $body);

        self::assertResponseStatusCodeSame(403);
    }
}

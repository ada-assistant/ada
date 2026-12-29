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
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The listing (`/all`), archiving and the bulk actions.
 */
#[ResetDatabase]
final class ConversationBulkApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testTheListingMixesEveryKindAndLeavesTheArchivedOnesToTheirTab(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'plain'])->markActivity(new \DateTimeImmutable('-3 hours'));
        ConversationFactory::createOne(['owner' => $user, 'title' => 'pinned', 'favorite' => true])->markActivity(new \DateTimeImmutable('-2 hours'));
        ConversationFactory::new()->scheduled()->create(['owner' => $user, 'title' => 'task'])->markActivity(new \DateTimeImmutable('-1 hour'));
        ConversationFactory::createOne(['owner' => $user, 'title' => 'shelved', 'archivedAt' => new \DateTimeImmutable()]);
        ConversationFactory::createOne(['title' => 'someone else']);
        $this->em()->flush();

        $active = $this->api($this->client, 'GET', '/api/web/conversations/all');

        self::assertResponseIsSuccessful();
        self::assertSame(['task', 'pinned', 'plain'], array_column($active['items'], 'title'));
        self::assertSame(3, $active['total']);
        self::assertFalse($active['has_more']);
        self::assertFalse($active['items'][0]['archived']);

        $archived = $this->api($this->client, 'GET', '/api/web/conversations/all?archived=1');

        self::assertSame(['shelved'], array_column($archived['items'], 'title'));
        self::assertTrue($archived['items'][0]['archived']);
        self::assertSame(1, $archived['total']);
    }

    public function testTheListingSearchesTitlesAndMessagesAndPaginates(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Roadmap for Q3']);
        $byBody = ConversationFactory::createOne(['owner' => $user, 'title' => 'Untitled']);
        ChatMessageFactory::createOne(['conversation' => $byBody, 'content' => 'about the roadmap']);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Grocery list']);

        $found = $this->api($this->client, 'GET', '/api/web/conversations/all?q=roadmap');

        self::assertSame(2, $found['total']);
        self::assertCount(2, $found['items']);

        $page = $this->api($this->client, 'GET', '/api/web/conversations/all?limit=2');

        self::assertCount(2, $page['items']);
        self::assertTrue($page['has_more']);
        self::assertSame(3, $page['total']);
        self::assertCount(1, $this->api($this->client, 'GET', '/api/web/conversations/all?limit=2&offset=2')['items']);
    }

    public function testPatchArchivesAndUnarchivesWithoutTouchingTheRest(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user, 'title' => 'task']);
        $uri = '/api/web/conversations/'.$conversation->getUuid();

        $data = $this->api($this->client, 'PATCH', $uri, ['archived' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($data['archived'], 'a scheduled conversation can be archived too');
        self::assertSame([], $this->api($this->client, 'GET', '/api/web/conversations')['recents']);
        self::assertTrue($this->api($this->client, 'GET', $uri)['archived'], 'still readable');

        self::assertFalse($this->api($this->client, 'PATCH', $uri, ['archived' => false])['archived']);
        self::assertCount(1, $this->api($this->client, 'GET', '/api/web/conversations')['recents']);

        $this->api($this->client, 'PATCH', $uri, ['archived' => 'yes']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testBulkArchiveSkipsWhatIsNotTheUsers(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $mine = ConversationFactory::createOne(['owner' => $user]);
        $alsoMine = ConversationFactory::createOne(['owner' => $user]);
        $untouched = ConversationFactory::createOne(['owner' => $user]);
        $foreign = ConversationFactory::createOne();
        $unknown = (string) Uuid::v7();

        $data = $this->api($this->client, 'POST', '/api/web/conversations/bulk', [
            'action' => 'archive',
            'uuids' => [(string) $mine->getUuid(), (string) $alsoMine->getUuid(), (string) $foreign->getUuid(), $unknown],
        ]);

        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([(string) $mine->getUuid(), (string) $alsoMine->getUuid()], $data['done']);
        self::assertEqualsCanonicalizing([(string) $foreign->getUuid(), $unknown], $data['skipped']);
        self::assertTrue($this->reload($mine)->isArchived());
        self::assertTrue($this->reload($alsoMine)->isArchived());
        self::assertFalse($this->reload($untouched)->isArchived());
        self::assertFalse($this->reload($foreign)->isArchived());

        $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'unarchive', 'uuids' => [(string) $mine->getUuid()]]);

        self::assertFalse($this->reload($mine)->isArchived());
        self::assertTrue($this->reload($alsoMine)->isArchived());
    }

    public function testATemporaryConversationIsInNoListingAndSkippedByABulkAction(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $temporary = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $temporary->markActivity(new \DateTimeImmutable());
        $this->em()->flush();

        $listing = $this->api($this->client, 'GET', '/api/web/conversations/all');
        $data = $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'archive', 'uuids' => [(string) $temporary->getUuid()]]);

        self::assertSame(0, $listing['total']);
        self::assertSame([], $data['done']);
        self::assertSame([(string) $temporary->getUuid()], $data['skipped']);
        self::assertFalse($this->reload($temporary)->isArchived());
    }

    public function testATerminalConversationThatWasNotSharedIsSkippedByABulkAction(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $terminal = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI]);
        $terminal->markActivity(new \DateTimeImmutable());
        $this->em()->flush();

        $listing = $this->api($this->client, 'GET', '/api/web/conversations/all');
        $data = $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'delete', 'uuids' => [(string) $terminal->getUuid()]]);

        self::assertSame(0, $listing['total']);
        self::assertSame([], $data['done']);
        self::assertSame([(string) $terminal->getUuid()], $data['skipped']);
        self::assertNotNull($this->em()->find(Conversation::class, $terminal->getId()));
    }

    public function testBulkMoveFilesChatsInAProjectAndLeavesScheduledChannelsAlone(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $project = ProjectFactory::createOne(['owner' => $user]);
        $chat = ConversationFactory::createOne(['owner' => $user]);
        $scheduled = ConversationFactory::new()->scheduled()->create(['owner' => $user]);
        $uuids = [(string) $chat->getUuid(), (string) $scheduled->getUuid()];

        $data = $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'move', 'uuids' => $uuids, 'project_id' => $project->getId()]);

        self::assertSame([(string) $chat->getUuid()], $data['done']);
        self::assertSame([(string) $scheduled->getUuid()], $data['skipped']);
        self::assertSame($project->getId(), $this->reload($chat)->getProject()?->getId());
        self::assertNull($this->reload($scheduled)->getProject());

        $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'move', 'uuids' => $uuids, 'project_id' => null]);

        self::assertNull($this->reload($chat)->getProject());
    }

    public function testBulkMoveRejectsAForeignProject(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $this->api($this->client, 'POST', '/api/web/conversations/bulk', [
            'action' => 'move',
            'uuids' => [(string) $conversation->getUuid()],
            'project_id' => ProjectFactory::createOne()->getId(),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reload($conversation)->getProject());
    }

    public function testBulkDeleteRemovesOnlyTheUsersConversations(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $doomed = ConversationFactory::createMany(25, ['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $doomed[0]]);
        $kept = ConversationFactory::createOne(['owner' => $user]);
        $foreign = ConversationFactory::createOne();
        $keptId = $kept->getId();
        $foreignId = $foreign->getId();

        $data = $this->api($this->client, 'POST', '/api/web/conversations/bulk', [
            'action' => 'delete',
            'uuids' => [...array_map(static fn (Conversation $c): string => (string) $c->getUuid(), $doomed), (string) $foreign->getUuid()],
        ]);

        self::assertResponseIsSuccessful();
        self::assertCount(25, $data['done']);
        self::assertSame([(string) $foreign->getUuid()], $data['skipped']);
        $this->em()->clear();
        $left = array_map(static fn (Conversation $c): ?int => $c->getId(), $this->em()->getRepository(Conversation::class)->findAll());
        self::assertEqualsCanonicalizing([$keptId, $foreignId], $left);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testBulkRejectsAnInvalidBody(array $body): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $this->api($this->client, 'POST', '/api/web/conversations/bulk', $body);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        $uuid = (string) Uuid::v7();

        yield 'unknown action' => [['action' => 'purge', 'uuids' => [$uuid]]];
        yield 'no conversation' => [['action' => 'archive', 'uuids' => []]];
        yield 'not a uuid' => [['action' => 'archive', 'uuids' => ['1 OR 1=1']]];
        yield 'over the cap' => [['action' => 'archive', 'uuids' => array_map(static fn (): string => (string) Uuid::v7(), range(0, 100))]];
    }

    public function testBulkActionsAreRateLimitedPerUser(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $body = ['action' => 'archive', 'uuids' => [(string) Uuid::v7()]];

        // config/packages/rate_limiter.yaml: web_bulk = 10 / minute per user
        for ($i = 0; $i < 10; ++$i) {
            $this->api($this->client, 'POST', '/api/web/conversations/bulk', $body);
            self::assertResponseIsSuccessful();
        }

        $this->api($this->client, 'POST', '/api/web/conversations/bulk', $body);

        self::assertResponseStatusCodeSame(429);
    }

    public function testBulkRequiresAuthentication(): void
    {
        $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'archive', 'uuids' => [(string) Uuid::v7()]]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testBulkWithoutASameOriginSignalIsRejected(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $this->client->request('POST', '/api/web/conversations/bulk', content: json_encode(['action' => 'archive', 'uuids' => [(string) Uuid::v7()]], \JSON_THROW_ON_ERROR), server: ['CONTENT_TYPE' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
    }

    private function reload(Conversation $conversation): Conversation
    {
        $this->em()->clear();
        $fresh = $this->em()->getRepository(Conversation::class)->find($conversation->getId());
        \assert($fresh instanceof Conversation);

        return $fresh;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}

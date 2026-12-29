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

use App\Ai\Streaming\RunningTurnStore;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Entity\UserDevice;
use App\Enum\ApprovalStatus;
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ToolApprovalRequestFactory;
use App\Factory\UserFactory;
use App\Message\UserMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ConversationApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testItRequiresAuthentication(): void
    {
        $this->api($this->client, 'GET', '/api/web/conversations');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListSplitsFavouritesFromRecentsAndPaginates(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $favorite = ConversationFactory::createOne(['owner' => $user, 'title' => 'fav', 'favorite' => true]);
        $favorite->markActivity(new \DateTimeImmutable('-1 hour'));
        foreach (range(1, 3) as $i) {
            ConversationFactory::createOne(['owner' => $user, 'title' => 'c'.$i])->markActivity(new \DateTimeImmutable('-'.$i.' minutes'));
        }
        $this->entityManager()->flush();
        ConversationFactory::createOne(['title' => 'someone else']);

        $first = $this->api($this->client, 'GET', '/api/web/conversations?limit=2');

        self::assertResponseIsSuccessful();
        self::assertSame(['fav'], array_column($first['favorites'], 'title'));
        self::assertSame((string) $favorite->getUuid(), $first['favorites'][0]['uuid']);
        self::assertSame(['c1', 'c2'], array_column($first['recents'], 'title'));
        self::assertTrue($first['has_more']);
        self::assertSame(0, $first['unread_total']);

        $second = $this->api($this->client, 'GET', '/api/web/conversations?limit=2&offset=2');

        self::assertSame([], $second['favorites']);
        self::assertSame(['c3'], array_column($second['recents'], 'title'));
        self::assertFalse($second['has_more']);
    }

    public function testTheListFlagsTheConversationsWaitingForAnAnswer(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $waiting = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $waiting, 'content' => 'q']);
        $answered = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $answered, 'content' => 'q']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $answered]);
        $empty = ConversationFactory::createOne(['owner' => $user]);
        foreach ([$waiting, $answered, $empty] as $conversation) {
            $conversation->markActivity(new \DateTimeImmutable('-1 minute'));
        }
        $this->entityManager()->flush();

        $data = $this->api($this->client, 'GET', '/api/web/conversations');

        $byUuid = array_column($data['recents'], 'responding', 'uuid');
        self::assertTrue($byUuid[(string) $waiting->getUuid()]);
        self::assertFalse($byUuid[(string) $answered->getUuid()]);
        self::assertFalse($byUuid[(string) $empty->getUuid()]);
    }

    public function testTheListTellsTheSurfaceOfEachConversation(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $device = (new UserDevice())
            ->setUser($user)
            ->setName('Laptop')
            ->setSlug('laptop')
            ->setPlatform('darwin-arm64')
            ->setTokenHash(hash('sha256', 'ada_x'));
        $this->entityManager()->persist($device);
        $fromCli = ConversationFactory::createOne(['owner' => $user, 'device' => $device, 'surface' => ConversationSurface::CLI, 'webVisible' => true]);
        $fromWeb = ConversationFactory::createOne(['owner' => $user]);
        foreach ([$fromCli, $fromWeb] as $conversation) {
            $conversation->markActivity(new \DateTimeImmutable('-1 minute'));
        }
        $this->entityManager()->flush();

        $data = $this->api($this->client, 'GET', '/api/web/conversations');

        $byUuid = array_column($data['recents'], 'surface', 'uuid');
        self::assertSame('cli', $byUuid[(string) $fromCli->getUuid()]);
        self::assertSame('web', $byUuid[(string) $fromWeb->getUuid()]);
    }

    public function testTheListRejectsAnOutOfRangeLimit(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $this->api($this->client, 'GET', '/api/web/conversations?limit=1000');

        self::assertResponseStatusCodeSame(404);
    }

    public function testCreatingAConversationPersistsAndQueuesTheFirstTurn(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello', 'tier' => 'medium', 'reasoning' => 'deep']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('medium', $data['model']);
        self::assertSame('deep', $data['reasoning']);
        self::assertTrue($data['awaiting_reply']);
        self::assertSame('hello', $data['messages'][0]['content']);
        self::assertSame('user', $data['messages'][0]['role']);
        self::assertSame([], $data['pending_approvals']);
        self::assertFalse($data['read_only']);
        self::assertCount(1, $this->queuedTurns());
    }

    private function runWithResult(\App\Entity\User $owner, string $text = 'The price dropped to 399 €', ?string $tier = null): \App\Entity\ScheduledTaskRun
    {
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $owner, 'title' => 'Price watch', 'model' => $tier]);

        return \App\Factory\ScheduledTaskRunFactory::new()->create(['task' => $task, 'output' => $text, 'status' => \App\Enum\ScheduledTaskRunStatus::SUCCESS]);
    }

    public function testAConversationCanBeOpenedAboutATaskResult(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $run = $this->runWithResult($user, tier: 'medium');

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'Why did it drop?', 'task_run_id' => $run->getId()]);

        self::assertResponseStatusCodeSame(201);
        // the bubble gets the question and the quote apart; the stored row is the one text the model replays
        self::assertSame('Why did it drop?', $data['messages'][0]['content']);
        self::assertSame(['task' => 'Price watch', 'text' => 'The price dropped to 399 €'], array_intersect_key($data['messages'][0]['quote'], ['task' => 1, 'text' => 1]));
        self::assertSame(['task_id' => $run->getTask()->getId(), 'run_id' => $run->getId(), 'title' => 'Price watch'], $data['source_task']);
        self::assertSame('medium', $data['model']);

        $stored = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ChatMessage::class)->findOneBy(['role' => 'user']);
        self::assertStringStartsWith("Why did it drop?\n\n<task_result task=\"Price watch\"", (string) $stored->getContent());
        self::assertSame('Why did it drop?', $data['title']);
        self::assertCount(1, $this->queuedTurns());
    }

    public function testAQuestionIsRequiredToAskAboutAResult(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $run = $this->runWithResult($user);

        $this->api($this->client, 'POST', '/api/web/conversations', ['message' => '  ', 'task_run_id' => $run->getId()]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testAResultOfSomeoneElseIsNotFound(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $run = $this->runWithResult(UserFactory::createOne());

        $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'Why?', 'task_run_id' => $run->getId()]);
        self::assertResponseStatusCodeSame(404);

        $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'Why?', 'task_run_id' => 999999]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testARunWithoutAResultCannotBeAskedAbout(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        $silent = \App\Factory\ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => \App\Enum\ScheduledTaskRunStatus::SILENT, 'output' => 'nothing']);
        $running = \App\Factory\ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);
        $failed = \App\Factory\ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);

        foreach ([$silent, $running, $failed] as $run) {
            $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'Why?', 'task_run_id' => $run->getId()]);
            self::assertResponseStatusCodeSame(422);
        }
    }

    public function testAResultCannotBeQuotedInATemporaryConversationNorAddedToAnExistingOne(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $run = $this->runWithResult($user);

        $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'Why?', 'task_run_id' => $run->getId(), 'temporary' => true]);
        self::assertResponseStatusCodeSame(422);

        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => 'Why?', 'task_run_id' => $run->getId()]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRewordingTheQuestionKeepsTheQuotedResult(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $run = $this->runWithResult($user);
        $created = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'First wording', 'task_run_id' => $run->getId()]);
        $uuid = $created['uuid'];
        // the turn is over: an answer follows the question
        $conversation = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findOneBy(['uuid' => $uuid]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'Because.']);

        $this->api($this->client, 'PUT', '/api/web/conversations/'.$uuid.'/messages/'.$created['messages'][0]['id'], ['content' => 'Second wording']);
        self::assertResponseStatusCodeSame(202);

        $shown = $this->api($this->client, 'GET', '/api/web/conversations/'.$uuid);
        self::assertSame('Second wording', $shown['messages'][0]['content']);
        self::assertSame('The price dropped to 399 €', $shown['messages'][0]['quote']['text']);
    }

    public function testCreatingAConversationInAProject(): void
    {
        $user = UserFactory::createOne();
        $project = ProjectFactory::createOne(['owner' => $user]);
        $this->client->loginUser($user);

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello', 'project_id' => $project->getId()]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($project->getId(), $data['project_id']);
    }

    public function testATemporaryConversationIsReachedByItsAddressOnly(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);

        $created = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello', 'temporary' => true]);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($created['temporary']);
        self::assertNull($created['title']);
        self::assertCount(1, $this->queuedTurns());

        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$created['uuid']);
        self::assertTrue($detail['temporary']);

        $list = $this->api($this->client, 'GET', '/api/web/conversations');
        self::assertSame([], $list['recents']);
        self::assertSame([], $this->api($this->client, 'GET', '/api/web/search/palette?q=hello')['conversations']);
    }

    public function testAnOrdinaryConversationIsNotTemporary(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello']);

        self::assertFalse($data['temporary']);
    }

    public function testATemporaryConversationCannotBelongToAProject(): void
    {
        $user = UserFactory::createOne();
        $project = ProjectFactory::createOne(['owner' => $user]);
        $this->client->loginUser($user);

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello', 'temporary' => true, 'project_id' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('temporary', $data['violations'][0]['propertyPath']);
        self::assertSame(0, $this->conversationCount());
    }

    public function testATemporaryConversationCannotBeRenamedStarredOrFiled(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);

        $data = $this->api($this->client, 'PATCH', '/api/web/conversations/'.$conversation->getUuid(), ['favorite' => true]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('temporary', $data['code']);
    }

    public function testAMessageAddedLaterCannotMakeAConversationTemporary(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'fast']);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => 'again', 'temporary' => true]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid())['temporary']);
    }

    public function testCreatingInSomeoneElsesProjectIsRejected(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $project = ProjectFactory::createOne();

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello', 'project_id' => $project->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('project_id', $data['violations'][0]['propertyPath']);
        self::assertSame(0, $this->conversationCount());
    }

    public function testAnEmptyMessageWithoutFilesIsRejected(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->api($this->client, 'POST', '/api/web/conversations', ['message' => '   ']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('message', $data['violations'][0]['propertyPath']);
    }

    public function testTheDetailCarriesTheStepsOfTheTurnBeingAnswered(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'fast']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        $step = ['tool' => 'web_search', 'detail' => 'ada', 'started_at' => '2026-12-01T10:00:00+00:00', 'ended_at' => null, 'ok' => null];
        static::getContainer()->get(RunningTurnStore::class)->save((int) $conversation->getId(), $conversation->getId().'-1', [$step]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertResponseIsSuccessful();
        self::assertSame($conversation->getId().'-1', $data['running_turn']['stream_id']);
        self::assertSame(['web_search'], array_column($data['running_turn']['steps'], 'tool'));
        self::assertNull($data['running_turn']['steps'][0]['ended_at']);
    }

    public function testTheDetailHasNoRunningTurnOnceTheAnswerIsPersisted(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'fast']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'a', 'role' => 'assistant']);
        static::getContainer()->get(RunningTurnStore::class)->save((int) $conversation->getId(), $conversation->getId().'-1', []);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertNull($data['running_turn']);
    }

    public function testTheDetailCarriesMessagesApprovalsAndFlags(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'title' => 'T', 'model' => 'fast']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'a', 'reasoning' => 'hmm', 'role' => 'assistant']);
        ToolApprovalRequestFactory::createOne(['conversation' => $conversation, 'toolLabel' => 'tool.activity.default', 'arguments' => ['a' => 1]]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertResponseIsSuccessful();
        self::assertSame('T', $data['title']);
        self::assertSame(['q', 'a'], array_column($data['messages'], 'content'));
        self::assertFalse($data['messages'][0]['has_reasoning']);
        self::assertTrue($data['messages'][1]['has_reasoning']);
        self::assertArrayNotHasKey('reasoning', $data['messages'][1]);
        self::assertFalse($data['awaiting_reply']);
        self::assertFalse($data['has_more_messages']);
        self::assertSame('public', $data['privacy']);
        self::assertSame(0, $data['withheld_private_fact_count']);
        self::assertCount(1, $data['pending_approvals']);
        self::assertSame(['a' => 1], $data['pending_approvals'][0]['arguments']);
        self::assertSame('demo_tool', $data['pending_approvals'][0]['tool_name']);
    }

    public function testAnAssistantMessageCarriesItsTierAndReasoningMode(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'model' => 'medium', 'reasoningMode' => 'deep']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertSame('medium', $data['messages'][0]['model']);
        self::assertSame('deep', $data['messages'][0]['reasoning_mode']);
        self::assertNull($data['messages'][1]['model']);
        self::assertNull($data['messages'][1]['reasoning_mode']);
    }

    public function testAnAssistantMessageCarriesItsStepsAndDuration(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'durationMs' => 4200, 'steps' => [
            ['tool' => 'web_search', 'detail' => '“ada”', 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:02+00:00', 'ok' => true],
        ]]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertSame(4200, $data['messages'][0]['duration_ms']);
        $step = $data['messages'][0]['steps'][0];
        self::assertSame('web_search', $step['tool']);
        self::assertSame('“ada”', $step['detail']);
        self::assertSame('2026-10-05T10:00:02+00:00', $step['ended_at']);
        self::assertTrue($step['ok']);
        self::assertNotSame('', $step['label']);
        self::assertStringStartsWith('lucide:', $step['icon']);
        self::assertSame([], $data['messages'][1]['steps']);
        self::assertNull($data['messages'][1]['duration_ms']);
        self::assertSame([], $step['media']);
    }

    public function testADelegationCarriesTheCallsOfItsSubTask(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $call = ['tool' => 'web_fetch', 'detail' => 'example.org', 'started_at' => '2026-10-05T10:00:01+00:00', 'ended_at' => '2026-10-05T10:00:03+00:00', 'ok' => false, 'hosts' => ['example.org']];
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => [
            ['tool' => 'delegate_task', 'detail' => 'read', 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:09+00:00', 'ok' => true, 'children' => [$call]],
        ]]);

        $step = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid())['messages'][0]['steps'][0];

        self::assertCount(1, $step['children']);
        self::assertSame('web_fetch', $step['children'][0]['tool']);
        self::assertFalse($step['children'][0]['ok']);
        self::assertNotSame('', $step['children'][0]['label']);
        self::assertSame([], $step['children'][0]['children']);
        self::assertSame(['example.org'], $step['children'][0]['hosts']);
        self::assertSame([], $step['hosts']);
    }

    public function testAStepCarriesItsArgumentsAndAnOldOneHasNone(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $call = ['tool' => 'memory_save', 'detail' => null, 'started_at' => '2026-10-05T10:00:01+00:00', 'ended_at' => '2026-10-05T10:00:03+00:00', 'ok' => true];
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => [
            $call + ['arguments' => [['name' => 'content', 'value' => 'Possède une Seat Ateca'], ['name' => 'headers', 'value' => null]]],
            $call,
        ]]);

        $steps = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid())['messages'][0]['steps'];

        self::assertSame([['name' => 'content', 'value' => 'Possède une Seat Ateca'], ['name' => 'headers', 'value' => null]], $steps[0]['arguments']);
        self::assertSame([], $steps[1]['arguments']);
    }

    public function testAStepCarriesTheMediaItMade(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $uuid = '0198a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => [
            ['tool' => 'image_generate', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:09+00:00', 'ok' => true, 'media' => [['id' => $uuid, 'kind' => 'video']]],
        ]]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertSame([['id' => $uuid, 'kind' => 'video', 'url' => '/api/web/media/'.$uuid, 'filename' => null, 'size' => null]], $data['messages'][0]['steps'][0]['media']);
    }

    public function testSourcesCarryTheirNumberAndHostEvenWhenSavedBeforeCitations(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'sources' => [
            ['name' => 'B', 'reference' => 'https://www.b.example/x', 'snippet' => '', 'index' => 4, 'host' => 'b.example'],
        ]]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'sources' => [
            ['name' => 'A', 'reference' => 'https://www.a.example/x', 'snippet' => 's'],
            ['name' => 'C', 'reference' => 'https://c.example/', 'snippet' => ''],
        ]]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertSame([4, 'b.example'], [$data['messages'][0]['sources'][0]['index'], $data['messages'][0]['sources'][0]['host']]);
        self::assertSame([1, 'a.example'], [$data['messages'][1]['sources'][0]['index'], $data['messages'][1]['sources'][0]['host']]);
        self::assertSame([2, 'c.example'], [$data['messages'][1]['sources'][1]['index'], $data['messages'][1]['sources'][1]['host']]);
    }

    public function testAScheduledConversationLinksToItsTask(): void
    {
        $user = UserFactory::createOne(['locale' => 'fr']);
        $this->client->loginUser($user);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user]);
        $task = ScheduledTaskFactory::new()->daily('07:30')->create(['owner' => $user, 'title' => 'Morning brief', 'conversation' => $conversation]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertSame(['id' => $task->getId(), 'title' => 'Morning brief', 'schedule_label' => 'Chaque jour à 07:30'], $data['scheduled_task']);
    }

    public function testAnOrdinaryConversationHasNoTaskLink(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertArrayHasKey('scheduled_task', $data);
        self::assertNull($data['scheduled_task']);
    }

    public function testTheDetailReportsTheContextSizeOfTheLastTurn(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $fresh = ConversationFactory::createOne(['owner' => $user]);
        $used = ConversationFactory::createOne(['owner' => $user, 'contextTokens' => 14_200]);

        self::assertNull($this->api($this->client, 'GET', '/api/web/conversations/'.$fresh->getUuid())['context_tokens']);
        self::assertSame(14_200, $this->api($this->client, 'GET', '/api/web/conversations/'.$used->getUuid())['context_tokens']);
    }

    public function testTheDetailDoesNotMarkTheConversationRead(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = $this->unreadConversation($user);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertTrue($data['unread']);
    }

    public function testAScheduledConversationIsReadOnly(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user]);

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());

        self::assertTrue($data['read_only']);
        self::assertTrue($data['scheduled']);
    }

    public function testMessagesPageBackwardsFromACursor(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $ids = [];
        foreach (range(1, 52) as $i) {
            $ids[] = (int) ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'm'.$i])->getId();
        }
        $uuid = (string) $conversation->getUuid();

        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$uuid);
        self::assertCount(50, $detail['messages']);
        self::assertTrue($detail['has_more_messages']);
        self::assertSame('m3', $detail['messages'][0]['content']);

        $page = $this->api($this->client, 'GET', '/api/web/conversations/'.$uuid.'/messages?before='.$detail['messages'][0]['id']);

        self::assertSame(['m1', 'm2'], array_column($page['messages'], 'content'));
        self::assertFalse($page['has_more']);
    }

    public function testAppendQueuesAMessageAndKeepsTheConversationTierByDefault(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'medium', 'reasoning' => 'deep']);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => 'more']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(['more'], array_map(static fn (object $m): string => $m->content, $this->queuedTurns()));
        self::assertSame('more', $this->lastMessage($conversation)->getContent());
    }

    public function testAppendCanSwitchTheTierAndReasoning(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'fast']);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => 'more', 'tier' => 'medium', 'reasoning' => 'balanced']);

        self::assertResponseStatusCodeSame(202);
        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());
        self::assertSame('medium', $detail['model']);
        self::assertSame('balanced', $detail['reasoning']);
    }

    public function testAppendIsRefusedOnAScheduledConversation(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user]);

        $data = $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => 'x']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('read_only', $data['code']);
    }

    public function testATerminalConversationIsReadOnlyOnTheWeb(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI, 'webVisible' => true]);
        ChatMessageFactory::new()->user()->create(['conversation' => $conversation]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);
        $base = '/api/web/conversations/'.$conversation->getUuid();

        $detail = $this->api($this->client, 'GET', $base);
        self::assertTrue($detail['read_only']);
        self::assertSame('cli', $detail['surface']);

        foreach ([['POST', '/messages', ['message' => 'x']], ['POST', '/regenerate', []], ['PUT', '/messages/1', ['content' => 'x']], ['POST', '/stop', []]] as [$method, $path, $body]) {
            $data = $this->api($this->client, $method, $base.$path, $body);
            self::assertResponseStatusCodeSame(409, $method.' '.$path);
            self::assertSame('read_only', $data['code']);
        }
    }

    public function testATerminalConversationItsOwnerDidNotShareDoesNotExistForTheWeb(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI, 'title' => 'Parser']);
        $conversation->markActivity(new \DateTimeImmutable('-1 minute'));
        $message = ChatMessageFactory::new()->user()->create(['conversation' => $conversation, 'content' => 'secret parser code']);
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation]);
        $this->entityManager()->flush();
        $base = '/api/web/conversations/'.$conversation->getUuid();

        $routes = [
            ['GET', $base, []],
            ['GET', $base.'/messages', []],
            ['POST', $base.'/messages', ['message' => 'x']],
            ['PUT', $base.'/messages/'.$message->getId(), ['content' => 'x']],
            ['POST', $base.'/regenerate', []],
            ['POST', $base.'/stop', []],
            ['POST', $base.'/read', []],
            ['PATCH', $base, ['title' => 'Mine now']],
            ['DELETE', $base, []],
            ['POST', $base.'/approvals/'.$approval->getId(), ['decision' => 'approve']],
            // the path as the router reads it, not as it was typed
            ['GET', '/api/%77eb/conversations/'.$conversation->getUuid(), []],
        ];
        foreach ($routes as [$method, $path, $body]) {
            $this->api($this->client, $method, $path, $body);
            self::assertResponseStatusCodeSame(404, $method.' '.$path);
        }

        $listing = $this->api($this->client, 'GET', '/api/web/conversations');
        self::assertSame([], $listing['recents']);
        self::assertSame(0, $this->api($this->client, 'GET', '/api/web/conversations/all?q=parser')['total']);
        self::assertStringNotContainsString((string) $conversation->getUuid(), (string) json_encode($this->api($this->client, 'GET', '/api/web/search/palette?q=parser')));
        $stored = $this->entityManager()->find(Conversation::class, $conversation->getId());
        self::assertSame('Parser', $stored?->getTitle());
        self::assertSame(ApprovalStatus::PENDING, $this->entityManager()->find(ToolApprovalRequest::class, $approval->getId())?->getStatus());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('decisions')]
    public function testAnApprovalOfATerminalIsNeverDecidedFromTheWeb(string $decision): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI, 'webVisible' => true]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'do it']);
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation]);

        $data = $this->api($this->client, 'POST', \sprintf('/api/web/conversations/%s/approvals/%d', $conversation->getUuid(), $approval->getId()), ['decision' => $decision, 'remember' => true]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('read_only', $data['code']);
        self::assertSame(ApprovalStatus::PENDING, $this->entityManager()->find(ToolApprovalRequest::class, $approval->getId())?->getStatus());
        self::assertSame([], $this->queuedTurns());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function decisions(): iterable
    {
        yield 'approve' => ['approve'];
        yield 'deny' => ['deny'];
    }

    public function testEditReplacesTheLastUserMessage(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'a']);
        $last = ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'typo']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'b']);

        $this->api($this->client, 'PUT', \sprintf('/api/web/conversations/%s/messages/%d', $conversation->getUuid(), $last->getId()), ['content' => ' fixed ']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(['fixed'], array_map(static fn (object $m): string => $m->content, $this->queuedTurns()));
    }

    public function testEditRefusesAMessageThatIsNotTheLastUserOne(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $first = ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q2']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);

        $data = $this->api($this->client, 'PUT', \sprintf('/api/web/conversations/%s/messages/%d', $conversation->getUuid(), $first->getId()), ['content' => 'x']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_editable', $data['code']);
    }

    public function testEditRefusesWhileATurnIsInProgress(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $last = ChatMessageFactory::createOne(['conversation' => $conversation]);

        $data = $this->api($this->client, 'PUT', \sprintf('/api/web/conversations/%s/messages/%d', $conversation->getUuid(), $last->getId()), ['content' => 'x']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('turn_in_progress', $data['code']);
    }

    public function testEditRejectsBlankContent(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $last = ChatMessageFactory::createOne(['conversation' => $conversation]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);

        $this->api($this->client, 'PUT', \sprintf('/api/web/conversations/%s/messages/%d', $conversation->getUuid(), $last->getId()), ['content' => '  ']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testRegenerateQueuesTheLastTurnAndCanSwitchTier(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'fast']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        ChatMessageFactory::new()->errored()->create(['conversation' => $conversation, 'content' => 'boom']);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/regenerate', ['tier' => 'medium']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(['q'], array_map(static fn (object $m): string => $m->content, $this->queuedTurns()));
        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());
        self::assertSame('medium', $detail['model']);
    }

    public function testRegenerateAcceptsAnEmptyBody(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'q']);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'content' => 'a']);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/regenerate');

        self::assertResponseStatusCodeSame(202);
    }

    public function testRegenerateRejectsAnUnknownTier(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $data = $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/regenerate', ['tier' => 'nope']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('tier', $data['violations'][0]['propertyPath']);
    }

    public function testRegenerateWithNothingToRegenerateIsAConflict(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $data = $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/regenerate');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_regenerable', $data['code']);
    }

    public function testStopRaisesTheCancellationFlag(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/stop');

        self::assertResponseStatusCodeSame(204);
        $cancellation = self::getContainer()->get(\App\Ai\Streaming\ChatCancellation::class);
        self::assertTrue($cancellation->isRequested((int) $conversation->getId()));
    }

    public function testApprovingAToolRecordsTheDecisionAndResubmitsTheTurn(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'do it']);
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation]);

        $data = $this->api($this->client, 'POST', \sprintf('/api/web/conversations/%s/approvals/%d', $conversation->getUuid(), $approval->getId()), ['decision' => 'approve', 'remember' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame('approved', $data['status']);
        $stored = $this->entityManager()->find(ToolApprovalRequest::class, $approval->getId());
        self::assertTrue($stored?->isRememberForConversation());
        self::assertSame(['do it'], array_map(static fn (object $m): string => $m->content, $this->queuedTurns()));
    }

    public function testDenyingAToolOnlyRecordsTheDecision(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation]);

        $data = $this->api($this->client, 'POST', \sprintf('/api/web/conversations/%s/approvals/%d', $conversation->getUuid(), $approval->getId()), ['decision' => 'deny']);

        self::assertResponseIsSuccessful();
        self::assertSame('denied', $data['status']);
        self::assertSame([], $this->queuedTurns());
    }

    public function testAnApprovalCannotBeDecidedTwice(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation, 'status' => ApprovalStatus::DENIED]);

        $data = $this->api($this->client, 'POST', \sprintf('/api/web/conversations/%s/approvals/%d', $conversation->getUuid(), $approval->getId()), ['decision' => 'approve']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('already_resolved', $data['code']);
    }

    public function testAnApprovalOfAnotherConversationIsNotFound(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $foreign = ToolApprovalRequestFactory::createOne(['conversation' => ConversationFactory::createOne(['owner' => $user])]);

        $this->api($this->client, 'POST', \sprintf('/api/web/conversations/%s/approvals/%d', $conversation->getUuid(), $foreign->getId()), ['decision' => 'approve']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testApprovalRejectsAnUnknownDecision(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $approval = ToolApprovalRequestFactory::createOne(['conversation' => $conversation]);

        $this->api($this->client, 'POST', \sprintf('/api/web/conversations/%s/approvals/%d', $conversation->getUuid(), $approval->getId()), ['decision' => 'maybe']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testReadMarksTheConversationRead(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = $this->unreadConversation($user);

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/read');

        self::assertResponseStatusCodeSame(204);
        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());
        self::assertFalse($detail['unread']);
    }

    public function testReadAcceptsABodylessBeacon(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = $this->unreadConversation($user);

        $this->client->request('POST', '/api/web/conversations/'.$conversation->getUuid().'/read', server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(204);
    }

    public function testPatchRenamesAndFreezesTheTitle(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'title' => 'old', 'titlePending' => true]);

        $data = $this->api($this->client, 'PATCH', '/api/web/conversations/'.$conversation->getUuid(), ['title' => '  New title ']);

        self::assertResponseIsSuccessful();
        self::assertSame('New title', $data['title']);
        self::assertFalse($data['title_pending']);
    }

    public function testPatchRejectsABlankTitle(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'title' => 'old']);

        $this->api($this->client, 'PATCH', '/api/web/conversations/'.$conversation->getUuid(), ['title' => ' ']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testPatchTogglesFavouriteAndMovesToAProject(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $project = ProjectFactory::createOne(['owner' => $user]);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $uri = '/api/web/conversations/'.$conversation->getUuid();

        $data = $this->api($this->client, 'PATCH', $uri, ['favorite' => true, 'project_id' => $project->getId()]);

        self::assertResponseIsSuccessful();
        self::assertTrue($data['favorite']);
        self::assertSame($project->getId(), $data['project_id']);

        $data = $this->api($this->client, 'PATCH', $uri, ['project_id' => null]);

        self::assertNull($data['project_id']);
        self::assertTrue($data['favorite'], 'a key left out is left unchanged');
    }

    public function testPatchRejectsAForeignProject(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $foreign = ProjectFactory::createOne();

        $this->api($this->client, 'PATCH', '/api/web/conversations/'.$conversation->getUuid(), ['project_id' => $foreign->getId()]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testPatchRejectsAWronglyTypedFavourite(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $this->api($this->client, 'PATCH', '/api/web/conversations/'.$conversation->getUuid(), ['favorite' => 'yes']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testPatchIgnoresFavouriteAndProjectOnAScheduledConversation(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user]);

        $data = $this->api($this->client, 'PATCH', '/api/web/conversations/'.$conversation->getUuid(), ['favorite' => true]);

        self::assertResponseIsSuccessful();
        self::assertFalse($data['favorite']);
    }

    public function testDeleteRemovesTheConversation(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation]);
        $uuid = (string) $conversation->getUuid();

        $this->api($this->client, 'DELETE', '/api/web/conversations/'.$uuid);

        self::assertResponseStatusCodeSame(204);
        $this->api($this->client, 'GET', '/api/web/conversations/'.$uuid);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->entityManager()->getRepository(ChatMessage::class)->count([]));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>|null}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'show' => ['GET', '', null];
        yield 'messages' => ['GET', '/messages', null];
        yield 'append' => ['POST', '/messages', ['message' => 'x']];
        yield 'stop' => ['POST', '/stop', null];
        yield 'regenerate' => ['POST', '/regenerate', null];
        yield 'read' => ['POST', '/read', null];
        yield 'patch' => ['PATCH', '', ['title' => 'x']];
        yield 'delete' => ['DELETE', '', null];
        yield 'approval' => ['POST', '/approvals/1', ['decision' => 'approve']];
        yield 'edit' => ['PUT', '/messages/1', ['content' => 'x']];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignAccessCases')]
    public function testAnotherOwnersConversationIsForbidden(string $method, string $suffix, ?array $body): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $conversation = ConversationFactory::createOne();

        $this->api($this->client, $method, '/api/web/conversations/'.$conversation->getUuid().$suffix, $body);

        self::assertResponseStatusCodeSame(403);
    }

    public function testMessagesAreRateLimitedPerUser(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        // config/packages/rate_limiter.yaml: web_message = 30 / minute per user
        for ($i = 0; $i < 30; ++$i) {
            $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'hello #'.$i]);
            self::assertResponseStatusCodeSame(201);
        }

        $this->api($this->client, 'POST', '/api/web/conversations', ['message' => 'one too many']);

        self::assertResponseStatusCodeSame(429);
    }

    public function testAWriteWithoutASameOriginSignalIsRejected(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $this->client->request('POST', '/api/web/conversations', content: json_encode(['message' => 'x'], \JSON_THROW_ON_ERROR), server: ['CONTENT_TYPE' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return list<UserMessage>
     */
    private function queuedTurns(): array
    {
        return array_values(array_map(
            static fn ($envelope): object => $envelope->getMessage(),
            array_filter(self::getQueuedMessages('chat'), static fn ($envelope): bool => $envelope->getMessage() instanceof UserMessage),
        ));
    }

    private function conversationCount(): int
    {
        return $this->entityManager()->getRepository(Conversation::class)->count([]);
    }

    private function lastMessage(object $conversation): ChatMessage
    {
        $messages = $this->entityManager()->getRepository(ChatMessage::class)->findBy(['conversation' => $conversation->getId()], ['id' => 'DESC'], 1);
        self::assertNotEmpty($messages);

        return $messages[0];
    }

    private function unreadConversation(object $user): object
    {
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $conversation->markActivity(new \DateTimeImmutable('-1 minute'));
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, new \DateTimeImmutable('-1 hour'));
        $this->entityManager()->flush();

        return $conversation;
    }

    private function entityManager(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}

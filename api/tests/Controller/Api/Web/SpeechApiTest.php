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
use App\Entity\User;
use App\Entity\UserTokenUsage;
use App\Enum\MediaKind;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Media\AudioGenerator;
use App\Media\SpeechCache;
use App\Media\VoiceSettings;
use App\Tests\Double\StaticConfigStore;
use App\Tests\Media\MediaTestHelpers;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SpeechApiTest extends WebTestCase
{
    use MediaTestHelpers;
    use WebApiTestTrait;

    private string $dir;
    /** @var list<string> what the audio model was asked to say */
    private array $spoken = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ada_speech_api_'.uniqid();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
        parent::tearDown();
    }

    private function client(bool $readAloud = true, int $status = 200, int $maxChars = 4000): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($status): MockResponse {
            $this->spoken[] = json_decode($options['body'], true)['input'];

            return 200 === $status ? $this->binary(self::mp3(), 'audio/mpeg') : $this->json(['error' => 'down'], $status);
        });
        $container = self::getContainer();
        $container->set(SpeechCache::class, new SpeechCache($this->dir, new Filesystem()));
        $container->set(AudioGenerator::class, new AudioGenerator($this->endpoint(MediaKind::Audio, $http, quotaCost: 400)));
        $container->set(VoiceSettings::class, new VoiceSettings(new StaticConfigStore([
            'platforms' => ['p' => ['base_url' => 'https://x']],
            'models' => ['tts' => ['platform' => 'p', 'model' => 'tts', 'modalities' => ['output' => ['audio']]]],
            'advanced' => ['voice' => ['read_aloud' => $readAloud, 'read_aloud_max_chars' => $maxChars]],
        ])));

        return $client;
    }

    /**
     * @return array{Conversation, int} a conversation and the id of its answer
     */
    private function answer(User $owner, string $content = "## Bonjour\n\nVoici **la réponse** [1].", string $role = 'assistant', bool $error = false): array
    {
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation, 'role' => $role, 'content' => $content, 'error' => $error]);

        return [$conversation, (int) $message->getId()];
    }

    private function uri(Conversation $conversation, int $id): string
    {
        return \sprintf('/api/web/conversations/%s/messages/%d/speech', $conversation->getUuid()->toRfc4122(), $id);
    }

    public function testAnAnswerIsReadOnceAndServedFromTheCacheAfterwards(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user);

        $first = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertResponseIsSuccessful();
        self::assertFalse($first['truncated']);
        self::assertMatchesRegularExpression('#^'.preg_quote($this->uri($conversation, $id), '#').'/[a-f0-9]{32}$#', $first['url']);
        // what is spoken is the text, not its Markdown
        self::assertSame(["Bonjour\n\nVoici la réponse ."], $this->spoken);

        $second = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertSame($first, $second);
        self::assertCount(1, $this->spoken);
        $usage = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT source, units, weighted_output_tokens FROM usage_record');
        self::assertCount(1, $usage);
        self::assertSame(['media', 1, 400], [$usage[0]['source'], (int) $usage[0]['units'], (int) $usage[0]['weighted_output_tokens']]);
        // out of the library and of the storage quota
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM generated_media'));

        $client->request('GET', $first['url'], server: ['HTTP_RANGE' => 'bytes=0-9']);

        self::assertResponseStatusCodeSame(206);
        $response = $client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('audio/mpeg', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function testALongAnswerIsReadInPart(): void
    {
        $client = $this->client(maxChars: 200);
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user, str_repeat('Une phrase assez courte. ', 30));

        $data = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertTrue($data['truncated']);
        self::assertLessThanOrEqual(200, mb_strlen($this->spoken[0]));
        self::assertStringEndsWith('courte.', $this->spoken[0]);
    }

    public function testOnlyTheOwnerHearsAnAnswer(): void
    {
        $client = $this->client();
        $owner = UserFactory::createOne();
        [$conversation, $id] = $this->answer($owner);
        $client->loginUser($owner);
        $url = $this->api($client, 'POST', $this->uri($conversation, $id))['url'];

        $client->loginUser(UserFactory::createOne());
        $this->api($client, 'POST', $this->uri($conversation, $id));
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, $this->spoken);
    }

    public function testOnlyAnAnswerOfTheConversationIsRead(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation] = $this->answer($user);
        [, $elsewhere] = $this->answer($user);
        [$asking, $question] = $this->answer($user, 'Une question', Role::User->value);
        [$failing, $failure] = $this->answer($user, 'The model is down.', error: true);

        foreach ([[$conversation, $elsewhere], [$asking, $question], [$failing, $failure], [$conversation, 999_999]] as [$where, $id]) {
            $this->api($client, 'POST', $this->uri($where, $id));
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame([], $this->spoken);
    }

    public function testAnAnswerWithNothingToSayIsRefused(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user, "```\necho 1;\n```");

        $data = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('nothing_to_read', $data['code']);
        self::assertSame([], $this->spoken);
    }

    public function testAnInstanceWithoutAVoiceSaysSo(): void
    {
        $client = $this->client(readAloud: false);
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user);

        $data = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertResponseStatusCodeSame(503);
        self::assertSame('read_aloud_unavailable', $data['code']);
        self::assertSame([], $this->spoken);
    }

    public function testASpentQuotaRefusesBeforeThePaidCall(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne(['outputTokenQuota' => 10]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist((new UserTokenUsage($em->getReference(User::class, $user->getId()), (new \DateTimeImmutable('first day of this month'))->format('Y-m')))->setOutputTokens(10));
        $em->flush();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user);

        $data = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertResponseStatusCodeSame(429);
        self::assertSame('quota_exceeded', $data['code']);
        self::assertSame([], $this->spoken);
    }

    public function testAProviderFailureIsNeitherKeptNorBilled(): void
    {
        $client = $this->client(status: 500);
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user);

        $data = $this->api($client, 'POST', $this->uri($conversation, $id));

        self::assertResponseStatusCodeSame(502);
        self::assertSame('speech_failed', $data['code']);
        self::assertDirectoryDoesNotExist($this->dir.'/speech');
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM usage_record'));
    }

    public function testNewReadingsAreRateLimitedButNotListeningAgain(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $answers = [];
        for ($i = 0; $i < 11; ++$i) {
            $answers[] = $this->answer($user, 'Réponse numéro '.$i.'.');
        }

        foreach (\array_slice($answers, 0, 10) as [$conversation, $id]) {
            $this->api($client, 'POST', $this->uri($conversation, $id));
            self::assertResponseIsSuccessful();
        }
        $this->api($client, 'POST', $this->uri(...$answers[10]));
        self::assertResponseStatusCodeSame(429);

        $this->api($client, 'POST', $this->uri(...$answers[0]));
        self::assertResponseIsSuccessful();
        self::assertCount(10, $this->spoken);
    }

    public function testADeletedConversationLeavesNoReading(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user);
        $url = $this->api($client, 'POST', $this->uri($conversation, $id))['url'];
        $folder = $this->dir.'/speech/'.$conversation->getUuid()->toRfc4122();
        self::assertDirectoryExists($folder);

        $this->api($client, 'DELETE', '/api/web/conversations/'.$conversation->getUuid()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertDirectoryDoesNotExist($folder);
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAReadingThatIsGoneIsNotFound(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        [$conversation, $id] = $this->answer($user);

        $client->request('GET', $this->uri($conversation, $id).'/'.str_repeat('a', 32));

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->spoken);
    }
}

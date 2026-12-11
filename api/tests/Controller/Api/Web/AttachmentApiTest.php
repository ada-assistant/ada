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

use App\Attachment\AttachmentStorage;
use App\Attachment\UploadValidator;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\MessageAttachment;
use App\Entity\User;
use App\Enum\AttachmentKind;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Message\PurgeTemporaryConversations;
use App\Message\UserMessage;
use App\MessageHandler\PurgeTemporaryConversationsHandler;
use App\Tests\Attachment\AttachmentFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AttachmentApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    /**
     * What the SPA sends when a message carries files: a multipart form, not JSON.
     *
     * @param array<string, string> $fields
     * @param list<UploadedFile>    $files
     *
     * @return array<string, mixed>
     */
    private function send(string $uri, array $fields, array $files): array
    {
        $this->client->request('POST', $uri, $fields, ['attachments' => $files], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $content = (string) $this->client->getResponse()->getContent();

        return '' === $content ? [] : json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testAnExpiredTemporaryConversationGoesWithItsFiles(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);

        // a multipart form carries the flag as text
        $data = $this->send('/api/web/conversations', ['message' => 'What does it say?', 'temporary' => '1'], [AttachmentFixture::upload('notes.md', '# Plan')]);

        self::assertResponseStatusCodeSame(201);
        self::assertTrue($data['temporary']);
        $stored = $this->em()->getRepository(MessageAttachment::class)->findAll();
        self::assertCount(1, $stored);
        $path = self::getContainer()->get(AttachmentStorage::class)->path($stored[0]);
        self::assertFileExists($path);

        $handler = self::getContainer()->get(PurgeTemporaryConversationsHandler::class);
        $handler(new PurgeTemporaryConversations());
        self::assertCount(1, $this->em()->getRepository(Conversation::class)->findAll());

        $this->em()->getConnection()->executeStatement('UPDATE conversation SET last_activity_at = :at', ['at' => new \DateTimeImmutable('-25 hours')->format('Y-m-d H:i:s')]);
        $this->em()->clear();
        $handler(new PurgeTemporaryConversations());

        self::assertSame([], $this->em()->getRepository(Conversation::class)->findAll());
        self::assertSame([], $this->em()->getRepository(MessageAttachment::class)->findAll());
        self::assertFileDoesNotExist($path);
    }

    public function testAConversationStartsWithAnAttachedTextFile(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);

        $data = $this->send('/api/web/conversations', ['message' => 'What does it say?'], [AttachmentFixture::upload('notes.md', "# Plan\nShip it")]);

        self::assertResponseStatusCodeSame(201);
        $attachments = $data['messages'][0]['attachments'];
        self::assertCount(1, $attachments);
        self::assertSame('file', $attachments[0]['kind']);
        self::assertSame('notes.md', $attachments[0]['filename']);
        self::assertSame('/api/web/attachments/'.$attachments[0]['id'], $attachments[0]['url']);

        $stored = $this->em()->getRepository(MessageAttachment::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame(AttachmentKind::Document, $stored[0]->getKind());
        self::assertSame("# Plan\nShip it", $stored[0]->getExtractedText());
        self::assertSame($user->getId(), $stored[0]->getOwner()?->getId());
        self::assertFileExists(self::getContainer()->get(AttachmentStorage::class)->path($stored[0]));

        $queued = $this->queuedTurns();
        self::assertCount(1, $queued);
        self::assertSame($stored[0]->getMessage()?->getId(), $queued[0]->chatMessageId);
    }

    public function testAMessageMayBeFilesOnly(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->send('/api/web/conversations', ['message' => ''], [AttachmentFixture::upload('report.pdf', AttachmentFixture::pdf('Hello PDF'))]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('', $data['messages'][0]['content']);
        self::assertSame('Hello PDF', $this->em()->getRepository(MessageAttachment::class)->findAll()[0]->getExtractedText());
    }

    public function testAnEmptyMessageWithoutFilesIsStillRefused(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->send('/api/web/conversations', ['message' => ' '], []);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('message', $data['violations'][0]['propertyPath']);
    }

    public function testAnImageNeedsAModelThatSees(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->send('/api/web/conversations', ['message' => 'look', 'tier' => 'fast'], [AttachmentFixture::upload('chart.png', AttachmentFixture::png())]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('attachments', $data['violations'][0]['propertyPath']);
        self::assertStringContainsString('chart.png', $data['violations'][0]['title']);
        self::assertSame(0, $this->em()->getRepository(Conversation::class)->count([]));

        $data = $this->send('/api/web/conversations', ['message' => 'look', 'tier' => 'medium'], [AttachmentFixture::upload('chart.png', AttachmentFixture::png())]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('image', $data['messages'][0]['attachments'][0]['kind']);
    }

    public function testOneBadFileRefusesTheWholeMessage(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->send('/api/web/conversations', ['message' => 'two files'], [
            AttachmentFixture::upload('ok.txt', 'fine'),
            AttachmentFixture::upload('tool.zip', "PK\x03\x04\0\0"),
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('attachments', $data['violations'][0]['propertyPath']);
        self::assertSame(0, $this->em()->getRepository(Conversation::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(MessageAttachment::class)->count([]));
        self::assertCount(0, $this->queuedTurns());
    }

    public function testTooManyFilesAreRefused(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $files = array_map(static fn (int $i): UploadedFile => AttachmentFixture::upload($i.'.txt', 'x'), range(1, 6));

        $data = $this->send('/api/web/conversations', ['message' => 'many'], $files);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('attachments', $data['violations'][0]['propertyPath']);
    }

    public function testAFileCanBeAppendedToAnExistingConversation(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $this->send('/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => 'and this one'], [AttachmentFixture::upload('data.csv', "a,b\n1,2")]);

        self::assertResponseStatusCodeSame(202);
        $stored = $this->em()->getRepository(MessageAttachment::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame('data.csv', $stored[0]->getFilename());
        self::assertSame("a,b\n1,2", $stored[0]->getExtractedText());
        self::assertSame($stored[0]->getMessage()?->getId(), $this->queuedTurns()[0]->chatMessageId);
    }

    public function testALineBreakSentAsMultipartIsStoredAsLf(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $this->send('/api/web/conversations/'.$conversation->getUuid().'/messages', ['message' => "one\r\ntwo"], [AttachmentFixture::upload('data.csv', "a,b\n1,2")]);

        self::assertResponseStatusCodeSame(202);
        $stored = $this->em()->getRepository(MessageAttachment::class)->findAll();
        self::assertSame("one\ntwo", $stored[0]->getMessage()?->getContent());
    }

    public function testTheMessagesOfAConversationCarryTheirAttachments(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation]);
        $this->attach($user, $message, AttachmentKind::Document, 'text/plain', 'a.txt', 'abc');
        // a request starts from a fresh identity map: the message's collection is read from the database
        $this->em()->clear();

        $data = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid().'/messages');

        self::assertSame('a.txt', $data['messages'][0]['attachments'][0]['filename']);
        self::assertSame(3, $data['messages'][0]['attachments'][0]['size']);
    }

    public function testItRequiresAuthentication(): void
    {
        $owner = UserFactory::createOne();
        $attachment = $this->attach($owner, $this->message($owner), AttachmentKind::Document, 'text/plain', 'a.txt', 'abc');

        $this->client->request('GET', '/api/web/attachments/'.$attachment->getUuid());

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheOwnerDownloadsATextFileAndNeverRendersIt(): void
    {
        $owner = UserFactory::createOne();
        $this->client->loginUser($owner);
        $attachment = $this->attach($owner, $this->message($owner), AttachmentKind::Document, 'text/plain', 'page.html', '<script>alert(1)</script>');

        $this->client->request('GET', '/api/web/attachments/'.$attachment->getUuid());

        self::assertResponseIsSuccessful();
        $response = $this->client->getInternalResponse();
        self::assertSame('text/plain; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertStringStartsWith('attachment', (string) $response->getHeader('Content-Disposition'));
        self::assertStringContainsString('page.html', (string) $response->getHeader('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->getHeader('Content-Security-Policy'));
        self::assertStringContainsString('private', (string) $response->getHeader('Cache-Control'));
    }

    public function testAnImageIsServedInline(): void
    {
        $owner = UserFactory::createOne();
        $this->client->loginUser($owner);
        $attachment = $this->attach($owner, $this->message($owner), AttachmentKind::Image, 'image/png', 'chart.png', AttachmentFixture::png());

        $this->client->request('GET', '/api/web/attachments/'.$attachment->getUuid());

        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getInternalResponse()->getHeader('Content-Type'));
        self::assertStringStartsWith('inline', (string) $this->client->getInternalResponse()->getHeader('Content-Disposition'));
    }

    public function testAnotherUserCannotReadIt(): void
    {
        $owner = UserFactory::createOne();
        $attachment = $this->attach($owner, $this->message($owner), AttachmentKind::Document, 'text/plain', 'a.txt', 'secret');
        $this->client->loginUser(UserFactory::createOne());

        $this->client->request('GET', '/api/web/attachments/'.$attachment->getUuid());

        self::assertResponseStatusCodeSame(403);
    }

    public function testAMissingFileIsA404(): void
    {
        $owner = UserFactory::createOne();
        $this->client->loginUser($owner);
        $attachment = $this->attach($owner, $this->message($owner), AttachmentKind::Document, 'text/plain', 'a.txt', 'abc', withFile: false);

        $this->client->request('GET', '/api/web/attachments/'.$attachment->getUuid());

        self::assertResponseStatusCodeSame(404);
    }

    public function testRemovingAConversationDeletesTheFilesOfItsMessages(): void
    {
        $owner = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        $attachment = $this->attach($owner, ChatMessageFactory::createOne(['conversation' => $conversation]), AttachmentKind::Document, 'text/plain', 'a.txt', 'abc');
        $path = self::getContainer()->get(AttachmentStorage::class)->path($attachment);
        self::assertFileExists($path);

        $this->em()->clear();
        $this->em()->remove($this->em()->getRepository(Conversation::class)->find($conversation->getId()));
        $this->em()->flush();

        self::assertFileDoesNotExist($path);
        self::assertSame(0, $this->em()->getRepository(MessageAttachment::class)->count([]));
    }

    public function testABulkDeletionDeletesTheFilesToo(): void
    {
        $owner = UserFactory::createOne();
        $this->client->loginUser($owner);
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        $attachment = $this->attach($owner, ChatMessageFactory::createOne(['conversation' => $conversation]), AttachmentKind::Document, 'text/plain', 'a.txt', 'abc');
        $path = self::getContainer()->get(AttachmentStorage::class)->path($attachment);
        self::assertFileExists($path);

        $this->api($this->client, 'POST', '/api/web/conversations/bulk', ['action' => 'delete', 'uuids' => [(string) $conversation->getUuid()]]);

        self::assertResponseIsSuccessful();
        self::assertFileDoesNotExist($path);
        self::assertSame(0, $this->em()->getRepository(MessageAttachment::class)->count([]));
    }

    public function testRemovingAUserDeletesTheirAttachmentFiles(): void
    {
        $owner = UserFactory::createOne();
        $attachment = $this->attach($owner, $this->message($owner), AttachmentKind::Document, 'text/plain', 'a.txt', 'abc');
        $path = self::getContainer()->get(AttachmentStorage::class)->path($attachment);

        $this->em()->clear();
        $this->em()->remove($this->em()->getRepository(User::class)->find($owner->getId()));
        $this->em()->flush();

        self::assertFileDoesNotExist($path);
    }

    public function testTheSessionTellsTheUploadLimits(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->api($this->client, 'GET', '/api/web/me');

        $limits = self::getContainer()->get(UploadValidator::class)->limits();

        self::assertSame(['max_file_bytes' => $limits->maxFileBytes, 'max_files' => 5, 'max_total_bytes' => $limits->maxTotalBytes], $data['uploads']);
    }

    private function message(User $owner): ChatMessage
    {
        return ChatMessageFactory::createOne(['conversation' => ConversationFactory::createOne(['owner' => $owner])]);
    }

    private function attach(User $owner, ChatMessage $message, AttachmentKind $kind, string $mime, string $name, string $bytes, bool $withFile = true): MessageAttachment
    {
        $attachment = new MessageAttachment($owner, $message, $kind, $mime, \strlen($bytes), $name);
        $this->em()->persist($attachment);
        $this->em()->flush();
        if ($withFile) {
            self::getContainer()->get(AttachmentStorage::class)->write($attachment, AttachmentFixture::upload($name, $bytes)->getPathname());
        }

        return $attachment;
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

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }
}

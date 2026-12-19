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

use App\Artifact\ArtifactWriter;
use App\Entity\Conversation;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Media\GeneratedMediaStorage;
use App\Message\PurgeTemporaryConversations;
use App\MessageHandler\PurgeTemporaryConversationsHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class LibraryApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private function media(User $owner, Conversation $conversation, MediaKind $kind = MediaKind::File, ?string $filename = 'report.pdf', string $bytes = 'bytes'): GeneratedMedia
    {
        $media = new GeneratedMedia($owner, $conversation, $kind, 'application/pdf', \strlen($bytes), "a  long\nprompt", 'a-model', $filename);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($media);
        $em->flush();
        self::getContainer()->get(GeneratedMediaStorage::class)->write($media, $bytes);

        return $media;
    }

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/library');

        self::assertResponseStatusCodeSame(401);
    }

    public function testItListsArtifactsAndGeneratedFilesOfTheUserWithTheSpaceTheyTake(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $other = UserFactory::createOne();
        $client->loginUser($user);
        $writer = self::getContainer()->get(ArtifactWriter::class);
        $conversation = ConversationFactory::createOne(['owner' => $user]);

        $artifact = $writer->create($user, ArtifactType::HTML, 'Dashboard', '<p>x</p>', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        $file = $this->media($user, $conversation);
        $image = $this->media($user, $conversation, MediaKind::Image, null);
        $writer->create($other, ArtifactType::DOCUMENT, 'Not mine', '# x', ArtifactAuthor::ASSISTANT);
        $this->media($other, ConversationFactory::createOne(['owner' => $other]));

        $library = $this->api($client, 'GET', '/api/web/library');

        self::assertResponseIsSuccessful();
        $byId = array_column($library['items'], null, 'id');
        self::assertCount(3, $library['items']);
        self::assertSame(['artifact', 'html', 'Dashboard', 1, null], [$byId[$artifact->getUuid()->toRfc4122()]['kind'], $byId[$artifact->getUuid()->toRfc4122()]['type'], $byId[$artifact->getUuid()->toRfc4122()]['title'], $byId[$artifact->getUuid()->toRfc4122()]['version'], $byId[$artifact->getUuid()->toRfc4122()]['url']]);
        $listedFile = $byId[$file->getUuid()->toRfc4122()];
        self::assertSame(['media', 'file', 'report.pdf', '/api/web/media/'.$file->getUuid()->toRfc4122()], [$listedFile['kind'], $listedFile['type'], $listedFile['title'], $listedFile['url']]);
        // an image has no name: it is known by what was asked for, on one line
        self::assertSame('a long prompt', $byId[$image->getUuid()->toRfc4122()]['title']);
        self::assertSame(\strlen('<p>x</p>') + 10, $library['storage_used']);
        self::assertSame(500 * 1024 * 1024, $library['storage_limit']);
    }

    public function testDeletingAConversationLeavesWhatItMadeInTheLibrary(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $file = $this->media($user, $conversation);
        $path = self::getContainer()->get(GeneratedMediaStorage::class)->path($file);

        $this->api($client, 'DELETE', '/api/web/conversations/'.$conversation->getUuid()->toRfc4122());

        self::assertResponseStatusCodeSame(204);
        self::assertFileExists($path);
        self::assertCount(1, $this->api($client, 'GET', '/api/web/library')['items']);
    }

    public function testWhatATemporaryConversationMadeIsListedNowhereAndLeavesWithIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $storage = self::getContainer()->get(GeneratedMediaStorage::class);
        $deleted = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $expired = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE conversation SET last_activity_at = :at, updated_at = :at, created_at = :at WHERE id = :id', ['at' => '2020-01-01 00:00:00', 'id' => $expired->getId()]);
        // removed by nothing but the ORM: whatever removes a conversation takes its output along
        $orphaned = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $paths = [$storage->path($this->media($user, $deleted)), $storage->path($this->media($user, $expired)), $storage->path($this->media($user, $orphaned))];
        foreach ([$deleted, $orphaned] as $conversation) {
            self::getContainer()->get(ArtifactWriter::class)->create($user, ArtifactType::DOCUMENT, 'Scratch', '# x', ArtifactAuthor::ASSISTANT, conversation: $conversation);
        }

        self::assertSame([], $this->api($client, 'GET', '/api/web/library')['items']);

        $this->api($client, 'DELETE', '/api/web/conversations/'.$deleted->getUuid()->toRfc4122());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->remove($em->find(Conversation::class, $orphaned->getId()) ?? self::fail('gone already'));
        $em->flush();
        self::getContainer()->get(PurgeTemporaryConversationsHandler::class)(new PurgeTemporaryConversations());

        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertSame(0, (int) self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM artifact'));
        self::assertSame(0, $this->api($client, 'GET', '/api/web/library')['storage_used']);
    }

    public function testTheOwnerDeletesAGeneratedFileAndNobodyElseCan(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $file = $this->media($user, ConversationFactory::createOne(['owner' => $user]));
        $path = self::getContainer()->get(GeneratedMediaStorage::class)->path($file);
        $url = '/api/web/media/'.$file->getUuid()->toRfc4122();

        $client->loginUser(UserFactory::createOne());
        $this->api($client, 'DELETE', $url);
        self::assertResponseStatusCodeSame(403);
        self::assertFileExists($path);

        $client->loginUser($user);
        $this->api($client, 'DELETE', $url);
        self::assertResponseStatusCodeSame(204);
        self::assertFileDoesNotExist($path);
    }
}

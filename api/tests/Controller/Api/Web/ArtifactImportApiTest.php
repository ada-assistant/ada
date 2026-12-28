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
use App\Artifact\UploadedFileStorage;
use App\Entity\Artifact;
use App\Entity\ArtifactPassage;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use App\Repository\ArtifactRepository;
use App\Tests\Attachment\AttachmentFixture;
use App\User\UserAdministration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ArtifactImportApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    /**
     * @param list<UploadedFile>    $files
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function import(array $files, array $fields = []): array
    {
        $this->client->request('POST', '/api/web/artifacts', $fields, ['attachments' => $files], [
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $content = (string) $this->client->getResponse()->getContent();

        return '' === $content ? [] : json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<Artifact>
     */
    private function stored(): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return self::getContainer()->get(ArtifactRepository::class)->findBy([], ['id' => 'ASC']);
    }

    private function path(Artifact $artifact): string
    {
        return self::getContainer()->get(UploadedFileStorage::class)->path($artifact);
    }

    public function testItRequiresAuthentication(): void
    {
        $this->import([AttachmentFixture::upload('notes.md', '# Plan')]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->stored());
    }

    public function testAnImportedDocumentIsAPrivateArtifactWhoseSourceIsTheTextOfItsFile(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $pdf = AttachmentFixture::pdf('The notice period is ninety days');

        $data = $this->import([AttachmentFixture::upload('contract.pdf', $pdf), AttachmentFixture::upload('notes.md', "# Plan\n\nShip it")]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['contract.pdf', 'notes.md'], array_column($data['items'], 'title'));
        self::assertSame(['upload', 'upload'], array_column($data['items'], 'type'));

        [$contract, $notes] = $this->stored();
        self::assertSame(ArtifactType::UPLOAD, $contract->getType());
        self::assertSame(PrivacyLevel::PRIVATE, $contract->getPrivacy());
        self::assertSame('application/pdf', $contract->getFileMime());
        self::assertNull($contract->getProject());
        // the file and the text read from it both take room
        self::assertSame(\strlen($pdf) + \strlen('The notice period is ninety days'), $contract->getByteSize());
        self::assertSame($pdf, file_get_contents($this->path($contract)));
        self::assertStringEndsWith('.pdf', $this->path($contract));
        self::assertSame(1, $notes->getCurrentVersion());

        $shown = $this->api($this->client, 'GET', '/api/web/artifacts/'.$contract->getUuid()->toRfc4122());
        self::assertSame('The notice period is ninety days', $shown['content']);
        self::assertFalse($shown['truncated']);

        $passages = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ArtifactPassage::class)->findAll();
        self::assertCount(2, $passages);
    }

    public function testTheFileComesBackAsItWasSentAsAnInertDownload(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $pdf = AttachmentFixture::pdf('Clause one');
        $this->import([AttachmentFixture::upload('Relevé 2026.pdf', $pdf)]);
        $url = '/api/web/artifacts/'.$this->stored()[0]->getUuid()->toRfc4122().'/file';

        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringStartsWith('attachment; filename=', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString("filename*=utf-8''Relev%C3%A9%202026.pdf", (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame($pdf, file_get_contents($response->getFile()->getPathname()));

        $this->client->loginUser(UserFactory::createOne());
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnArtifactThatWasNotImportedHasNoFile(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $artifact = self::getContainer()->get(ArtifactWriter::class)->create($user, ArtifactType::DOCUMENT, 'Note', '# One', ArtifactAuthor::ASSISTANT);

        $this->client->request('GET', '/api/web/artifacts/'.$artifact->getUuid()->toRfc4122().'/file');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnImportedDocumentIsRenamedAndReclassifiedButNeverRewritten(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $this->import([AttachmentFixture::upload('notes.md', '# Plan')]);
        $url = '/api/web/artifacts/'.$this->stored()[0]->getUuid()->toRfc4122();

        $data = $this->api($this->client, 'PATCH', $url, ['content' => '# Another plan']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('artifact_read_only', $data['code']);

        $data = $this->api($this->client, 'PATCH', $url, ['title' => 'plan.md', 'privacy' => 'public']);
        self::assertResponseIsSuccessful();
        self::assertSame(['plan.md', 'public', '# Plan', 1], [$data['title'], $data['privacy'], $data['content'], $data['current_version']]);
    }

    public function testOneRefusedFileRefusesTheWholeBatch(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->import([AttachmentFixture::upload('notes.md', '# Plan'), AttachmentFixture::upload('photo.png', AttachmentFixture::png())]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('attachments', $data['violations'][0]['propertyPath']);
        self::assertSame([], $this->stored());
    }

    public function testADocumentWithNoTextToReadIsRefused(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $data = $this->import([AttachmentFixture::upload('scan.pdf', AttachmentFixture::pdf(''))]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('scan.pdf', json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertSame([], $this->stored());
    }

    public function testNothingIsSentIsRefused(): void
    {
        $this->client->loginUser(UserFactory::createOne());

        $this->import([]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testADocumentIsImportedIntoAProjectOfTheUserOnly(): void
    {
        $user = UserFactory::createOne();
        $project = ProjectFactory::createOne(['owner' => $user]);
        $foreign = ProjectFactory::createOne(['owner' => UserFactory::createOne()]);
        $this->client->loginUser($user);

        $this->import([AttachmentFixture::upload('notes.md', '# Plan')], ['project_id' => (string) $foreign->getId()]);
        self::assertResponseStatusCodeSame(403);
        $this->import([AttachmentFixture::upload('notes.md', '# Plan')], ['project_id' => '999999']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->stored());

        $this->import([AttachmentFixture::upload('notes.md', '# Plan')], ['project_id' => (string) $project->getId()]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($project->getId(), $this->stored()[0]->getProject()?->getId());

        $data = $this->api($this->client, 'GET', '/api/web/projects/'.$project->getId());
        self::assertSame(['notes.md'], array_column($data['files'], 'title'));
    }

    public function testAnImportThatDoesNotFitInTheStorageSpaceIsRefused(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        // what is left of the space is smaller than the file
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getConnection()->insert('artifact', [
            'uuid' => Uuid::v7()->toBinary(), 'owner_id' => $user->getId(), 'type' => 'document', 'title' => 'Big', 'privacy' => 'private',
            'temporary' => 0, 'current_version' => 0, 'user_edit_pending' => 0, 'file_truncated' => 0, 'byte_size' => 500 * 1024 * 1024 - 2,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);

        $data = $this->import([AttachmentFixture::upload('notes.md', '# Plan')]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('storage space is full', json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->stored());
    }

    public function testDeletingTheArtifactDeletesItsFile(): void
    {
        $this->client->loginUser(UserFactory::createOne());
        $this->import([AttachmentFixture::upload('notes.md', '# Plan')]);
        $artifact = $this->stored()[0];
        $path = $this->path($artifact);
        self::assertFileExists($path);

        $this->api($this->client, 'DELETE', '/api/web/artifacts/'.$artifact->getUuid()->toRfc4122());

        self::assertResponseStatusCodeSame(204);
        self::assertFileDoesNotExist($path);
        self::assertSame([], self::getContainer()->get(EntityManagerInterface::class)->getRepository(ArtifactPassage::class)->findAll());
    }

    public function testDeletingTheAccountDeletesTheFilesOfWhatItImported(): void
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);
        $this->import([AttachmentFixture::upload('notes.md', '# Plan')]);
        $path = $this->path($this->stored()[0]);
        self::assertFileExists($path);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(UserAdministration::class)->delete($em->getRepository(User::class)->find($user->getId()));

        self::assertFileDoesNotExist($path);
    }
}

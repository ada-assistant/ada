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

use App\Api\Resource\MediaResource;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Enum\MediaKind;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Media\GeneratedMediaStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MediaApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private const string PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==';

    private function storedImage(User $owner, bool $withFile = true): GeneratedMedia
    {
        return $this->stored($owner, MediaKind::Image, 'image/png', (string) base64_decode(self::PNG_BASE64), $withFile);
    }

    private function stored(User $owner, MediaKind $kind, string $mime, string $bytes, bool $withFile = true): GeneratedMedia
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $conversation = ConversationFactory::createOne(['owner' => $owner]);

        $media = new GeneratedMedia($owner, $conversation, $kind, $mime, \strlen($bytes), 'a prompt', 'a-model');
        $em->persist($media);
        $em->flush();
        if ($withFile) {
            $container->get(GeneratedMediaStorage::class)->write($media, $bytes);
        }

        return $media;
    }

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();
        $image = $this->storedImage(UserFactory::createOne());

        $client->request('GET', MediaResource::of($image->getUuid()->toRfc4122(), 'image')->url);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheOwnerGetsTheBytesAsAnInertCacheableImage(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $image = $this->storedImage($user);

        $client->request('GET', MediaResource::of($image->getUuid()->toRfc4122(), 'image')->url);

        self::assertResponseIsSuccessful();
        $response = $client->getInternalResponse();
        $file = $client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $file);
        self::assertSame(base64_decode(self::PNG_BASE64), file_get_contents($file->getFile()->getPathname()));
        self::assertSame('image/png', $response->getHeader('Content-Type'));
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->getHeader('Content-Security-Policy'));
        self::assertStringStartsWith('inline', (string) $response->getHeader('Content-Disposition'));
        $cache = (string) $response->getHeader('Cache-Control');
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('immutable', $cache);
        self::assertStringContainsString('max-age=31536000', $cache);
    }

    public function testAVideoIsServedWithItsOwnTypeAndCanBeSeekedInto(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $bytes = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat('x', 100);
        $video = $this->stored($user, MediaKind::Video, 'video/mp4', $bytes);
        $url = MediaResource::of($video->getUuid()->toRfc4122(), 'video')->url;

        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('video/mp4', $client->getInternalResponse()->getHeader('Content-Type'));
        self::assertSame('bytes', $client->getInternalResponse()->getHeader('Accept-Ranges'));

        // a browser seeks with a Range request: it must be answered with a partial content
        $client->request('GET', $url, server: ['HTTP_RANGE' => 'bytes=10-19']);
        self::assertResponseStatusCodeSame(206);
        self::assertSame(substr($bytes, 10, 10), $client->getInternalResponse()->getContent());
        self::assertSame('bytes 10-19/'.\strlen($bytes), $client->getInternalResponse()->getHeader('Content-Range'));
    }

    public function testAnAudioIsServedWithItsOwnType(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $audio = $this->stored($user, MediaKind::Audio, 'audio/mpeg', 'ID3-bytes');

        $client->request('GET', MediaResource::of($audio->getUuid()->toRfc4122(), 'audio')->url);

        self::assertResponseIsSuccessful();
        self::assertSame('audio/mpeg', $client->getInternalResponse()->getHeader('Content-Type'));
    }

    public function testAFileIsAlwaysADownloadAndNeverRendered(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $media = new GeneratedMedia($user, ConversationFactory::createOne(['owner' => $user]), MediaKind::File, 'text/plain', 20, 'page.html', 'file_create', 'page.html');
        $em->persist($media);
        $em->flush();
        self::getContainer()->get(GeneratedMediaStorage::class)->write($media, '<script>alert(1)</script>');

        $client->request('GET', MediaResource::of($media->getUuid()->toRfc4122(), 'file', 'page.html')->url);

        self::assertResponseIsSuccessful();
        $response = $client->getInternalResponse();
        self::assertSame('text/plain; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertStringStartsWith('attachment', (string) $response->getHeader('Content-Disposition'));
        self::assertStringContainsString('page.html', (string) $response->getHeader('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->getHeader('Content-Security-Policy'));
    }

    public function testABinaryFileKeepsItsTypeWithoutACharset(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $media = new GeneratedMedia($user, ConversationFactory::createOne(['owner' => $user]), MediaKind::File, 'application/pdf', 5, 'report', 'a-plugin', 'report.pdf');
        $em->persist($media);
        $em->flush();
        self::getContainer()->get(GeneratedMediaStorage::class)->write($media, '%PDF-');

        $client->request('GET', MediaResource::of($media->getUuid()->toRfc4122(), 'file', 'report.pdf')->url);

        self::assertSame('application/pdf', $client->getInternalResponse()->getHeader('Content-Type'));
        self::assertStringStartsWith('attachment', (string) $client->getInternalResponse()->getHeader('Content-Disposition'));
    }

    public function testAnotherUserIsRefused(): void
    {
        $client = self::createClient();
        $image = $this->storedImage(UserFactory::createOne());
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'GET', MediaResource::of($image->getUuid()->toRfc4122(), 'image')->url);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownImageIsNotFound(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'GET', '/api/web/media/0198a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAMissingFileIsNotFound(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $image = $this->storedImage($user, withFile: false);

        $this->api($client, 'GET', MediaResource::of($image->getUuid()->toRfc4122(), 'image')->url);

        self::assertResponseStatusCodeSame(404);
    }
}

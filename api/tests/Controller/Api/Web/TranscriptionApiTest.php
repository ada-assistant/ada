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

use App\Entity\User;
use App\Entity\UserTokenUsage;
use App\Enum\MediaKind;
use App\Factory\UserFactory;
use App\Media\Transcriber;
use App\Tests\Media\MediaTestHelpers;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TranscriptionApiTest extends WebTestCase
{
    use MediaTestHelpers;

    private string $file;
    private int $calls = 0;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ada_dictation_');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $answer null: the instance has no transcription model
     */
    private function client(?array $answer = ['text' => 'Bonjour'], int $status = 200): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $http = new MockHttpClient(function () use ($answer, $status) {
            ++$this->calls;

            return $this->json($answer, $status);
        });
        self::getContainer()->set(Transcriber::class, new Transcriber(null === $answer ? $this->inertEndpoint(MediaKind::Audio) : $this->endpoint(MediaKind::Audio, $http, quotaCost: 250)));

        return $client;
    }

    /**
     * @param 'wav'|'png'|''|null $kind null: no file at all
     *
     * @return array<string, mixed>
     */
    private function dictate(KernelBrowser $client, ?string $kind, int $padding = 0): array
    {
        $files = [];
        if (null !== $kind) {
            // written here and not passed in: in debug the error body carries the trace, and the bytes of a
            // recording as an argument of a frame are not UTF-8
            file_put_contents($this->file, ('' === $kind ? '' : self::$kind()).str_repeat("\0", $padding));
            $files['audio'] = new UploadedFile($this->file, 'blob', test: true);
        }
        $client->request('POST', '/api/web/transcriptions', files: $files, server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testItRequiresAuthentication(): void
    {
        $client = $this->client();

        $this->dictate($client, 'wav');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(0, $this->calls);
    }

    public function testARecordingBecomesTextAndIsBilledOnce(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $data = $this->dictate($client, 'wav');

        self::assertResponseIsSuccessful();
        self::assertSame(['text' => 'Bonjour'], $data);
        self::assertSame(1, $this->calls);
        $usage = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT source, units, weighted_output_tokens FROM usage_record');
        self::assertCount(1, $usage);
        self::assertSame(['media', 1, 250], [$usage[0]['source'], (int) $usage[0]['units'], (int) $usage[0]['weighted_output_tokens']]);
    }

    public function testAnInstanceWithoutATranscriptionModelSaysSo(): void
    {
        $client = $this->client(null);
        $client->loginUser(UserFactory::createOne());

        $data = $this->dictate($client, 'wav');

        self::assertResponseStatusCodeSame(503);
        self::assertSame('transcription_unavailable', $data['code']);
    }

    public function testASpentQuotaRefusesBeforeThePaidCall(): void
    {
        $client = $this->client();
        $user = UserFactory::createOne(['outputTokenQuota' => 10]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist((new UserTokenUsage($em->getReference(User::class, $user->getId()), (new \DateTimeImmutable('first day of this month'))->format('Y-m')))->setOutputTokens(10));
        $em->flush();
        $client->loginUser($user);

        $data = $this->dictate($client, 'wav');

        self::assertResponseStatusCodeSame(429);
        self::assertSame('quota_exceeded', $data['code']);
        self::assertSame(0, $this->calls);
    }

    public function testAnythingButARecordingIsRefused(): void
    {
        $client = $this->client();
        $client->loginUser(UserFactory::createOne());

        self::assertSame('audio_unsupported', $this->dictate($client, 'png')['code']);
        self::assertResponseStatusCodeSame(415);
        self::assertSame('audio_unsupported', $this->dictate($client, null)['code']);
        self::assertSame('audio_unsupported', $this->dictate($client, '')['code']);
        self::assertSame(0, $this->calls);
    }

    public function testARecordingTooLargeIsRefused(): void
    {
        $client = $this->client();
        $client->loginUser(UserFactory::createOne());

        $data = $this->dictate($client, 'wav', 10 * 1024 * 1024);

        self::assertResponseStatusCodeSame(413);
        self::assertSame('audio_too_large', $data['code']);
        self::assertSame(0, $this->calls);
    }

    public function testAProviderFailureIsNotBilledAndNamesNoDetail(): void
    {
        $client = $this->client(['error' => ['message' => 'upstream said something about https://internal.example']], 500);
        $client->loginUser(UserFactory::createOne());

        $data = $this->dictate($client, 'wav');

        self::assertResponseStatusCodeSame(502);
        self::assertSame('transcription_failed', $data['code']);
        self::assertStringNotContainsString('internal.example', json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM usage_record'));
    }

    public function testDictationsAreRateLimited(): void
    {
        $client = $this->client();
        $client->loginUser(UserFactory::createOne());

        for ($i = 0; $i < 20; ++$i) {
            $this->dictate($client, 'wav');
            self::assertResponseIsSuccessful();
        }
        $this->dictate($client, 'wav');

        self::assertResponseStatusCodeSame(429);
        self::assertSame(20, $this->calls);
    }
}

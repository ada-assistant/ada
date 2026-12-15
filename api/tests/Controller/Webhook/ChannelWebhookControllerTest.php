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

namespace App\Tests\Controller\Webhook;

use App\Channel\InboundKind;
use App\Controller\Webhook\ChannelWebhookController;
use App\Message\ChannelInbound;
use App\Tests\Double\FakeChannel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ChannelWebhookControllerTest extends WebTestCase
{
    protected function setUp(): void
    {
        FakeChannel::reset();
    }

    public function testAVerifiedCallQueuesItsEventsAndIsAcknowledgedAtOnce(): void
    {
        $client = self::createClient();

        $this->call($client, ['id' => 'e1', 'user' => 'u1', 'name' => 'Léa', 'thread' => 'dm-1', 'text' => 'Hello']);

        self::assertResponseIsSuccessful();
        self::assertSame('ok', $client->getResponse()->getContent());
        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertSame(InboundKind::MESSAGE, $queued[0]->event->kind);
        self::assertSame('Hello', $queued[0]->event->text);
        self::assertSame('u1', $queued[0]->event->user->id);
    }

    public function testAClickIsQueuedLikeAnyOtherEvent(): void
    {
        $client = self::createClient();

        $this->call($client, ['id' => 'c1', 'user' => 'u1', 'thread' => 'dm-1', 'action' => 'a:1:y:0123456789abcdef']);

        self::assertResponseIsSuccessful();
        self::assertSame(InboundKind::ACTION, $this->queued()[0]->event->kind);
    }

    public function testACallThatFailsItsVerificationQueuesNothing(): void
    {
        $client = self::createClient();

        $this->call($client, ['id' => 'e1', 'user' => 'u1', 'thread' => 'dm-1', 'text' => 'Hello'], secret: 'wrong');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_signature', $this->code($client));
        self::assertSame([], $this->queued());
    }

    public function testAHandshakeIsAnsweredOnlyToAVerifiedCaller(): void
    {
        $client = self::createClient();

        $client->request('POST', '/webhooks/channels/fake?challenge=abc', server: ['HTTP_X_FAKE_SECRET' => 'wrong']);
        self::assertResponseStatusCodeSame(401);

        $client->request('POST', '/webhooks/channels/fake?challenge=abc', server: ['HTTP_X_FAKE_SECRET' => FakeChannel::SECRET]);
        self::assertResponseIsSuccessful();
        self::assertSame('abc', $client->getResponse()->getContent());
        self::assertSame([], $this->queued());
    }

    public function testAPlatformThatIsNotSetUpAnswersLikeAnUnknownOne(): void
    {
        $client = self::createClient();

        $client->request('POST', '/webhooks/channels/mattermost', content: '{}');
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/webhooks/channels/nothing-here', content: '{}');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnOversizedBodyIsRefusedBeforeAnythingReadsIt(): void
    {
        $client = self::createClient();

        $client->request('POST', '/webhooks/channels/fake', server: ['HTTP_X_FAKE_SECRET' => FakeChannel::SECRET], content: str_repeat('a', ChannelWebhookController::MAX_BODY_BYTES + 1));

        self::assertResponseStatusCodeSame(413);
    }

    public function testABodyThePlatformCannotReadIsABadRequest(): void
    {
        $client = self::createClient();

        $client->request('POST', '/webhooks/channels/fake', server: ['HTTP_X_FAKE_SECRET' => FakeChannel::SECRET, 'CONTENT_TYPE' => 'application/json'], content: '{not json');

        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_body', $this->code($client));
    }

    public function testOnlyPostIsAccepted(): void
    {
        $client = self::createClient();

        $client->request('GET', '/webhooks/channels/fake');

        self::assertResponseStatusCodeSame(405);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function call(KernelBrowser $client, array $payload, string $secret = FakeChannel::SECRET): void
    {
        $client->request('POST', '/webhooks/channels/fake', server: ['HTTP_X_FAKE_SECRET' => $secret, 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    private function code(KernelBrowser $client): string
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code'];
    }

    /**
     * the transport is emptied with the kernel between two requests: read it right after the call.
     *
     * @return list<ChannelInbound>
     */
    private function queued(): array
    {
        return array_map(static fn ($envelope) => $envelope->getMessage(), self::getContainer()->get('messenger.transport.channels')->getSent());
    }
}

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

use App\Factory\UserFactory;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ClientLogApiTest extends WebTestCase
{
    use WebApiTestTrait;

    /**
     * @return array<string, mixed>
     */
    private function entry(string $level = 'error', string $message = 'x is undefined'): array
    {
        return ['level' => $level, 'message' => $message, 'stack' => "TypeError: x\n    at a.js:1", 'route' => 'chat', 'path' => '/chat/abc', 'release' => '1.2.3', 'context' => ['status' => '500'], 'breadcrumbs' => ['route chat', 'POST /api/web/x 500']];
    }

    private function handler(KernelBrowser $client): TestHandler
    {
        $client->disableReboot();
        $logger = self::getContainer()->get('monolog.logger.client');
        \assert($logger instanceof Logger);
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        return $handler;
    }

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => [$this->entry()]]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnErrorIsLoggedOnTheClientChannelWithItsContext(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $handler = $this->handler($client);

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => [$this->entry(), $this->entry('warning', 'slow')]], ['HTTP_USER_AGENT' => 'TestBrowser/1']);

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($handler->hasError('Frontend: x is undefined'));
        self::assertTrue($handler->hasWarning('Frontend: slow'));
        $record = $handler->getRecords()[0];
        self::assertSame('client', $record->channel);
        self::assertSame($user->getId(), $record->context['owner_id']);
        self::assertSame('chat', $record->context['route']);
        self::assertSame('1.2.3', $record->context['release']);
        self::assertSame('TestBrowser/1', $record->context['user_agent']);
        self::assertSame(['status' => '500'], $record->context['client_context']);
        self::assertSame(['route chat', 'POST /api/web/x 500'], $record->context['breadcrumbs']);
    }

    public function testControlCharactersCannotForgeALogLine(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $handler = $this->handler($client);

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => [$this->entry('error', "boom\n[2026-01-01] CRITICAL fake")]]);

        self::assertResponseStatusCodeSame(204);
        self::assertStringNotContainsString("\n", $handler->getRecords()[0]->message);
    }

    public function testAMalformedBatchIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => []]);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => [$this->entry('critical')]]);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => [$this->entry('error', str_repeat('a', 301))]]);
        self::assertResponseStatusCodeSame(422);

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => array_fill(0, 11, $this->entry())]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnOverflowingSessionIsDroppedQuietly(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $handler = $this->handler($client);

        for ($i = 0; $i < 4; ++$i) {
            $this->api($client, 'POST', '/api/web/client-logs', ['entries' => array_fill(0, 10, $this->entry())]);
            self::assertResponseStatusCodeSame(204);
        }

        // 30 entries fit in the window; the fourth batch is accepted by the API but never logged
        self::assertCount(30, $handler->getRecords());
        self::assertTrue($handler->hasRecords(Level::Error));
    }

    public function testItRefusesACrossSiteRequest(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'POST', '/api/web/client-logs', ['entries' => [$this->entry()]], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(403);
    }
}

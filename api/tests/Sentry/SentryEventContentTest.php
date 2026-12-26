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

namespace App\Tests\Sentry;

use Monolog\Handler\HandlerInterface;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Yaml\Yaml;

// what an event carries once the SDK is configured as Ada configures it
final class SentryEventContentTest extends KernelTestCase
{
    /** @var list<Event> */
    private array $events = [];
    private ClientInterface $previousClient;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->previousClient = SentrySdk::getClient();

        $configured = self::getContainer()->get(ClientInterface::class);
        self::assertInstanceOf(ClientInterface::class, $configured);

        $transport = new class($this->events) implements TransportInterface {
            /** @param list<Event> $events */
            public function __construct(private array &$events)
            {
            }

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        SentrySdk::startContext();
        SentrySdk::getGlobalScope()->setClient(
            (new ClientBuilder(clone $configured->getOptions()))->setTransport($transport)->getClient(),
        );
    }

    protected function tearDown(): void
    {
        SentrySdk::endContext();
        SentrySdk::getGlobalScope()->setClient($this->previousClient);

        parent::tearDown();
    }

    // the SDK keeps the integrations of the first kernel of the process, and with them its request stack
    #[RunInSeparateProcess]
    public function testNothingOfTheRequestOrTheUserTravels(): void
    {
        $request = Request::create(
            'https://ada.test/api/web/sso/callback?code=grant&state=nonce&page=2',
            'POST',
            cookies: ['PHPSESSID' => 'abc'],
            server: [
                'REMOTE_ADDR' => '203.0.113.7',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
                'HTTP_X_REAL_IP' => '203.0.113.7',
                'HTTP_AUTHORIZATION' => 'Bearer ada_secret',
                'HTTP_COOKIE' => 'PHPSESSID=abc',
                'CONTENT_TYPE' => 'application/json',
            ],
            content: '{"content":"a private message"}',
        );
        $stack = self::getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);

        SentrySdk::getClient()->captureMessage('boom');

        self::assertCount(1, $this->events);
        $request = $this->events[0]->getRequest();
        self::assertSame('code=[Filtered]&state=[Filtered]&page=2', $request['query_string']);
        self::assertArrayNotHasKey('cookies', $request);
        self::assertArrayNotHasKey('data', $request);
        self::assertArrayNotHasKey('env', $request);
        self::assertNull($this->events[0]->getUser());

        $sent = (string) json_encode($request);
        foreach (['grant', 'nonce', '203.0.113.7', 'ada_secret', 'abc', 'a private message'] as $secret) {
            self::assertStringNotContainsString($secret, $sent);
        }
    }

    public function testALoggedErrorIsOneEventWithOrWithoutAThrowable(): void
    {
        $logger = new Logger('app', $this->handlers());

        $logger->warning('not an event');
        $logger->error('without a throwable', ['task_id' => 1]);

        self::assertCount(1, $this->events);
        self::assertSame('without a throwable', $this->events[0]->getMessage());
        self::assertSame(['task_id' => 1], $this->events[0]->getExtra()['monolog.context']);

        $logger->error('with a throwable', ['exception' => new \RuntimeException('broken'), 'task_id' => 2]);

        self::assertCount(2, $this->events);
        self::assertSame('broken', $this->events[1]->getExceptions()[0]->getValue());
        self::assertSame('with a throwable', $this->events[1]->getExtra()['monolog.message']);
        self::assertSame(['task_id' => 2], $this->events[1]->getExtra()['monolog.context']);
    }

    // built from the arguments of sentry.yaml: no handler of the test environment references the services
    /** @return list<HandlerInterface> */
    private function handlers(): array
    {
        $services = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/sentry.yaml', Yaml::PARSE_CONSTANT)['services'];

        return array_map(static function (string $class) use ($services): HandlerInterface {
            $arguments = [];
            foreach ($services[$class]['arguments'] as $name => $value) {
                $arguments[ltrim($name, '$')] = $value;
            }

            return new $class(...$arguments);
        }, [LogToSentryIssueHandler::class, ExceptionToSentryIssueHandler::class]);
    }
}

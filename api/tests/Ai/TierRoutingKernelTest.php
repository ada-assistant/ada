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

namespace App\Tests\Ai;

use App\Ai\AgentFactory;
use App\Ai\ConversationContext;
use App\Ai\History\ConversationHistoryBuilder;
use App\Ai\History\ToolRounds;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\ConfiguredTiers;
use App\Config\InstanceConfigStore;
use App\Entity\Conversation;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The real agent of the container, down to the HTTP request: the one compiled agent must reach the
 * provider and the model of whichever tier it is called for. The suite otherwise runs on
 * FakeAgentFactory, which would hide a broken wiring.
 */
final class TierRoutingKernelTest extends KernelTestCase
{
    public function testATurnGoesToTheProviderAndTheModelOfItsTier(): void
    {
        self::bootKernel();
        /** @var list<array{url: string, body: array<string, mixed>}> $requests */
        $requests = [];
        self::getContainer()->set('app.ai.http_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['url' => $url, 'body' => json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR)];

            return new MockResponse(json_encode([
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hello there.'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $tiers = self::getContainer()->get(ConfiguredTiers::class);
        // the service is FakeAgentFactory in this suite: the real one, on the real compiled agent
        $factory = new AgentFactory(self::getContainer()->get('ai.agent.'.AgentFactory::AGENT));

        foreach (['fast', 'private'] as $name) {
            $tier = $tiers->get($name);
            self::assertNotNull($tier);
            // the processors read the tier of the conversation
            self::getContainer()->get(ConversationContext::class)->set((new Conversation())->setModel($name));

            $result = $factory->agentFor($tier)->call(new MessageBag(Message::ofUser('Hello')))->getResult();

            self::assertSame('Hello there.', $result->getContent());
            $request = array_pop($requests);
            self::assertSame($tier->model, $request['body']['model']);
            self::assertArrayNotHasKey(RoutingPlatform::TIER_OPTION, $request['body']);
            self::assertSame('system', $request['body']['messages'][0]['role']);
            self::assertNotSame('', trim((string) $request['body']['messages'][0]['content']));
            $hosts[$name] = parse_url($request['url'], \PHP_URL_HOST);
        }

        // two tiers, two providers of config.test.json
        self::assertSame(['fast' => 'api.mistral.ai', 'private' => '127.0.0.1'], $hosts);
    }

    /**
     * The Runner leaves the rounds of a turn in the bag it was given: that is where they are read to
     * be kept, and what the next turn sends back before the answer they led to.
     */
    public function testWhatATurnReadGoesBackToTheModelOnTheNextOne(): void
    {
        self::bootKernel();
        /** @var list<array<string, mixed>> $bodies */
        $bodies = [];
        self::getContainer()->set('app.ai.http_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $body = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $bodies[] = $body;
            $message = 1 === \count($bodies)
                ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'system_datetime', 'arguments' => '{}']]]]
                : ['role' => 'assistant', 'content' => 'It is noon.'];

            return new MockResponse(json_encode([
                'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => 1 === \count($bodies) ? 'tool_calls' : 'stop']],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $tier = self::getContainer()->get(ConfiguredTiers::class)->get('fast');
        self::assertNotNull($tier);
        self::getContainer()->get(ConversationContext::class)->set((new Conversation())->setModel('fast'));
        $agent = (new AgentFactory(self::getContainer()->get('ai.agent.'.AgentFactory::AGENT)))->agentFor($tier);

        $asked = Message::ofUser('What time is it?');
        $transcript = new MessageBag($asked);
        self::assertSame('It is noon.', $agent->call($transcript)->getResult()->getContent());

        $rounds = ToolRounds::fromTranscript($transcript, $asked);
        self::assertCount(1, $rounds);
        self::assertSame('system_datetime', $rounds[0]['calls'][0]['name']);
        self::assertNotSame('', $rounds[0]['results'][0]['content']);

        $stored = ToolRounds::decode(ToolRounds::encode($rounds));
        $agent->call(new MessageBag(Message::ofUser('What time is it?'), ...ToolRounds::toMessages($stored), ...[Message::ofAssistant('It is noon.'), Message::ofUser('And in an hour?')]))->getResult();

        $replayed = $bodies[array_key_last($bodies)]['messages'];
        self::assertSame(['system', 'user', 'assistant', 'tool', 'assistant', 'user'], array_column($replayed, 'role'));
        self::assertSame('call_1', $replayed[2]['tool_calls'][0]['id']);
        self::assertSame('call_1', $replayed[3]['tool_call_id']);
        self::assertSame($rounds[0]['results'][0]['content'], $replayed[3]['content']);
        // the turn that replays them still has its tools and its whole budget
        self::assertSame('auto', $bodies[array_key_last($bodies)]['tool_choice']);

        $builder = self::getContainer()->get(ConversationHistoryBuilder::class);
        self::assertNotNull(new \ReflectionProperty($builder, 'replayPolicy')->getValue($builder), 'the history builder was wired without its replay policy');
    }

    /**
     * The round that re-sends everything the turn has read keeps the block of tools, the head of the
     * prompt a provider caches on, and only forbids calling one. A server that ignores that gets one
     * more round, where the tools are gone, instead of the turn ending on the Runner's own limit.
     */
    public function testATurnOutOfToolCallsKeepsItsToolsAndAModelThatInsistsLosesThem(): void
    {
        self::bootKernel();
        /** @var list<array<string, mixed>> $bodies */
        $bodies = [];
        self::getContainer()->set('app.ai.http_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $body = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $bodies[] = $body;
            $message = isset($body['tools'])
                ? ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_'.\count($bodies), 'type' => 'function', 'function' => ['name' => 'system_datetime', 'arguments' => '{}']]]]
                : ['role' => 'assistant', 'content' => 'Done.'];

            return new MockResponse(json_encode([
                'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => isset($body['tools']) ? 'tool_calls' : 'stop']],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
            ], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $tier = self::getContainer()->get(ConfiguredTiers::class)->get('fast');
        self::assertNotNull($tier);
        self::getContainer()->get(ConversationContext::class)->set((new Conversation())->setModel('fast'));
        $max = (int) self::getContainer()->get(InstanceConfigStore::class)->current()->toEnvVars()['ADA_MAX_TOOL_CALLS'];

        $result = (new AgentFactory(self::getContainer()->get('ai.agent.'.AgentFactory::AGENT)))
            ->agentFor($tier)->call(new MessageBag(Message::ofUser('Hello')))->getResult();

        self::assertSame('Done.', $result->getContent());
        self::assertCount($max + 2, $bodies);
        self::assertSame('auto', $bodies[$max - 1]['tool_choice']);
        self::assertSame('none', $bodies[$max]['tool_choice']);
        self::assertSame($bodies[$max - 1]['tools'], $bodies[$max]['tools']);
        self::assertArrayNotHasKey('tools', $bodies[$max + 1]);
    }
}

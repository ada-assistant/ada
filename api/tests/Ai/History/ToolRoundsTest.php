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

namespace App\Tests\Ai\History;

use App\Ai\History\ToolRounds;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

final class ToolRoundsTest extends TestCase
{
    public function testOnlyWhatTheTurnAddedAfterItsQuestionIsKept(): void
    {
        $earlier = new ToolCall('old', 'web_search', ['query' => 'earlier']);
        $asked = Message::ofUser('And the forecast?');
        $search = new ToolCall('c1', 'web_search', ['query' => 'météo Lyon']);
        $fetch = new ToolCall('c2', 'web_fetch', ['url' => 'https://example.org/a'], 'sig-1');
        $bag = new MessageBag(
            Message::forSystem('prompt'),
            Message::ofUser('First question'),
            Message::ofAssistant(new ToolCallResult([$earlier])),
            Message::ofToolCall($earlier, 'earlier result'),
            Message::ofAssistant('First answer'),
            $asked,
            Message::ofAssistant('Let me look.', new ToolCallResult([$search, $fetch])),
            Message::ofToolCall($fetch, 'the page'),
            Message::ofToolCall($search, '{"results":[]}'),
        );

        self::assertSame([[
            'calls' => [
                ['id' => 'c1', 'name' => 'web_search', 'arguments' => ['query' => 'météo Lyon']],
                ['id' => 'c2', 'name' => 'web_fetch', 'arguments' => ['url' => 'https://example.org/a'], 'signature' => 'sig-1'],
            ],
            'results' => [['id' => 'c2', 'content' => 'the page'], ['id' => 'c1', 'content' => '{"results":[]}']],
        ]], ToolRounds::fromTranscript($bag, $asked));
    }

    // a stopped turn leaves a call without its result, which a provider refuses
    public function testARoundThatDidNotFinishEndsTheList(): void
    {
        $asked = Message::ofUser('Go');
        $first = new ToolCall('c1', 'fs_read', ['path' => 'a']);
        $second = new ToolCall('c2', 'fs_read', ['path' => 'b']);
        $third = new ToolCall('c3', 'fs_read', ['path' => 'c']);
        $bag = new MessageBag(
            $asked,
            Message::ofAssistant(new ToolCallResult([$first])),
            Message::ofToolCall($first, 'A'),
            Message::ofAssistant(new ToolCallResult([$second, $third])),
            Message::ofToolCall($second, 'B'),
        );

        $rounds = ToolRounds::fromTranscript($bag, $asked);

        self::assertCount(1, $rounds);
        self::assertSame('c1', $rounds[0]['calls'][0]['id']);
        self::assertSame([], ToolRounds::fromTranscript(new MessageBag($asked, Message::ofAssistant('No tool.')), $asked));
    }

    public function testStoredRoundsComeBackAsTheSameBytesAndTheSameMessages(): void
    {
        $rounds = [
            ['calls' => [['id' => 'c1', 'name' => 'web_search', 'arguments' => ['query' => 'météo / Lyon', 'limit' => 3]]], 'results' => [['id' => 'c1', 'content' => "ligne 1\nligne 2"]]],
            ['calls' => [['id' => 'c2', 'name' => 'system_datetime', 'arguments' => [], 'signature' => 's']], 'results' => [['id' => 'c2', 'content' => '2026-12-27']]],
        ];

        $stored = ToolRounds::encode($rounds);

        self::assertNotNull($stored);
        self::assertStringContainsString('météo / Lyon', $stored);
        self::assertSame($rounds, ToolRounds::decode($stored));
        self::assertSame($stored, ToolRounds::encode(ToolRounds::decode($stored)));
        self::assertNull(ToolRounds::encode([]));

        $messages = ToolRounds::toMessages($rounds);
        self::assertCount(4, $messages);
        self::assertInstanceOf(AssistantMessage::class, $messages[0]);
        self::assertSame(['query' => 'météo / Lyon', 'limit' => 3], $messages[0]->getToolCalls()[0]->getArguments());
        self::assertInstanceOf(ToolCallMessage::class, $messages[1]);
        self::assertSame("ligne 1\nligne 2", $messages[1]->asText());
        self::assertSame('c1', $messages[1]->getToolCall()->getId());
        self::assertInstanceOf(AssistantMessage::class, $messages[2]);
        self::assertSame('s', $messages[2]->getToolCalls()[0]->getSignature());
        foreach ($messages as $message) {
            self::assertTrue(ToolRounds::isReplayed($message));
        }
        self::assertFalse(ToolRounds::isReplayed(Message::ofAssistant('live')));
    }

    public function testTheSourcesARoundNumberedAreStoredAndReplayedWithIt(): void
    {
        $rounds = [['calls' => [['id' => 'c1', 'name' => 'web_fetch', 'arguments' => []]], 'results' => [['id' => 'c1', 'content' => '{"ref":"[2]"}']]]];
        $sources = [['index' => 2, 'reference' => 'https://a.test/page', 'name' => 'A', 'host' => 'a.test']];

        $stored = ToolRounds::encode($rounds, $sources);

        self::assertSame($rounds, ToolRounds::decode($stored));
        self::assertSame($sources, ToolRounds::decodeSources($stored));
        self::assertSame([], ToolRounds::decodeSources(ToolRounds::encode($rounds)));
        self::assertSame([], ToolRounds::decodeSources(null));
        self::assertSame([], ToolRounds::decodeSources((string) json_encode(['rounds' => $rounds, 'sources' => [['index' => 0, 'reference' => 'x'], ['index' => 1], 'junk']])));

        $bag = new MessageBag(Message::ofUser('Q'), ...ToolRounds::toMessages($rounds, $sources));
        $bag->add(Message::ofAssistant('A [2].'));
        self::assertSame($sources, ToolRounds::replayedSources($bag));
        self::assertSame([], ToolRounds::replayedSources(new MessageBag(Message::ofUser('Q'), ...ToolRounds::toMessages($rounds))));
    }

    public function testAStoredValueThatIsNotWholeRoundsIsReadUpToItsFirstFault(): void
    {
        $whole = ['calls' => [['id' => 'c1', 'name' => 'a', 'arguments' => []]], 'results' => [['id' => 'c1', 'content' => 'ok']]];

        self::assertSame([], ToolRounds::decode(null));
        self::assertSame([], ToolRounds::decode('not json'));
        self::assertSame([], ToolRounds::decode('"a string"'));
        self::assertSame([$whole], ToolRounds::decode((string) json_encode([$whole, ['calls' => [['id' => 'c2', 'name' => 'b', 'arguments' => []]], 'results' => []]])));
        self::assertSame([$whole], ToolRounds::decode((string) json_encode([$whole, ['calls' => [['name' => 'no id']], 'results' => []], $whole])));
        self::assertSame([], ToolRounds::decode((string) json_encode([['calls' => [], 'results' => []]])));
    }
}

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

namespace App\Ai\History;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ToolCall;

/**
 * The tool calls of a turn and what they returned, as a later turn replays them: without them the
 * model only has its own answer left of a page or a file it read one message earlier.
 *
 * The sources those results numbered go with them: a later answer may cite one, and a later tool
 * must not reuse its number.
 *
 * @phpstan-type Round array{calls: list<array{id: string, name: string, arguments: array<string, mixed>, signature?: string}>, results: list<array{id: string, content: string}>}
 * @phpstan-type Source array{index: int, reference: string, name: string, host: string}
 */
final class ToolRounds
{
    // on every message of a replayed round: a budget of the running turn must not count them
    private const string REPLAYED_KEY = 'ada_replayed';
    private const string SOURCES_KEY = 'ada_replayed_sources';

    public static function markReplayed(MessageInterface $message): void
    {
        $message->getMetadata()->add(self::REPLAYED_KEY, true);
    }

    public static function isReplayed(MessageInterface $message): bool
    {
        return true === $message->getMetadata()->get(self::REPLAYED_KEY);
    }

    /**
     * What the turn added after the message it answers. A round whose calls did not all return (a
     * stopped turn) ends the list: a provider refuses a call without its result.
     *
     * @return list<Round>
     */
    public static function fromTranscript(MessageBag $transcript, MessageInterface $asked): array
    {
        $rounds = [];
        $round = null;
        $started = false;

        foreach ($transcript->getMessages() as $message) {
            if (!$started) {
                $started = $message->getId()->equals($asked->getId());

                continue;
            }

            if ($message instanceof AssistantMessage && $message->hasToolCalls()) {
                if (null !== $round && !self::isComplete($round)) {
                    return $rounds;
                }
                if (null !== $round) {
                    $rounds[] = $round;
                }

                $round = ['calls' => array_map(self::call(...), $message->getToolCalls()), 'results' => []];
            } elseif ($message instanceof ToolCallMessage && null !== $round) {
                $round['results'][] = ['id' => $message->getToolCall()->getId(), 'content' => (string) $message->asText()];
            }
        }

        if (null !== $round && self::isComplete($round)) {
            $rounds[] = $round;
        }

        return $rounds;
    }

    /**
     * @param list<Round>  $rounds
     * @param list<Source> $sources
     *
     * @return list<MessageInterface> each round's calls, then their results in the order they came back
     */
    public static function toMessages(array $rounds, array $sources = []): array
    {
        $messages = [];
        foreach ($rounds as $round) {
            $calls = [];
            foreach ($round['calls'] as $call) {
                $calls[$call['id']] = new ToolCall($call['id'], $call['name'], $call['arguments'], $call['signature'] ?? null);
            }

            $messages[] = new AssistantMessage(...array_values($calls));
            foreach ($round['results'] as $result) {
                $messages[] = Message::ofToolCall($calls[$result['id']], $result['content']);
            }
        }

        foreach ($messages as $message) {
            $message->getMetadata()->add(self::REPLAYED_KEY, true);
        }
        if ([] !== $messages && [] !== $sources) {
            $messages[0]->getMetadata()->add(self::SOURCES_KEY, $sources);
        }

        return $messages;
    }

    /**
     * @return list<Source> the numbered sources of every round replayed in this bag
     */
    public static function replayedSources(MessageBag $bag): array
    {
        $sources = [];
        foreach ($bag->getMessages() as $message) {
            $carried = $message->getMetadata()->get(self::SOURCES_KEY);
            if (\is_array($carried)) {
                array_push($sources, ...array_values($carried));
            }
        }

        return $sources;
    }

    /**
     * Reads a stored value back, dropping anything that is not a whole round: a call without its
     * result, or the reverse, makes the provider refuse the whole request.
     *
     * @return list<Round>
     */
    public static function decode(?string $stored): array
    {
        // a bare list is a value stored before the sources went with it
        $document = self::document($stored);
        $decoded = array_is_list($document) ? $document : ($document['rounds'] ?? null);

        $rounds = [];
        foreach (\is_array($decoded) ? $decoded : [] as $round) {
            $calls = [];
            foreach (\is_array($round['calls'] ?? null) ? $round['calls'] : [] as $call) {
                if (!\is_string($call['id'] ?? null) || !\is_string($call['name'] ?? null)) {
                    return $rounds;
                }
                $calls[] = ['id' => $call['id'], 'name' => $call['name'], 'arguments' => \is_array($call['arguments'] ?? null) ? $call['arguments'] : []]
                    + (\is_string($call['signature'] ?? null) ? ['signature' => $call['signature']] : []);
            }

            $results = [];
            foreach (\is_array($round['results'] ?? null) ? $round['results'] : [] as $result) {
                if (!\is_string($result['id'] ?? null) || !\is_string($result['content'] ?? null)) {
                    return $rounds;
                }
                $results[] = ['id' => $result['id'], 'content' => $result['content']];
            }

            $candidate = ['calls' => $calls, 'results' => $results];
            if ([] === $calls || !self::isComplete($candidate)) {
                return $rounds;
            }

            $rounds[] = $candidate;
        }

        return $rounds;
    }

    /**
     * @return list<Source>
     */
    public static function decodeSources(?string $stored): array
    {
        $decoded = self::document($stored)['sources'] ?? null;

        $sources = [];
        foreach (\is_array($decoded) ? $decoded : [] as $source) {
            if (\is_int($source['index'] ?? null) && $source['index'] > 0 && \is_string($source['reference'] ?? null) && '' !== $source['reference']) {
                $sources[] = [
                    'index' => $source['index'],
                    'reference' => $source['reference'],
                    'name' => \is_string($source['name'] ?? null) ? $source['name'] : '',
                    'host' => \is_string($source['host'] ?? null) ? $source['host'] : '',
                ];
            }
        }

        return $sources;
    }

    /**
     * @param list<Round>  $rounds
     * @param list<Source> $sources
     */
    public static function encode(array $rounds, array $sources = []): ?string
    {
        return [] === $rounds ? null : json_encode(['rounds' => $rounds, 'sources' => $sources], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<mixed>
     */
    private static function document(?string $stored): array
    {
        $decoded = null === $stored ? null : json_decode($stored, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{id: string, name: string, arguments: array<string, mixed>, signature?: string}
     */
    private static function call(ToolCall $call): array
    {
        return ['id' => $call->getId(), 'name' => $call->getName(), 'arguments' => $call->getArguments()]
            + (null !== $call->getSignature() ? ['signature' => $call->getSignature()] : []);
    }

    /**
     * @param Round $round
     */
    private static function isComplete(array $round): bool
    {
        $asked = array_column($round['calls'], 'id');
        $answered = array_column($round['results'], 'id');
        sort($asked);
        sort($answered);

        return $asked === $answered;
    }
}

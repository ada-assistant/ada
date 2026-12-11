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

namespace App\Tests\Ai\Streaming;

use App\Ai\Streaming\StepDetailSummarizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StepDetailSummarizerTest extends TestCase
{
    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('cases')]
    public function testSummarize(array $arguments, ?string $expected): void
    {
        self::assertSame($expected, (new StepDetailSummarizer())->summarize($arguments));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string|null}>
     */
    public static function cases(): iterable
    {
        yield 'query is quoted' => [['query' => 'météo à Lyon'], '“météo à Lyon”'];
        yield 'q is quoted' => [['q' => 'ai'], '“ai”'];
        yield 'an image prompt is quoted' => [['prompt' => 'a lighthouse at dusk', 'size' => '1024x1024'], '“a lighthouse at dusk”'];
        yield 'url keeps the host only' => [['url' => 'https://www.example.com/a/b?token=secret'], 'example.com'];
        yield 'plain keys' => [['location' => 'Lyon'], 'Lyon'];
        yield 'date is shown' => [['date' => '2024-10-08'], '2024-10-08'];
        yield 'a device file tool shows its path' => [['path' => 'src/A.php', 'old_string' => 'secret body'], 'src/A.php'];
        yield 'a move shows where it starts' => [['from' => 'a.php', 'to' => 'b.php'], 'a.php'];
        yield 'calendar wins over date' => [['calendar' => 'Perso', 'date' => 'today'], 'Perso'];
        yield 'query wins over url' => [['query' => 'x', 'url' => 'https://a.test'], '“x”'];
        yield 'whitespace is collapsed' => [['query' => "a \n  b"], '“a b”'];
        yield 'long values are cut' => [['title' => str_repeat('a', 200)], str_repeat('a', 79).'…'];
        yield 'unlisted keys are ignored' => [['body' => 'secret', 'headers' => '{}'], null];
        yield 'non strings are ignored' => [['query' => ['x'], 'url' => 12], null];
        yield 'blank is ignored' => [['query' => '  '], null];
        yield 'url without host' => [['url' => 'not a url'], null];
        yield 'nothing' => [[], null];
        yield 'a memory souvenir shows its content' => [['content' => 'Possède une Seat Ateca'], '“Possède une Seat Ateca”'];
        yield 'a memory theme' => [['theme' => 'Voiture'], 'Voiture'];
        yield 'a skill' => [['skill_id' => 'weather'], 'weather'];
        yield 'a delegation shows its task' => [['task' => 'read the feeds'], '“read the feeds”'];
        yield 'a notification shows its subject' => [['subject' => 'Rappel', 'content' => 'x'], 'Rappel'];
        yield 'a file shows its name before its content' => [['filename' => 'a.md', 'content' => 'body'], 'a.md'];
        yield 'a device file shows its path before its content' => [['path' => 'a.php', 'content' => 'body'], 'a.php'];
        yield 'audio shows its text' => [['text' => 'hello'], '“hello”'];
        yield 'a task id' => [['id' => 12], '#12'];
        yield 'a zero id is ignored' => [['id' => 0], null];
        yield 'a shell command' => [['command' => 'composer test', 'cwd' => '.'], '“composer test”'];
        yield 'a glob pattern' => [['pattern' => '**/*.php'], '“**/*.php”'];
        yield 'one path of a list' => [['paths' => ['a.php']], 'a.php'];
        yield 'several paths' => [['paths' => ['a.php', 'b.php', 'c.php']], 'a.php +2'];
        yield 'an issue subject wins over its project' => [['project' => 'ada', 'subject' => 'Fix'], 'Fix'];
        yield 'an issue number' => [['issue_id' => 7, 'hours' => 1.5], '#7'];
        yield 'a news topic' => [['topic' => 'tech'], 'tech'];
    }

    /**
     * @param array<string, mixed>                          $arguments
     * @param list<array{name: string, value: string|null}> $expected
     */
    #[DataProvider('argumentCases')]
    public function testArguments(array $arguments, array $expected): void
    {
        self::assertSame($expected, (new StepDetailSummarizer())->arguments($arguments));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: list<array{name: string, value: string|null}>}>
     */
    public static function argumentCases(): iterable
    {
        yield 'order is kept' => [['content' => 'a', 'query' => 'b'], [['name' => 'content', 'value' => 'a'], ['name' => 'query', 'value' => 'b']]];
        yield 'scalars are written out' => [['limit' => 5, 'ratio' => 1.5, 'active' => true, 'dry' => false], [['name' => 'limit', 'value' => '5'], ['name' => 'ratio', 'value' => '1.5'], ['name' => 'active', 'value' => 'true'], ['name' => 'dry', 'value' => 'false']]];
        yield 'null is left out' => [['a' => null, 'b' => 'x'], [['name' => 'b', 'value' => 'x']]];
        yield 'a list is compact json' => [['paths' => ['a é', 'b/c']], [['name' => 'paths', 'value' => '["a é","b/c"]']]];
        yield 'whitespace is kept' => [['content' => "a\nb"], [['name' => 'content', 'value' => "a\nb"]]];
        yield 'secrets are masked' => [['headers' => '{"Authorization":"x"}', 'api_key' => 'k', 'Password' => 'p', 'url' => 'https://a.test'], [['name' => 'headers', 'value' => null], ['name' => 'api_key', 'value' => null], ['name' => 'Password', 'value' => null], ['name' => 'url', 'value' => 'https://a.test']]];
        yield 'nothing' => [[], []];
    }

    public function testALongArgumentIsCut(): void
    {
        $arguments = (new StepDetailSummarizer())->arguments(['content' => str_repeat('a', 2000)]);

        self::assertSame(str_repeat('a', 499).'…', $arguments[0]['value']);
    }

    public function testAtMostSixteenArgumentsAreKept(): void
    {
        $arguments = (new StepDetailSummarizer())->arguments(array_combine(array_map(static fn (int $i): string => 'k'.$i, range(1, 20)), range(1, 20)));

        self::assertCount(16, $arguments);
        self::assertSame('k16', $arguments[15]['name']);
    }
}

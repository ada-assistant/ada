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

namespace App\Tests\Media;

use App\Media\SpeechText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpeechTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function answers(): iterable
    {
        yield 'plain text' => ['Bonjour, voici la réponse.', 'Bonjour, voici la réponse.'];
        yield 'emphasis' => ['Un **mot** en *italique*, un ~~autre~~ et du `code`.', 'Un mot en italique, un autre et du code.'];
        yield 'a snake_case word keeps its underscores' => ['La clé max_tool_calls vaut 2 * 3 * 4.', 'La clé max_tool_calls vaut 2 * 3 * 4.'];
        yield 'heading, quote and lists' => ["# Titre\n\n> Une citation\n\n- un\n- [x] deux\n1. trois", "Titre\n\nUne citation\n\nun\ndeux\ntrois"];
        yield 'fenced code' => ["Avant.\n\n```php\necho 'x';\n```\n\nAprès.", "Avant.\n\nAprès."];
        yield 'code left open by a cut answer' => ["Avant.\n\n```\necho 'x';", 'Avant.'];
        yield 'a table' => ["Les chiffres :\n\n| A | B |\n|---|---|\n| 1 | 2 |\n\nFin.", "Les chiffres :\n\nFin."];
        yield 'links and addresses' => ['Voir [la doc](https://example.com/a?b=1) ou https://example.org/x. ![Un chat](/api/web/media/1)', 'Voir la doc ou Un chat'];
        yield 'citation marks' => ['Paris est la capitale [1]. Lyon aussi [2, 3].', 'Paris est la capitale . Lyon aussi .'];
        yield 'formulas' => ['On a $$E = mc^2$$ et \(a + b\) puis \[x\].', 'On a et puis .'];
        yield 'a rule and html' => ["Un<br>deux\n\n---\n\ntrois", "Undeux\n\ntrois"];
        yield 'only what a voice cannot say' => ["```\ncode\n```\n\n| a | b |", ''];
    }

    #[DataProvider('answers')]
    public function testOnlyWhatIsSaidIsKept(string $markdown, string $spoken): void
    {
        self::assertSame(['text' => $spoken, 'truncated' => false], SpeechText::of($markdown, 4000));
    }

    public function testALongAnswerIsCutAtTheEndOfASentence(): void
    {
        $result = SpeechText::of('Première phrase. Deuxième phrase un peu plus longue. Troisième phrase qui dépasse.', 60);

        self::assertSame('Première phrase. Deuxième phrase un peu plus longue.', $result['text']);
        self::assertTrue($result['truncated']);
    }

    public function testAnAnswerWithNoSentenceToCutAtIsCutAtAWord(): void
    {
        $result = SpeechText::of('Un. '.str_repeat('mot ', 40), 50);

        self::assertTrue($result['truncated']);
        self::assertStringEndsWith('mot', $result['text']);
        self::assertLessThanOrEqual(50, mb_strlen($result['text']));
    }
}

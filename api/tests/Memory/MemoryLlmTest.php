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

namespace App\Tests\Memory;

use App\Ai\Tier\OneShotLlm;
use App\Memory\Extraction;
use App\Memory\MemoryLlm;
use App\Memory\TranscriptRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Parsing is where a well-behaved model and a chatty one diverge, and whatever comes out is written
 * to the user's memory box verbatim.
 */
final class MemoryLlmTest extends TestCase
{
    private function makeLlm(string $response): MemoryLlm
    {
        /** @var Stub&OneShotLlm $internal */
        $internal = $this->createStub(OneShotLlm::class);
        $internal->method('invoke')->willReturn($response);

        return new MemoryLlm($internal, new TranscriptRenderer());
    }

    /**
     * @param list<\App\Memory\LabelledFact>|null $facts
     *
     * @return list<string>
     */
    private static function contents(?array $facts): array
    {
        self::assertNotNull($facts);

        return array_map(static fn (\App\Memory\LabelledFact $f): string => $f->content, $facts);
    }

    /**
     * @param list<array{0: string, 1: string|null}> $facts topic, fact
     */
    private static function json(array $facts): string
    {
        return json_encode(['facts' => array_map(
            static fn (array $f): array => null === $f[1] ? ['fact' => $f[0]] : ['topic' => $f[0], 'fact' => $f[1]],
            $facts,
        )], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    public function testEachFactCarriesItsSubject(): void
    {
        $facts = $this->makeLlm(self::json([['Famille', 'A une fille'], ['Voiture', 'Possède une Seat Ateca']]))->extractMemories('transcript')?->facts;

        $this->assertEquals([
            new \App\Memory\LabelledFact('A une fille', 'Famille'),
            new \App\Memory\LabelledFact('Possède une Seat Ateca', 'Voiture'),
        ], $facts);
    }

    public function testAcceptsFactsWithoutASubject(): void
    {
        $facts = $this->makeLlm('{"facts": [{"fact": "Works at Acme"}, "Is vegetarian"]}')->extractMemories('transcript')?->facts;

        $this->assertSame(['Works at Acme', 'Is vegetarian'], self::contents($facts));
        $this->assertNull($facts[0]->topic);
    }

    /** models wrap the JSON in a fence or a lead-in, and a bare list is still a list of facts */
    #[DataProvider('wrappedJsonProvider')]
    public function testTheJsonIsFoundWhateverSurroundsIt(string $response): void
    {
        $this->assertSame(['Works at Acme'], self::contents($this->makeLlm($response)->extractMemories('transcript')?->facts));
    }

    /** @return iterable<string, array{string}> */
    public static function wrappedJsonProvider(): iterable
    {
        $json = '{"facts": [{"topic": "Travail", "fact": "Works at Acme"}]}';

        yield 'bare' => [$json];
        yield 'fenced' => ["```json\n{$json}\n```"];
        yield 'lead-in' => ["Here are the facts:\n{$json}"];
        yield 'trailing text' => ["{$json}\nHope this helps!"];
        yield 'bare list' => ['[{"topic": "Travail", "fact": "Works at Acme"}]'];
    }

    /** the request is where the problem of the day goes so that it stays out of the fact: it is never stored */
    public function testTheRequestFieldIsIgnored(): void
    {
        $facts = $this->makeLlm('{"facts": [{"topic": "Famille", "request": "sa fille refuse les ongles", "fact": "A une fille de 4 ans"}], "reason": ""}')->extractMemories('User : ma fille de 4 ans refuse les ongles')?->facts;

        $this->assertEquals([new \App\Memory\LabelledFact('A une fille de 4 ans', 'Famille')], $facts);
    }

    public function testAFactIsOneLineAndItsTopicIsCapped(): void
    {
        $facts = $this->makeLlm(self::json([[str_repeat('x', 300), "Works\n  at   Acme"]]))->extractMemories('transcript')?->facts;

        $this->assertSame(['Works at Acme'], self::contents($facts));
        $this->assertSame(100, mb_strlen((string) $facts[0]->topic));
    }

    public function testAnItemWithoutTextIsSkipped(): void
    {
        $facts = $this->makeLlm('{"facts": [{"topic": "Travail"}, {"fact": "  "}, 42, {"topic": "Famille", "fact": "A une fille"}]}')->extractMemories('transcript')?->facts;

        $this->assertSame(['A une fille'], self::contents($facts));
    }

    /** an answer that is not the JSON asked for is a breakdown: the conversation must come back */
    #[DataProvider('unreadableProvider')]
    public function testAnUnreadableAnswerIsABreakdown(string $response): void
    {
        $this->assertNull($this->makeLlm($response)->extractMemories('transcript'));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableProvider(): iterable
    {
        yield 'prose' => ['Here are the new facts about the user.'];
        yield 'old line format' => ['[Famille] A une fille'];
        yield 'truncated' => ['{"facts": [{"topic": "Travail", "fact": "Works at'];
        yield 'wrong shape' => ['{"souvenirs": "Works at Acme"}'];
        yield 'scalar' => ['"NONE"'];
    }

    /** the facts are the user's data: an unreadable answer is logged by size only */
    public function testAnUnreadableAnswerIsLoggedWithoutItsContent(): void
    {
        /** @var Stub&OneShotLlm $internal */
        $internal = $this->createStub(OneShotLlm::class);
        $internal->method('invoke')->willReturn('Possède une voiture secrète');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Memory extraction returned an answer that is not the expected JSON.',
            $this->callback(static fn (array $context): bool => !str_contains(json_encode($context, \JSON_THROW_ON_ERROR), 'secrète')),
        );

        $this->assertNull((new MemoryLlm($internal, new TranscriptRenderer(), 'fr', $logger))->extractMemories('transcript'));
    }

    /** the model writes a search or a plan as a fact however firmly the prompt forbids it */
    #[DataProvider('transientProvider')]
    public function testAFactThatIsASearchOrAPlanIsDropped(string $line): void
    {
        $this->assertSame([], $this->makeLlm(self::json([['Divers', $line]]))->extractMemories('transcript')?->facts);
    }

    /** @return iterable<string, array{string}> */
    public static function transientProvider(): iterable
    {
        yield 'cherche' => ['Cherche un casier de serveur'];
        yield 'veut acheter' => ['Veut acheter un outil de veille'];
        yield 'compare' => ['Compare les tarifs d\'électricité'];
        yield 'achète' => ['Achète du vin'];
        yield 'english' => ['Looking for a keyboard'];
        yield 'wants to buy' => ['Wants to buy a keyboard'];
    }

    public function testAFactThatOnlyContainsASearchVerbIsKept(): void
    {
        $facts = $this->makeLlm(self::json([['Travail', 'Fait de la recherche en biologie']]))->extractMemories('transcript')?->facts;

        $this->assertSame(['Fait de la recherche en biologie'], self::contents($facts));
    }

    /** a stated project or position is a fact; only a plan to buy is not */
    public function testAStatedProjectOrPositionIsKept(): void
    {
        $facts = $this->makeLlm(self::json([
            ['Informatique', "Veut comprendre l'entraînement de modèles plutôt que rester un simple utilisateur"],
            ['Travail', 'Prévoit de migrer ses projets vers la dernière version de Symfony'],
        ]))->extractMemories('transcript')?->facts;

        $this->assertSame([
            "Veut comprendre l'entraînement de modèles plutôt que rester un simple utilisateur",
            'Prévoit de migrer ses projets vers la dernière version de Symfony',
        ], self::contents($facts));
    }

    /** a small model read the size "90x190" as a nine-year-old */
    public function testANumberTheUserNeverWroteDropsTheFact(): void
    {
        $document = "User : quelle couette pour le lit de ma fille (90x190) ?\nAssistant : une seule couette pour 9 mois";

        $facts = $this->makeLlm(self::json([['Famille', 'A une fille de 9 ans'], ['Famille', 'A une fille']]))->extractMemories($document)?->facts;

        $this->assertSame(['A une fille'], self::contents($facts));
    }

    public function testANumberTheUserWroteIsKeptAsDigitsOrAsAWord(): void
    {
        $document = "User : ma fille a 2 ans\nUser : mon fils a trois ans";

        $facts = $this->makeLlm(self::json([['Famille', 'A une fille de 2 ans'], ['Famille', 'A un fils de 3 ans'], ['Famille', 'A une fille de deux ans']]))->extractMemories($document)?->facts;

        $this->assertSame(['A une fille de 2 ans', 'A un fils de 3 ans', 'A une fille de deux ans'], self::contents($facts));
    }

    /** a pasted list or a second paragraph used to lose every number it carried */
    public function testANumberOnALaterLineOfTheUsersMessageIsStillGrounded(): void
    {
        $document = "User : voici mes enfants :\n- Léa, 7 ans\n- Tom, 4 ans\nAssistant : d'accord, 11 ans à eux deux";

        $facts = $this->makeLlm(self::json([['Famille', 'A une fille de 7 ans'], ['Famille', 'A un fils de 4 ans'], ['Famille', 'Ses enfants ont 11 ans à eux deux']]))->extractMemories($document)?->facts;

        $this->assertSame(['A une fille de 7 ans', 'A un fils de 4 ans'], self::contents($facts));
    }

    /** the assistant's words are never a source for a number about the user */
    public function testANumberOnlyTheAssistantWroteDropsTheFact(): void
    {
        $facts = $this->makeLlm(self::json([['Voiture', 'A une voiture de 12 ans']]))->extractMemories("User : ma voiture\nAssistant : elle a 12 ans")?->facts;

        $this->assertSame([], $facts);
    }

    /** "You have a 2017 Golf, right?" / "Yes": the user vouched for the number */
    public function testANumberTheAssistantStatedAndTheUserConfirmedIsGrounded(): void
    {
        $document = "User : j'ai un souci avec ma voiture\nAssistant : c'est bien la Golf de 2017 ?\nUser : Oui, exactement\nAssistant : alors voyons le frein";

        $facts = $this->makeLlm(self::json([['Voiture', 'Possède une Golf de 2017'], ['Voiture', 'Possède une Golf de 2019']]))->extractMemories($document)?->facts;

        $this->assertSame(['Possède une Golf de 2017'], self::contents($facts));
    }

    public function testANumberTheUserDidNotConfirmWithAShortYesIsNotGrounded(): void
    {
        foreach ([
            "User : ma voiture\nAssistant : c'est la Golf de 2017 ?\nUser : non, une Seat",
            "User : ma voiture\nAssistant : c'est la Golf de 2017 ?\nUser : oui mais elle est rouge et plus vieille",
            "User : ma voiture\nAssistant : c'est la Golf de 2017 ?",
        ] as $document) {
            $this->assertSame([], $this->makeLlm(self::json([['Voiture', 'Possède une Golf de 2017']]))->extractMemories($document)?->facts, $document);
        }
    }

    public function testTheExtractionTellsTheModelWhatWasAlreadyNotedInThisConversation(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('the transcript', null, [], ['Possède une Golf de 2017', 'A une fille']),
            '{"facts": []}',
        );

        self::assertStringStartsWith("ALREADY NOTED during this conversation (do not repeat these):\n- Possède une Golf de 2017\n- A une fille\n\nCONVERSATION", $captured['user']);

        $none = $this->captureCall(static fn (MemoryLlm $llm) => $llm->extractMemories('the transcript'), '{"facts": []}');
        self::assertStringNotContainsString('ALREADY NOTED', $none['user']);
    }

    public function testTheExtractionShowsTheWholeIndexEntryOfEachTheme(): void
    {
        $summary = str_repeat('Les voitures de Chloé, ', 20).'et un projet de passage à l\'électrique';

        $system = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript', null, [['name' => 'Voiture', 'summary' => $summary]]),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringContainsString('passage à l\'électrique', $system);
    }

    /** the filters must leave a trace: a conversation whose facts were all dropped is not "nothing to remember" */
    public function testAFactDroppedByTheFiltersIsReportedWithItsReason(): void
    {
        $extraction = $this->makeLlm(self::json([
            ['Voiture', 'A une voiture de 12 ans'],
            ['Informatique', 'Cherche un casier de serveur'],
            ['Famille', 'A une fille'],
        ]))->extractMemories("User : ma voiture\nAssistant : elle a 12 ans");

        $this->assertNotNull($extraction);
        $this->assertSame(['A une fille'], self::contents($extraction->facts));
        $this->assertFalse($extraction->none);
        $this->assertSame(
            [
                [Extraction::TRANSIENT, 'Cherche un casier de serveur'],
                [Extraction::UNGROUNDED_NUMBER, 'A une voiture de 12 ans'],
            ],
            array_map(static fn (array $d): array => [$d['reason'], $d['fact']->content], $extraction->dropped),
        );
        $this->assertStringContainsString('Cherche un casier', $extraction->raw);
    }

    public function testAWarningIsLoggedWhenEveryFactWasDroppedAndItNeverQuotesThem(): void
    {
        /** @var Stub&OneShotLlm $internal */
        $internal = $this->createStub(OneShotLlm::class);
        $internal->method('invoke')->willReturn(self::json([['Voiture', 'A une voiture de 12 ans, très secret']]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Memory extraction dropped every fact the model returned.',
            $this->callback(static fn (array $context): bool => 1 === $context['ungrounded_number'] && !str_contains(json_encode($context, \JSON_THROW_ON_ERROR), 'secret')),
        );

        $extraction = (new MemoryLlm($internal, new TranscriptRenderer(), 'fr', $logger))->extractMemories('User : ma voiture');

        $this->assertSame([], $extraction?->facts);
    }

    /** the model says why it keeps nothing, so a dry run can answer "is it the prompt or the conversation?" */
    public function testTheReasonForKeepingNothingIsReadAndNormalised(): void
    {
        $extraction = $this->makeLlm('{"facts": [], "reason": "  Échange\nponctuel,   rien de durable. "}')->extractMemories('transcript');

        $this->assertTrue($extraction?->none);
        $this->assertSame('Échange ponctuel, rien de durable.', $extraction->reason);
    }

    public function testTheReasonIsCappedAndAbsentWhenNotAString(): void
    {
        $this->assertSame(300, mb_strlen((string) $this->makeLlm(json_encode(['facts' => [], 'reason' => str_repeat('x', 900)], \JSON_THROW_ON_ERROR))->extractMemories('transcript')?->reason));

        foreach (['{"facts": []}', '{"facts": [], "reason": ""}', '{"facts": [], "reason": 3}'] as $response) {
            $this->assertNull($this->makeLlm($response)->extractMemories('transcript')?->reason);
        }
    }

    /** a reason only explains an empty answer: next to facts it is noise */
    public function testTheReasonIsIgnoredWhenFactsAreListed(): void
    {
        $extraction = $this->makeLlm('{"facts": [{"topic": "Famille", "fact": "A une fille"}], "reason": "autre chose"}')->extractMemories('transcript');

        $this->assertSame(['A une fille'], self::contents($extraction?->facts));
        $this->assertNull($extraction->reason);
        $this->assertFalse($extraction->none);
    }

    public function testAnEmptyListMeansNothing(): void
    {
        $extraction = $this->makeLlm('{"facts": []}')->extractMemories('transcript');

        $this->assertNotNull($extraction);
        $this->assertSame([], $extraction->facts);
        $this->assertSame([], $extraction->dropped);
        $this->assertTrue($extraction->none);
    }

    /**
     * The prompt states the cap, but a model overruns it — and the difference between a model that
     * selects and one that enumerates is the whole point of the memory box.
     */
    public function testTheFactCapIsEnforcedInCodeAndNotOnlyInThePrompt(): void
    {
        $facts = $this->makeLlm(self::json(array_map(static fn (string $letter): array => ['Divers', "Fact {$letter}"], range('a', 'l'))))->extractMemories('transcript')?->facts;

        $this->assertNotNull($facts);
        $this->assertCount(8, $facts);
        $this->assertSame('Fact a', $facts[0]->content);
    }

    /**
     * A breakdown, not "nothing new": the runner advances a conversation's watermark on an empty
     * extraction and must not on null, or a failed night silently marks those conversations as
     * already mined.
     */
    public function testAnEmptyResponseIsABreakdownRatherThanAnEmptyResult(): void
    {
        $this->assertNull($this->makeLlm('')->extractMemories('transcript'));
    }

    /**
     * The prompts are English documentation, but what they produce is read back to the user. Left
     * unsaid, a model follows the language of its instructions and files a French user's memory in
     * English — which the assistant then has to translate on every single turn.
     */
    public function testTheUserLanguageIsForcedIntoTheExtractionPrompt(): void
    {
        // extraction carries its rules in the system message, the two others in the user one
        self::assertStringContainsString('French', $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            self::json([['Travail', 'Travaille chez Acme']]),
        )['system'] ?? '');
    }

    public function testTheUserLanguageIsForcedIntoTheSummaryPrompt(): void
    {
        self::assertStringContainsString('French', $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->foldWorkingSummary(null, []),
            'Résumé',
        )['user']);
    }

    /**
     * The example that made an earlier prompt produce "bought a helmet for his daughter" instead
     * of "cycles with his daughter" lives in this exact spot, in the language the facts come out
     * in. A test asserting on prompt text is ugly, but this is the content that regressed, and
     * nothing else pins it down.
     */
    public function testTheExtractionPromptCarriesTheEventVersusFactExampleInTheUserLanguage(): void
    {
        $system = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringContainsString('Fait du vélo avec sa fille', $system);
        self::assertStringNotContainsString('Cycles with his daughter', $system);
        self::assertStringContainsString('never invent', mb_strtolower($system));
        self::assertStringContainsString('at most 90 words', $system);
        self::assertStringContainsString('where a project stands', $system);
        self::assertStringContainsString('One fact per subject', $system);
        self::assertStringContainsString('{"facts": [], "reason": "..."}', $system);
        self::assertStringContainsString('one short sentence in French', $system);
    }

    /**
     * The model read the topic of each conversation instead of what it reveals, and kept nothing from
     * a Golf 2017, a Symfony project and a daughter of 4. The prompt and its examples carry the
     * correction; this is the content that regressed, and nothing else pins it down.
     */
    public function testTheExtractionPromptAsksForWhatTheConversationRevealsAboutTheUser(): void
    {
        $system = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringContainsString('what the conversation REVEALS about the user, not what they asked', $system);
        self::assertStringContainsString('Possède une Golf de 2017', $system);
        self::assertStringContainsString('Développe une application Symfony', $system);
        self::assertStringContainsString('A une fille de 4 ans', $system);
        self::assertStringContainsString('is never a reason', $system);
        self::assertStringContainsString('never how you know it', $system);
        self::assertStringContainsString('"request": "..."', $system);
        self::assertStringContainsString('Write it BEFORE the fact', $system);
        self::assertStringContainsString('"request": "comment régler le frein à main"', $system);
        self::assertStringContainsString('Explore la faisabilité d\'une application', $system);
        self::assertStringNotContainsString('dont il fait lui-même', $system);
        self::assertStringNotContainsString('Many conversations give none or one', $system);
    }

    /** the owner's locale wins over the installation's, which only stands in when they chose none */
    public function testTheOwnerLocaleDrivesTheLanguageAndTheExamples(): void
    {
        $english = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript', 'en'),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringContainsString('in English', $english);
        self::assertStringContainsString('Cycles with his daughter', $english);
        self::assertStringNotContainsString('Fait du vélo', $english);

        $fallback = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript', null),
            '{"facts": []}',
        )['system'] ?? '';
        self::assertStringContainsString('in French', $fallback);

        self::assertStringContainsString('English', $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->labelFacts(['Has a daughter'], 'en'),
            '1: Family',
        )['system'] ?? '');
        self::assertStringContainsString('WRITE IN English', $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->foldWorkingSummary(null, [], 'en'),
            'Summary',
        )['user']);
    }

    /** eight sentences of sixty words, as JSON, do not fit the 700 tokens the short facts had */
    public function testTheExtractionHasRoomForEightRichFacts(): void
    {
        self::assertSame(2000, $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            '{"facts": []}',
        )['max_tokens']);
    }

    public function testTheExtractionPromptListsTheUsersThemesToReuseTheirNames(): void
    {
        $themes = [
            ['name' => 'Voiture', 'summary' => "Les\nvoitures de Chloé"],
            ['name' => 'Jardin', 'summary' => ''],
        ];

        $system = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript', null, $themes),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringContainsString("- Voiture: Les voitures de Chloé\n- Jardin\n", $system);
        self::assertStringContainsString('use its exact name as the topic', $system);
        self::assertStringContainsString('Never force a fact into a theme it does not fit', $system);
    }

    public function testTheExtractionPromptNamesNoThemeWhenTheUserHasNone(): void
    {
        $system = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringNotContainsString('already has', $system);
    }

    public function testAtMostThirtyThemesAreListed(): void
    {
        $themes = array_map(static fn (int $i): array => ['name' => "Theme{$i}", 'summary' => ''], range(1, 40));

        $system = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript', null, $themes),
            '{"facts": []}',
        )['system'] ?? '';

        self::assertStringContainsString('- Theme30', $system);
        self::assertStringNotContainsString('- Theme31', $system);
    }

    public function testTheExtractionPromptNoLongerCarriesTheExistingMemory(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('the transcript'),
            '{"facts": []}',
        );

        self::assertStringContainsString('the transcript', $captured['user']);
        self::assertStringNotContainsString('EXISTING MEMORY', $captured['user']);
    }

    /** sampling is the operator's (advanced.memory.options), never hard-coded in the prompt code */
    public function testTheExtractionUsesTheConfiguredSampling(): void
    {
        self::assertSame(['temperature' => 0.1], $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            '{"facts": []}',
        )['options']);

        self::assertSame(['temperature' => 0.2, 'top_k' => 20], $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'),
            '{"facts": []}',
            ['temperature' => 0.2, 'top_k' => 20],
        )['options']);
    }

    /**
     * @param callable(MemoryLlm): mixed $call
     * @param array<string, mixed>|null  $options
     *
     * @return array{user: string, system: string|null, options: array<string, mixed>, max_tokens: int|null}
     */
    private function captureCall(callable $call, string $response, ?array $options = null): array
    {
        $captured = ['user' => '', 'system' => null, 'options' => [], 'max_tokens' => null];

        /** @var Stub&OneShotLlm $internal */
        $internal = $this->createStub(OneShotLlm::class);
        $internal->method('invoke')->willReturnCallback(
            static function (string $sent, ?int $maxTokens = null, ?string $system = null, array $options = []) use (&$captured, $response): string {
                $captured = ['user' => $sent, 'system' => $system, 'options' => $options, 'max_tokens' => $maxTokens];

                return $response;
            },
        );

        $call(null === $options
            ? new MemoryLlm($internal, new TranscriptRenderer(), 'fr')
            : new MemoryLlm($internal, new TranscriptRenderer(), 'fr', null, $options));

        return $captured;
    }

    public function testLabellingParsesOneLinePerFactAndToleratesDecoration(): void
    {
        $labels = $this->makeLlm("1: Family\n2. **Work**\n3) \"Health\"\n4: [Car]\nnot a line\n9: Ghost")
            ->labelFacts(['a', 'b', 'c', 'd']);

        $this->assertSame([0 => 'Family', 1 => 'Work', 2 => 'Health', 3 => 'Car'], $labels);
    }

    public function testLabellingKeepsTheFirstAnswerForAFactAndCapsTheNameLength(): void
    {
        $labels = $this->makeLlm("1: First\n1: Second\n2: ".str_repeat('x', 150))->labelFacts(['a', 'b']);

        $this->assertSame('First', $labels[0]);
        $this->assertSame(100, mb_strlen($labels[1]));
    }

    public function testLabellingAnEmptyResponseIsABreakdown(): void
    {
        $this->assertNull($this->makeLlm('')->labelFacts(['a']));
    }

    /** a closed list of the user's own themes made the model force every fact into the nearest one */
    public function testLabellingOffersFixedHintsAndNeverTheUsersThemes(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->labelFacts(['Has a daughter', 'Uses Symfony']),
            '1: Famille',
        );

        self::assertStringContainsString("1. Has a daughter\n2. Uses Symfony", $captured['user']);
        self::assertStringNotContainsString('TOPICS', $captured['user']);
        self::assertStringContainsString('Famille', $captured['system'] ?? '');
        self::assertStringContainsString('French', $captured['system'] ?? '');
    }

    public function testIntegrationReadsDropsAndMerges(): void
    {
        $answer = '```json'."\n".'{"ops": [{"drop": "n2", "same_as": [12, "n1"]}, {"merge": [13, "N3", 13, "x"], "text": " Possède   une Golf. "}, {"keep": "n1"}, "junk"]}'."\n".'```';

        $plan = $this->makeLlm($answer)->integrateTheme('Voiture', [12 => '(2026-01) a', 13 => '(2026-02) b'], ['n1' => 'c', 'n2' => 'd', 'n3' => 'e']);

        self::assertSame([
            ['op' => 'drop', 'target' => 'n2', 'same_as' => [12, 'n1']],
            ['op' => 'merge', 'from' => [13, 'n3'], 'text' => 'Possède une Golf.'],
        ], $plan);
    }

    public function testIntegrationDiscardsWhatIsNotAnOperation(): void
    {
        $answer = json_encode(['ops' => [
            ['drop' => 'n1'],
            ['drop' => 'n1', 'same_as' => []],
            ['drop' => 'zzz', 'same_as' => [1]],
            ['merge' => [1], 'text' => 'Alone'],
            ['merge' => [1, 2], 'text' => ''],
            ['merge' => [1, 2], 'text' => str_repeat('x', 601)],
            ['merge' => [1, 2]],
        ]], \JSON_THROW_ON_ERROR);

        self::assertSame([], $this->makeLlm($answer)->integrateTheme('Voiture', [1 => 'a', 2 => 'b'], []));
    }

    #[DataProvider('unreadableProvider')]
    public function testIntegrationAnUnreadableAnswerIsABreakdown(string $response): void
    {
        self::assertNull($this->makeLlm($response)->integrateTheme('Voiture', [1 => 'x'], ['n1' => 'a']));
    }

    public function testIntegrationPromptShowsTheIdsTheNewFactsAndTheOwnersLanguage(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->integrateTheme('Voiture', [12 => '(2026-01) Possède une Seat'], ['n1' => 'Roule en Tesla'], 'fr'),
            '{"ops": []}',
        );

        self::assertStringContainsString('THEME: Voiture', $captured['user']);
        self::assertStringContainsString('[12] (2026-01) Possède une Seat', $captured['user']);
        self::assertStringContainsString('NEW FACTS:', $captured['user']);
        self::assertStringContainsString('[n1] Roule en Tesla', $captured['user']);
        self::assertStringContainsString('in French', $captured['system'] ?? '');
        self::assertStringContainsString('When in doubt, change', $captured['system'] ?? '');
    }

    public function testIntegrationOfAThemeWithNothingNewHasNoNewFactsSection(): void
    {
        $captured = $this->captureCall(static fn (MemoryLlm $llm) => $llm->integrateTheme('Voiture', [1 => 'a', 2 => 'b'], []), '{"ops": []}');

        self::assertStringNotContainsString('NEW FACTS', $captured['user']);
    }

    public function testThemeAssignmentParsesOneThemePerFact(): void
    {
        $assigned = $this->makeLlm('{"assignments": [{"n": 1, "theme": "Voiture"}, {"n": 2, "theme": " **Jardin** "}, {"n": 2, "theme": "Autre"}, {"n": 7, "theme": "X"}, {"n": 3}]}')
            ->assignThemes(['a', 'b', 'c'], [['name' => 'Voiture', 'summary' => '']]);

        $this->assertSame([0 => 'Voiture', 1 => 'Jardin'], $assigned);
    }

    #[DataProvider('unreadableProvider')]
    public function testThemeAssignmentAnUnreadableAnswerIsABreakdown(string $response): void
    {
        $this->assertNull($this->makeLlm($response)->assignThemes(['a'], []));
    }

    public function testThemeAssignmentPromptListsTheThemesAndAsksInTheUserLanguage(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->assignThemes(['Cultive des tomates'], [['name' => 'Voiture', 'summary' => 'Les voitures']], 'en'),
            '{"assignments": []}',
        );

        self::assertStringContainsString('- Voiture: Les voitures', $captured['user']);
        self::assertStringContainsString('1. Cultive des tomates', $captured['user']);
        self::assertStringContainsString('in English', $captured['system'] ?? '');
    }

    public function testSubjectsParseOneLinePerFactWithNoneAsNull(): void
    {
        $subjects = $this->makeLlm("1: Seat Ateca\n2: NONE\n3) \"Lightroom\"\n4: none.\nnot a line\n9: Ghost")
            ->subjectsOf(['a', 'b', 'c', 'd', 'e']);

        $this->assertSame([0 => 'Seat Ateca', 1 => null, 2 => 'Lightroom', 3 => null], $subjects);
        $this->assertArrayNotHasKey(4, $subjects);
    }

    public function testSubjectsAnEmptyResponseIsABreakdown(): void
    {
        $this->assertNull($this->makeLlm('')->subjectsOf(['a']));
    }

    public function testSubjectsPromptNumbersTheFactsAndAsksForNone(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->subjectsOf(['Possède une Seat Ateca', 'A une fille']),
            "1: Seat Ateca\n2: NONE",
        );

        self::assertStringContainsString("1. Possède une Seat Ateca\n2. A une fille", $captured['user']);
        self::assertStringContainsString('NONE', $captured['system'] ?? '');
    }

    public function testSubjectsPromptListsTheSubjectsAlreadyKnown(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->subjectsOf(['Possède une VW Golf'], ['Volkswagen Golf', 'Seat Ateca']),
            '1: Volkswagen Golf',
        );

        self::assertStringContainsString("KNOWN SUBJECTS:\n- Volkswagen Golf\n- Seat Ateca\n\nFACTS:\n1. Possède une VW Golf", $captured['user']);
        self::assertStringContainsString('exact spelling', $captured['system'] ?? '');

        $without = $this->captureCall(static fn (MemoryLlm $llm) => $llm->subjectsOf(['a']), '1: NONE');
        self::assertStringNotContainsString('KNOWN SUBJECTS', $without['user']);
    }

    public function testTheIndexIsCollapsedToOneLineAndCappedAndTheSynthesisKeepsItsParagraphs(): void
    {
        $written = $this->makeLlm(json_encode(['index' => "Line one.\n\nLine two.", 'synthesis' => "First   paragraph.\n \n\n\nSecond\tparagraph."], \JSON_THROW_ON_ERROR))->writeTheme('Work', ['a', 'b']);

        $this->assertSame(['index' => 'Line one. Line two.', 'synthesis' => "First paragraph.\n\nSecond paragraph."], $written);

        $long = $this->makeLlm(json_encode(['index' => str_repeat('word ', 200), 'synthesis' => 'Fine.'], \JSON_THROW_ON_ERROR))->writeTheme('Work', ['a', 'b']);
        $this->assertLessThanOrEqual(501, mb_strlen((string) $long['index']));
        $this->assertStringEndsWith('…', (string) $long['index']);
    }

    public function testAMissingSynthesisIsEmptyButTheIndexIsStillUsable(): void
    {
        $this->assertSame(['index' => 'Index.', 'synthesis' => ''], $this->makeLlm('{"index": "Index."}')->writeTheme('Work', ['a', 'b']));
    }

    #[DataProvider('unreadableProvider')]
    public function testWritingAnUnreadableAnswerIsABreakdown(string $response): void
    {
        $this->assertNull($this->makeLlm($response)->writeTheme('Work', ['a', 'b']));
    }

    public function testWritingAnEmptyResponseOrAnEmptyIndexIsABreakdown(): void
    {
        $this->assertNull($this->makeLlm('')->writeTheme('Work', ['a', 'b']));
        $this->assertNull($this->makeLlm('{"index": "  ", "synthesis": "Page."}')->writeTheme('Work', ['a', 'b']));
    }

    /**
     * The index is the entry of the theme, not a condensed list of its facts: a theme of seventeen
     * facts had the seventeen facts for a summary. The prompt pins "what it covers", the length, "no
     * number" (a 4B counted three daughters out of three ages) and how the user is named.
     */
    public function testThePromptAsksForAOneLineIndexEntryNamingTheUserAndAPageOfProse(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->writeTheme('Work', ['(2026-01) Uses Symfony', '(2026-03) Uses Messenger'], 'fr', 'Chloé', 1500),
            '{"index": "Résumé", "synthesis": "Page."}',
        );

        self::assertStringContainsString('TOPIC: Work', $captured['user']);
        self::assertStringContainsString("- (2026-01) Uses Symfony\n- (2026-03) Uses Messenger", $captured['user']);
        $system = $captured['system'] ?? '';
        self::assertStringContainsString('in French', $system);
        self::assertStringContainsString('at most 40 words in total', $system);
        self::assertStringContainsString('Name the user as "Chloé"', $system);
        self::assertStringContainsString('never compute, convert or', $system);
        self::assertStringContainsString('one to', $system);
        self::assertStringContainsString('three paragraphs of plain prose', $system);
        self::assertStringContainsString('"synthesis"', $system);
        self::assertSame(1000, $captured['max_tokens']);
    }

    public function testThePromptLeavesTheUserUnnamedWithoutAFirstName(): void
    {
        foreach ([null, '  '] as $firstName) {
            $system = $this->captureCall(
                static fn (MemoryLlm $llm) => $llm->writeTheme('Work', ['Uses Symfony', 'Uses Messenger'], 'en', $firstName),
                '{"index": "Summary", "synthesis": "Page."}',
            )['system'] ?? '';

            self::assertStringContainsString('Do not name the user', $system);
            self::assertStringNotContainsString('Name the user as', $system);
            self::assertStringContainsString('in English', $system);
        }
    }

    public function testTheReflectionReadsAddsCorrectionsAndPatterns(): void
    {
        $answer = '```json'."\n".json_encode(['ops' => [
            ['add' => '  Court le   dimanche ', 'from' => 'C2'],
            ['correct' => '12', 'text' => 'Possède une Seat', 'from' => 'c1'],
            ['pattern' => 'Semble aimer rouler', 'from' => [12, '15', 15, 'x', 18]],
            ['add' => 'No source'],
            ['correct' => 'nope', 'text' => 'x', 'from' => 'c1'],
            'junk',
        ]], \JSON_THROW_ON_ERROR)."\n".'```';

        $plan = $this->makeLlm($answer)->dream(['c1' => 'a', 'c2' => 'b'], [12 => 'Voiture — x']);

        self::assertSame([
            ['op' => 'add', 'text' => 'Court le dimanche', 'from' => 'c2'],
            ['op' => 'correct', 'id' => 12, 'text' => 'Possède une Seat', 'from' => 'c1'],
            ['op' => 'pattern', 'text' => 'Semble aimer rouler', 'ids' => [12, 15, 18]],
        ], $plan);
    }

    #[DataProvider('unreadableProvider')]
    public function testAnUnreadableReflectionIsABreakdown(string $response): void
    {
        self::assertNull($this->makeLlm($response)->dream(['c1' => 'a'], []));
    }

    public function testNothingToProposeIsAValidReflection(): void
    {
        self::assertSame([], $this->makeLlm('{"ops": []}')->dream(['c1' => 'a'], []));
    }

    public function testTheReflectionPromptShowsTheFactsTheConversationsAndWhatIsAskedOfTheModel(): void
    {
        $captured = $this->captureCall(
            static fn (MemoryLlm $llm) => $llm->dream(['c1' => 'User : je roule en Seat', 'c2' => 'User : encore la Seat'], [12 => 'Voiture — (2026-01) Possède une Golf'], 'fr'),
            '{"ops": []}',
        );

        self::assertStringContainsString('[12] Voiture — (2026-01) Possède une Golf', $captured['user']);
        self::assertStringContainsString("=== c1 ===\nUser : je roule en Seat", $captured['user']);
        self::assertStringContainsString("=== c2 ===\nUser : encore la Seat", $captured['user']);
        $system = $captured['system'] ?? '';
        self::assertStringContainsString('in French', $system);
        self::assertStringContainsString('"correct"', $system);
        self::assertStringContainsString('at least three', $system);
        self::assertStringContainsString('When in doubt, leave it out', $system);
        self::assertStringContainsString('Est passé de X à Y', $system);
    }

    public function testTheExtractionAlsoWritesWhatChangedAsAChange(): void
    {
        $system = $this->captureCall(static fn (MemoryLlm $llm) => $llm->extractMemories('transcript'), '{"facts": []}')['system'] ?? '';

        self::assertStringContainsString('write it as a change', $system);
    }
}

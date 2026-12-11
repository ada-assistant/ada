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

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\ConversationType;
use App\Enum\PrivacyLevel;
use App\Memory\BulletList;
use App\Memory\MemoryPin;
use App\Memory\UserMemoryProvider;
use App\Privacy\PrivacyPolicy;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * A plain unit test, so no entity here is ever persisted — MemoryTheme rows get a synthetic id via
 * reflection (theme()) purely so UserMemoryProvider::themedBlock() can group facts back into
 * per-theme blocks the same way a real, id-bearing row would.
 *
 * Every test here runs on a PRIVATE default tier (the widest possible readableLevels()), so
 * nothing is filtered by privacy — these tests pin the pre-privacy rendering contract byte for
 * byte. Privacy filtering itself is tested in MemoryPrivacyTest.
 */
final class UserMemoryProviderTest extends TestCase
{
    private static int $themeIdSeq = 0;

    public function testSouvenirsAreLoadedForAScheduledTaskConversation(): void
    {
        // scheduled runs have no conversation history and cannot ask the user anything, so the
        // owner's saved memory must still reach them the same way it reaches a regular chat turn
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setType(ConversationType::SCHEDULED)->setOwner($owner));

        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('getUser');

        $provider = $this->provider($security, $context, $this->souvenirs($owner, ['User lives in Grenoble, France.']), $this->noThemes(), $this->noFacts());
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('User lives in Grenoble, France.', $result[0]->getContent());
    }

    public function testFallsBackToTheSecurityUserWhenNoConversationIsSet(): void
    {
        $owner = new User();

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($owner);

        $provider = $this->provider($security, new ConversationContext(), $this->souvenirs($owner, ['Prefers metric units.']), $this->noThemes(), $this->noFacts());
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('Prefers metric units.', $result[0]->getContent());
    }

    public function testReturnsNothingWhenNoUserCanBeResolved(): void
    {
        $memoryRepository = $this->createMock(MemoryRepository::class);
        $memoryRepository->expects(self::never())->method('findByOwner');

        $themeRepository = $this->createMock(MemoryThemeRepository::class);
        $themeRepository->expects(self::never())->method('findByOwner');

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null);

        $provider = $this->provider($security, new ConversationContext(), $memoryRepository, $themeRepository, $this->noFacts());

        self::assertSame([], $provider->load(new Input('gpt', new MessageBag())));
    }

    public function testIncludesTheConversationSummaryAlongsideSouvenirs(): void
    {
        $owner = new User();

        $conversation = (new Conversation())->setOwner($owner)->setSummary('Discussed the Q3 roadmap.');
        $context = new ConversationContext();
        $context->set($conversation);

        $provider = $this->provider($this->createStub(Security::class), $context, $this->souvenirs($owner, []), $this->noThemes(), $this->noFacts());
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('Discussed the Q3 roadmap.', $result[0]->getContent());
    }

    public function testTheSouvenirCountCapIsPushedDownToTheQuery(): void
    {
        $owner = new User();

        $memoryRepository = $this->createMock(MemoryRepository::class);
        $memoryRepository->expects(self::once())->method('findByOwner')->with($owner, self::allLevels(), 3, null)->willReturn([]);
        $memoryRepository->method('countByOwner')->willReturn(0);

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $provider = $this->provider($this->createStub(Security::class), $context, $memoryRepository, $this->noThemes(), $this->noFacts(), maxSouvenirs: 3);
        $provider->load(new Input('gpt', new MessageBag()));
    }

    /**
     * The section sits in the system message, ahead of everything else, so a souvenir saved
     * mid-conversation would invalidate the whole cached prompt prefix on the next turn.
     */
    public function testAConversationOnlySeesTheSouvenirsThatExistedWhenItWasCreated(): void
    {
        $owner = new User();
        $createdAt = new \DateTimeImmutable('2026-07-29 14:00:00');

        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'createdAt'))->setValue($conversation, $createdAt);

        $memoryRepository = $this->createMock(MemoryRepository::class);
        $memoryRepository->expects(self::once())->method('findByOwner')->with($owner, self::allLevels(), 40, $createdAt)->willReturn([]);
        $memoryRepository->expects(self::once())->method('countByOwner')->with($owner, self::allLevels(), $createdAt)->willReturn(0);

        $context = new ConversationContext();
        $context->set($conversation);

        $provider = $this->provider($this->createStub(Security::class), $context, $memoryRepository, $this->noThemes(), $this->noFacts());
        $provider->load(new Input('gpt', new MessageBag()));
    }

    /**
     * The same freeze applied to themes, and the reason the switch to themed rendering is
     * transparent per conversation: one opened before the first consolidation sees no theme at all
     * and keeps the flat block it has always had.
     */
    public function testAThemeIsInvisibleToAConversationThatPredatesIt(): void
    {
        $owner = new User();
        $createdAt = new \DateTimeImmutable('2026-07-29 14:00:00');

        $conversation = (new Conversation())->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'createdAt'))->setValue($conversation, $createdAt);

        $themeRepository = $this->createMock(MemoryThemeRepository::class);
        $themeRepository->expects(self::once())->method('findByOwner')->with($owner, $createdAt)->willReturn([]);

        $context = new ConversationContext();
        $context->set($conversation);

        $provider = $this->provider($this->createStub(Security::class), $context, $this->souvenirs($owner, []), $themeRepository, $this->noFacts());
        $provider->load(new Input('gpt', new MessageBag()));
    }

    public function testAScheduledChannelIsNeverFrozen(): void
    {
        // it re-runs against the same long-lived conversation with no history to preserve, so
        // freezing would pin it to whatever was known the day the channel was created
        $owner = new User();

        $conversation = (new Conversation())->setType(ConversationType::SCHEDULED)->setOwner($owner);
        (new \ReflectionProperty(Conversation::class, 'createdAt'))->setValue($conversation, new \DateTimeImmutable('2026-01-01'));

        $memoryRepository = $this->createMock(MemoryRepository::class);
        $memoryRepository->expects(self::once())->method('findByOwner')->with($owner, self::allLevels(), 40, null)->willReturn([]);
        $memoryRepository->expects(self::once())->method('countByOwner')->with($owner, self::allLevels(), null)->willReturn(0);

        $themeRepository = $this->createMock(MemoryThemeRepository::class);
        $themeRepository->expects(self::once())->method('findByOwner')->with($owner, null)->willReturn([]);

        $context = new ConversationContext();
        $context->set($conversation);

        $provider = $this->provider($this->createStub(Security::class), $context, $memoryRepository, $themeRepository, $this->noFacts());
        $provider->load(new Input('gpt', new MessageBag()));
    }

    public function testSouvenirsAreRenderedOldestFirstSoANewOneAppends(): void
    {
        $owner = new User();
        // the repository hands them back newest first, which is what makes the caps keep the
        // most recent ones
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $provider = $this->provider(
            $this->createStub(Security::class),
            $context,
            $this->souvenirs($owner, ['Newest.', 'Middle.', 'Oldest.']),
            $this->noThemes(),
            $this->noFacts(),
        );
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString("- Oldest.\n- Middle.\n- Newest.", $result[0]->getContent());
    }

    /**
     * Migration contract: a user the consolidation has not reached yet — or a conversation older
     * than its first run — must get the exact block it got before themes existed, byte for byte,
     * as long as everything fits the inline budget.
     */
    public function testWithNoThemeTheBlockIsByteIdenticalToTheFlatList(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $provider = $this->provider($this->createStub(Security::class), $context, $this->souvenirs($owner, ['Newest.', 'Oldest.']), $this->noThemes(), $this->noFacts());
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertSame("## What Ada knows about the user\n- Oldest.\n- Newest.", $result[0]->getContent());
    }

    public function testFlatBlockPointsToMemoryReadWhenMoreSouvenirsExistThanFitInline(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        // maxSouvenirs caps the query itself at 1, well below the 3 that actually exist
        $memoryRepository = $this->createStub(MemoryRepository::class);
        $memoryRepository->method('findByOwner')->willReturn([(new Memory())->setOwner($owner)->setContent('Newest.')]);
        $memoryRepository->method('countByOwner')->willReturn(3);

        $provider = $this->provider($this->createStub(Security::class), $context, $memoryRepository, $this->noThemes(), $this->noFacts(), maxSouvenirs: 1);
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('More in memory — call `memory_read` to see everything.', $result[0]->getContent());
    }

    public function testFlatBlockSaysNothingFitsWhenEvenTheNewestSouvenirIsTooLarge(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $provider = $this->provider(
            $this->createStub(Security::class),
            $context,
            $this->souvenirs($owner, [str_repeat('x', 1_000)]),
            $this->noThemes(),
            $this->noFacts(),
            maxChars: 50,
        );
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('Nothing fits inline yet — call `memory_read` to see everything.', $result[0]->getContent());
        self::assertStringNotContainsString('xxxx', $result[0]->getContent());
    }

    public function testThemeSummariesAreRenderedInRepositoryOrderWithoutTheFactsOrTheInbox(): void
    {
        $owner = new User();
        $themes = [
            $this->theme($owner, 'Work', "- Works at Acme since 2019\n- Uses Symfony 6.4"),
            $this->theme($owner, 'Food preferences', '- Is vegetarian'),
        ];

        $provider = $this->provider(
            $this->createStub(Security::class),
            $this->contextFor($owner),
            $this->souvenirs($owner, ['Bought a bike last week.']),
            $this->themes($themes),
            $this->factsFor($themes),
        );

        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        $date = $themes[0]->getContentUpdatedAt()?->format('Y-m-d');
        self::assertSame(
            "## What Ada knows about the user\n"
            ."### Work (updated {$date})\nAbout Work.\n\n"
            ."### Food preferences (updated {$date})\nAbout Food preferences.",
            $result[0]->getContent(),
        );
        // the facts stay behind the summary: memory_read is how the model reaches them
        self::assertStringNotContainsString('Works at Acme since 2019', $result[0]->getContent());
        // the raw inbox is never rendered inline any more — only reachable through memory_read
        self::assertStringNotContainsString('Recently noted', $result[0]->getContent());
        self::assertStringNotContainsString('Bought a bike', $result[0]->getContent());
    }

    /**
     * break, not continue: what is rendered stays a *prefix* of the full block, so adding a theme
     * never moves the ones already there — the whole point of ordering themes by age. What does not
     * fit is never silently dropped either: it is named, so the model knows to ask for it.
     */
    /** the block is an index: a long summary is cut on a fact boundary, the rest is behind memory_read */
    public function testALongSummaryIsInlinedAsAGistCutOnAFactBoundary(): void
    {
        $owner = new User();
        $theme = $this->theme($owner, 'Voiture', '- a');
        $theme->writeSummaries('Possède une Volkswagen Golf de 2017; A une Seat Ateca; A un problème d\'humidité et de ventilation dans sa Golf; Fait réviser chez Midas.', null);
        $themes = [$theme];

        $provider = $this->provider(
            $this->createStub(Security::class),
            $this->contextFor($owner),
            $this->souvenirs($owner, []),
            $this->themes($themes),
            $this->factsFor($themes),
            inlineSummaryChars: 60,
        );

        $content = $provider->load(new Input('gpt', new MessageBag()))[0]->getContent();

        self::assertStringEndsWith("\nPossède une Volkswagen Golf de 2017; A une Seat Ateca…", $content);
        self::assertStringNotContainsString('Midas', $content);
    }

    public function testAThemeOverTheBudgetIsListedByNameInsteadOfBeingRendered(): void
    {
        $owner = new User();
        $themes = [
            $this->theme($owner, 'Work', '- Works at Acme', 'Works at Acme.'),
            $this->theme($owner, 'Verbose', '- x', str_repeat('x', 5_000)),
            $this->theme($owner, 'Food', '- Is vegetarian', 'Is vegetarian.'),
        ];

        $provider = $this->provider(
            $this->createStub(Security::class),
            $this->contextFor($owner),
            $this->souvenirs($owner, []),
            $this->themes($themes),
            $this->factsFor($themes),
            maxChars: 200,
        );

        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('Works at Acme', $result[0]->getContent());
        self::assertStringNotContainsString('xxxx', $result[0]->getContent());
        self::assertStringNotContainsString('vegetarian', $result[0]->getContent());
        self::assertStringContainsString('Other themes: Verbose, Food. Call `memory_read` with a name to load one.', $result[0]->getContent());
    }

    /**
     * The degenerate case: not even the oldest (and therefore first-rendered) theme fits. Nothing
     * personalises this turn without a memory_read round-trip, which is worth a warning log.
     */
    public function testNoThemeFittingAtAllStillListsThemAllByName(): void
    {
        $owner = new User();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('No memory theme summary fits the inline budget.', self::anything());

        $themes = [$this->theme($owner, 'Work', '- a', str_repeat('a', 5_000))];

        $provider = $this->provider(
            $this->createStub(Security::class),
            $this->contextFor($owner),
            $this->souvenirs($owner, []),
            $this->themes($themes),
            $this->factsFor($themes),
            maxChars: 50,
            logger: $logger,
        );

        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertSame(
            "## What Ada knows about the user\nOther themes: Work. Call `memory_read` with a name to load one.",
            $result[0]->getContent(),
        );
    }

    public function testAVerboseSouvenirCannotBlowTheCharacterBudget(): void
    {
        // MemoryWriteTool allows 10 KB per souvenir, so the count cap alone bounds nothing
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $provider = $this->provider(
            $this->createStub(Security::class),
            $context,
            $this->souvenirs($owner, ['Lives in Grenoble.', str_repeat('x', 5_000), 'Prefers metric units.']),
            $this->noThemes(),
            $this->noFacts(),
            maxChars: 200,
        );
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertStringContainsString('Lives in Grenoble.', $result[0]->getContent());
        // stops at the oversized entry rather than skipping past it: order is significance order
        self::assertStringNotContainsString('xxxx', $result[0]->getContent());
        self::assertStringNotContainsString('Prefers metric units.', $result[0]->getContent());
        // 1 of the 3 rendered — the rest is reachable, not lost
        self::assertStringContainsString('More in memory — call `memory_read` to see everything.', $result[0]->getContent());
    }

    public function testTheConversationSummaryIsTruncated(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner)->setSummary(str_repeat('y', 5_000)));

        $provider = $this->provider($this->createStub(Security::class), $context, $this->souvenirs($owner, []), $this->noThemes(), $this->noFacts());
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertLessThan(2_100, mb_strlen($result[0]->getContent()));
    }

    /**
     * A tier with inline_memory: false never reads a fact for the section — not even to count
     * them: the block has to be the same bytes whatever the store holds, or a self-hosted backend
     * re-prefills every conversation the morning after the nightly consolidation.
     */
    public function testATierWithoutInlineMemoryRendersTheStaticBlockAndReadsNothing(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $memoryRepository = $this->createMock(MemoryRepository::class);
        $memoryRepository->expects(self::never())->method('findByOwner');
        $memoryRepository->expects(self::never())->method('countByOwner');
        $themeRepository = $this->createMock(MemoryThemeRepository::class);
        $themeRepository->expects(self::never())->method('findByOwner');
        $factRepository = $this->createMock(MemoryFactRepository::class);
        $factRepository->expects(self::never())->method('findByOwner');

        $provider = $this->provider($this->createStub(Security::class), $context, $memoryRepository, $themeRepository, $factRepository, inlineMemory: false);
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertCount(1, $result);
        self::assertSame(UserMemoryProvider::STATIC_BLOCK, $result[0]->getContent());
    }

    public function testTheStaticBlockStillCarriesTheConversationSummary(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner)->setSummary('We talked about bikes.'));

        $provider = $this->provider($this->createStub(Security::class), $context, $this->souvenirs($owner, ['Likes bikes']), $this->noThemes(), $this->noFacts(), inlineMemory: false);
        $result = $provider->load(new Input('gpt', new MessageBag()));

        self::assertSame(UserMemoryProvider::STATIC_BLOCK."\n\n## Summary of the current conversation\nWe talked about bikes.", $result[0]->getContent());
    }

    /**
     * The tier that decides is the one actually reading this turn: a delegated sub-task on a
     * tier that does not inline memory gets the static block even when the parent conversation's
     * tier would have rendered the facts.
     */
    public function testTheSubagentTierDecidesInsideADelegation(): void
    {
        $owner = new User();

        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        $scope = new SubagentScope();
        $scope->enter(new Tier('sub', 'Sub', '', 'p', 'm', [], 1.0, false, privacy: PrivacyLevel::PRIVATE, inlineMemory: false));

        try {
            $provider = $this->provider($this->createStub(Security::class), $context, $this->souvenirs($owner, ['Likes bikes']), $this->noThemes(), $this->noFacts(), scope: $scope);
            $result = $provider->load(new Input('gpt', new MessageBag()));
        } finally {
            $scope->leave();
        }

        self::assertSame(UserMemoryProvider::STATIC_BLOCK, $result[0]->getContent());
    }

    /**
     * @return non-empty-list<PrivacyLevel>
     */
    private static function allLevels(): array
    {
        return [PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE];
    }

    private function provider(
        Security $security,
        ConversationContext $context,
        MemoryRepository $memoryRepository,
        MemoryThemeRepository $themeRepository,
        MemoryFactRepository $factRepository,
        int $maxSouvenirs = 40,
        int $maxChars = 600,
        ?LoggerInterface $logger = null,
        bool $inlineMemory = true,
        ?SubagentScope $scope = null,
        int $inlineSummaryChars = 0,
    ): UserMemoryProvider {
        // a PRIVATE default tier: readableLevels() = [PUBLIC, PRIVATE], i.e. no filtering at all —
        // these tests pin the pre-privacy rendering contract, not the privacy filter itself (see
        // MemoryPrivacyTest for that)
        $configuredTiers = new ConfiguredTiers([
            'default' => [
                'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
                'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
                'privacy' => 'private', 'inline_memory' => $inlineMemory, 'vision' => false,
            ],
        ]);
        $scope ??= new SubagentScope();
        $privacyPolicy = new PrivacyPolicy($context, $scope, $configuredTiers);

        return new UserMemoryProvider(
            $security,
            $context,
            $privacyPolicy,
            new MemoryPin(),
            new ActiveTierResolver($context, $scope, $configuredTiers),
            $memoryRepository,
            $themeRepository,
            $factRepository,
            $maxSouvenirs,
            $maxChars,
            $inlineSummaryChars,
            $logger,
        );
    }

    /**
     * @param list<string> $contents
     */
    private function souvenirs(User $owner, array $contents): MemoryRepository
    {
        $memories = array_map(static fn (string $c): Memory => (new Memory())->setOwner($owner)->setContent($c), $contents);

        $repository = $this->createStub(MemoryRepository::class);
        $repository->method('findByOwner')->willReturn($memories);
        $repository->method('countByOwner')->willReturn(\count($contents));

        return $repository;
    }

    private function noThemes(): MemoryThemeRepository
    {
        return $this->themes([]);
    }

    private function noFacts(): MemoryFactRepository
    {
        $repository = $this->createStub(MemoryFactRepository::class);
        $repository->method('findByOwner')->willReturn([]);

        return $repository;
    }

    /**
     * @param list<MemoryTheme> $themes
     */
    private function themes(array $themes): MemoryThemeRepository
    {
        $repository = $this->createStub(MemoryThemeRepository::class);
        $repository->method('findByOwner')->willReturn($themes);

        return $repository;
    }

    /**
     * The flattened, theme-then-fact-ordered list a real MemoryFactRepository::findByOwner() query
     * would return — built from the same theme list the stub MemoryThemeRepository above was given,
     * so the two stay consistent within one test.
     *
     * @param list<MemoryTheme> $themes
     */
    private function factsFor(array $themes): MemoryFactRepository
    {
        $facts = [];
        foreach ($themes as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $facts[] = $fact;
            }
        }

        $repository = $this->createStub(MemoryFactRepository::class);
        $repository->method('findByOwner')->willReturn($facts);

        return $repository;
    }

    /** synthetic id via reflection: themedBlock() groups facts by theme id, and an unpersisted
     *  entity's id is null for every instance — without this every theme in a multi-theme test
     *  would collapse into a single group */
    private function theme(User $owner, string $name, string $content, ?string $summary = null): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($owner)->setName($name);
        (new \ReflectionProperty(MemoryTheme::class, 'id'))->setValue($theme, ++self::$themeIdSeq);

        foreach (BulletList::split($content) as $line) {
            $theme->addFact((new MemoryFact())->setContent($line));
        }

        $summary ??= "About {$name}.";
        $theme->factsChanged();
        $theme->writeSummaries($summary, $summary);

        return $theme;
    }

    private function contextFor(User $owner): ConversationContext
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner($owner));

        return $context;
    }
}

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

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Memory\MemoryLlm;
use App\Memory\ThemeSynthesizer;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ThemeSynthesizerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $user;
    /** @var array<int, EntityManager> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->user = UserFactory::createOne();
    }

    /**
     * @param list<array{index: string, synthesis: string}|null>|array{index: string, synthesis: string}|null $answers what the model writes, one answer per call (a single answer serves every call)
     * @param list<list<string>>                                                                              $asked   the facts the model was shown, call by call
     */
    private function synthesizer(?array $answers, array &$asked = [], int $maxChars = 1500): ThemeSynthesizer
    {
        $calls = 0;
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('writeTheme')->willReturnCallback(static function (string $name, array $facts) use ($answers, &$asked, &$calls): ?array {
            $asked[] = $facts;
            $answer = null !== $answers && array_is_list($answers) ? ($answers[$calls] ?? null) : $answers;
            ++$calls;

            return $answer;
        });

        return new ThemeSynthesizer(self::getContainer()->get(MemoryThemeRepository::class), $llm, $this->em, $maxChars);
    }

    /**
     * @param list<array{string, PrivacyLevel, string|null}> $facts content, level, the day it was said
     */
    private function theme(array $facts, string $name = 'Voiture'): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em->getReference(User::class, $this->user->getId()))->setName($name);

        foreach ($facts as [$content, $level, $day]) {
            $theme->addFact((new MemoryFact())->setContent($content)->setPrivacy($level)->setObservedAt(null === $day ? null : new \DateTimeImmutable($day)));
        }

        $theme->factsChanged();
        $this->em->persist($theme);
        $this->em->flush();

        return $theme;
    }

    private function reload(string $name = 'Voiture'): MemoryTheme
    {
        $this->em->clear();

        return self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($this->user, $name) ?? throw new \LogicException('No such theme.');
    }

    public function testTheIndexAndThePageAreWrittenFromTheFactsOldestFirstWithTheirMonth(): void
    {
        $this->theme([
            ['Roule en Seat Ateca depuis 2021', PrivacyLevel::PRIVATE, '2026-03-02'],
            ['Possède une Golf de 2017', PrivacyLevel::PRIVATE, '2026-01-10'],
            ['A un garage', PrivacyLevel::PRIVATE, null],
        ]);
        $asked = [];

        $written = $this->synthesizer(['index' => 'Les voitures.', 'synthesis' => "Roule en Seat Ateca depuis 2021.\n\nAvait une Golf de 2017."], $asked)->synthesize($this->user, null);

        self::assertSame(1, $written);
        self::assertCount(1, $asked);
        self::assertStringStartsWith('(2026-01) Possède une Golf de 2017', $asked[0][0]);
        self::assertSame('(2026-03) Roule en Seat Ateca depuis 2021', $asked[0][1]);
        $theme = $this->reload();
        self::assertSame('Les voitures.', $theme->getSummary());
        self::assertSame("Roule en Seat Ateca depuis 2021.\n\nAvait une Golf de 2017.", $theme->getSynthesis());
        self::assertFalse($theme->isSummaryStale());
        self::assertFalse($theme->isSynthesisStale());
        self::assertNotNull($theme->getSynthesisUpdatedAt());
    }

    public function testAnInferredFactIsMarkedSoTheNoteHedgesIt(): void
    {
        $theme = $this->theme([['Court le dimanche', PrivacyLevel::PRIVATE, null], ['Semble sportif', PrivacyLevel::PRIVATE, null]]);
        $theme->getFacts()->last()->setDerived(true);
        $this->em->flush();
        $asked = [];

        $this->synthesizer(['index' => 'Sport.', 'synthesis' => 'Court.'], $asked)->synthesize($this->user, null);

        self::assertSame('(inferred) Semble sportif', $asked[0][1]);
        self::assertSame('Court le dimanche', $asked[0][0]);
    }

    public function testThePublicPairIsWrittenFromThePublicFactsAlone(): void
    {
        $this->theme([
            ['Possède une Golf de 2017', PrivacyLevel::PUBLIC, null],
            ['Possède une Seat Ateca', PrivacyLevel::PUBLIC, null],
            ['A une dette sur sa voiture', PrivacyLevel::PRIVATE, null],
        ]);
        $asked = [];

        $this->synthesizer([
            ['index' => 'Private index.', 'synthesis' => 'Private page: Golf, Seat, dette.'],
            ['index' => 'Public index.', 'synthesis' => 'Public page: Golf, Seat.'],
        ], $asked)->synthesize($this->user, null);

        self::assertCount(2, $asked);
        self::assertStringNotContainsString('dette', implode("\n", $asked[1]));
        $theme = $this->reload();
        self::assertSame('Private page: Golf, Seat, dette.', $theme->synthesisFor(PrivacyLevel::PRIVATE));
        self::assertSame('Public page: Golf, Seat.', $theme->synthesisFor(PrivacyLevel::PUBLIC));
        self::assertSame('Public index.', $theme->getPublicSummary());
    }

    public function testATitleWithNoPrivateFactHasTheSamePageForBothLevelsAndCostsOneCall(): void
    {
        $this->theme([['Possède une Golf de 2017', PrivacyLevel::PUBLIC, null], ['Possède une Seat Ateca', PrivacyLevel::PUBLIC, null]]);
        $asked = [];

        $this->synthesizer(['index' => 'Index.', 'synthesis' => 'Page.'], $asked)->synthesize($this->user, null);

        self::assertCount(1, $asked);
        $theme = $this->reload();
        self::assertSame('Page.', $theme->synthesisFor(PrivacyLevel::PRIVATE));
        self::assertSame('Page.', $theme->synthesisFor(PrivacyLevel::PUBLIC));
    }

    public function testAFailedPublicPairLeavesTheWholeThemeStale(): void
    {
        $this->theme([
            ['Possède une Golf de 2017', PrivacyLevel::PUBLIC, null],
            ['Possède une Seat Ateca', PrivacyLevel::PUBLIC, null],
            ['A une dette sur sa voiture', PrivacyLevel::PRIVATE, null],
        ]);

        $written = $this->synthesizer([['index' => 'Private index.', 'synthesis' => 'Private page.'], null])->synthesize($this->user, null);

        self::assertSame(0, $written);
        $theme = $this->reload();
        self::assertTrue($theme->isSummaryStale());
        self::assertTrue($theme->isSynthesisStale());
        self::assertNull($theme->getSynthesis());
        self::assertNull($theme->getSummary());
    }

    public function testABreakdownWritesNothing(): void
    {
        $this->theme([['Possède une Golf', PrivacyLevel::PRIVATE, null], ['Possède une Seat', PrivacyLevel::PRIVATE, null]]);

        self::assertSame(0, $this->synthesizer(null)->synthesize($this->user, null));
        self::assertTrue($this->reload()->isSynthesisStale());
    }

    public function testAPageWithANumberTheFactsDoNotHoldIsRefusedWhileTheIndexIsWritten(): void
    {
        $this->theme([['Possède une Golf de 2017', PrivacyLevel::PRIVATE, null], ['Possède une Seat Ateca', PrivacyLevel::PRIVATE, null]]);

        self::assertSame(1, $this->synthesizer(['index' => 'Les voitures.', 'synthesis' => 'Possède une Golf de 2015 et une Seat.'])->synthesize($this->user, null));

        $theme = $this->reload();
        self::assertSame('Les voitures.', $theme->getSummary());
        self::assertFalse($theme->isSummaryStale());
        // retried, and never served meanwhile
        self::assertTrue($theme->isSynthesisStale());
        self::assertNull($theme->synthesisFor(PrivacyLevel::PRIVATE));
        self::assertNull($theme->getSynthesis());
    }

    public function testANumberWrittenAsAWordIsTheNumberTheFactHolds(): void
    {
        $this->theme([['A deux enfants', PrivacyLevel::PRIVATE, null], ['Habite à Nantes', PrivacyLevel::PRIVATE, null]]);

        $this->synthesizer(['index' => 'La famille.', 'synthesis' => 'A 2 enfants et habite à Nantes.'])->synthesize($this->user, null);

        self::assertSame('A 2 enfants et habite à Nantes.', $this->reload()->getSynthesis());
    }

    public function testAPageLongerThanTheLimitIsRefusedAndAnEmptyOneToo(): void
    {
        $this->theme([['Possède une Golf', PrivacyLevel::PRIVATE, null], ['Possède une Seat', PrivacyLevel::PRIVATE, null]]);

        $this->synthesizer(['index' => 'Index.', 'synthesis' => str_repeat('Golf. ', 50)], maxChars: 100)->synthesize($this->user, null);
        self::assertTrue($this->reload()->isSynthesisStale());

        $this->synthesizer(['index' => 'Index.', 'synthesis' => ''])->synthesize($this->user, null);
        self::assertTrue($this->reload()->isSynthesisStale());
    }

    public function testALoneFactIsItsOwnIndexAndNeedsNoModel(): void
    {
        $this->theme([['Vit dans un appartement.', PrivacyLevel::PRIVATE, null]]);
        $asked = [];

        self::assertSame(1, $this->synthesizer(null, $asked)->synthesize($this->user, null));

        self::assertSame([], $asked);
        $theme = $this->reload();
        self::assertSame('Vit dans un appartement.', $theme->getSummary());
        self::assertNull($theme->getSynthesis());
        self::assertFalse($theme->isSynthesisStale());
    }

    public function testTheCatchAllIsNeverWrittenAndAFreshThemeIsLeftAlone(): void
    {
        $this->theme([['Possède une Golf', PrivacyLevel::PRIVATE, null], ['Possède une Seat', PrivacyLevel::PRIVATE, null]], 'Other')->setCatchAll(true);
        $this->em->flush();
        $fresh = $this->theme([['Possède un NAS', PrivacyLevel::PRIVATE, null], ['Possède un Thermomix', PrivacyLevel::PRIVATE, null]], 'Cuisine');
        $fresh->writeSummaries('Index.', null)->writeSynthesis('Page.', null);
        $this->em->flush();
        $asked = [];

        self::assertSame(0, $this->synthesizer(['index' => 'x', 'synthesis' => 'y'], $asked)->synthesize($this->user, null));
        self::assertSame([], $asked);
    }

    public function testAtMostTheGivenNumberOfThemesIsWritten(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->theme([['Possède une Golf', PrivacyLevel::PRIVATE, null], ['Possède une Seat', PrivacyLevel::PRIVATE, null]], $name);
        }

        self::assertSame(2, $this->synthesizer(['index' => 'Index.', 'synthesis' => 'Page.'])->synthesize($this->user, 2));
    }

    public function testChangingAFactDropsThePublicPageAtOnceAndNothingStaleIsServed(): void
    {
        $theme = $this->theme([['Possède une Golf', PrivacyLevel::PUBLIC, null], ['Possède une Seat', PrivacyLevel::PUBLIC, null]]);
        $theme->writeSummaries('Index.', 'Public index.')->writeSynthesis('Page.', 'Public page.');
        $this->em->flush();
        self::assertSame('Public page.', $theme->synthesisFor(PrivacyLevel::PUBLIC));

        $theme->factsChanged(false);

        self::assertNull($theme->getPublicSynthesis());
        self::assertNull($theme->synthesisFor(PrivacyLevel::PUBLIC));
        // the private page describes facts that may just have changed: not served either until rewritten
        self::assertNull($theme->synthesisFor(PrivacyLevel::PRIVATE));
        self::assertTrue($theme->isSynthesisStale());
    }

    public function testOneThemeCanBeWrittenOnItsOwn(): void
    {
        $theme = $this->theme([['Possède une Golf', PrivacyLevel::PRIVATE, null], ['Possède une Seat', PrivacyLevel::PRIVATE, null]]);
        $synthesizer = $this->synthesizer(['index' => 'Index.', 'synthesis' => 'Page.']);

        self::assertTrue($synthesizer->synthesizeTheme($theme));
        self::assertSame('Page.', $this->reload()->getSynthesis());
        // fresh now: nothing to do
        self::assertFalse($synthesizer->synthesizeTheme($this->reload()));
    }

    public function testAFactMadePrivateWhileTheModelWritesIsNotPublished(): void
    {
        $theme = $this->theme([['Possède une Golf', PrivacyLevel::PUBLIC, null], ['Possède une Seat', PrivacyLevel::PUBLIC, null]]);
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('writeTheme')->willReturnCallback(function () use ($theme): array {
            $this->makePrivateElsewhere($this->anotherRequest($theme));

            return ['index' => 'Golf et Seat.', 'synthesis' => 'Golf et Seat.'];
        });

        (new ThemeSynthesizer(self::getContainer()->get(MemoryThemeRepository::class), $llm, $this->em))->synthesizeTheme($theme);

        $this->assertNothingPublicIsServed();
    }

    public function testARequestThatReadTheThemeBeforeItWasWrittenStillDropsWhatIsPublic(): void
    {
        $theme = $this->theme([['Possède une Golf', PrivacyLevel::PUBLIC, null], ['Possède une Seat', PrivacyLevel::PUBLIC, null]]);
        $request = $this->anotherRequest($theme);

        $this->synthesizer(['index' => 'Golf et Seat.', 'synthesis' => 'Golf et Seat.'])->synthesizeTheme($theme);
        $this->makePrivateElsewhere($request);

        $this->assertNothingPublicIsServed();
    }

    public function testAPageOfEarlierFactsStaysUnservedWhenTheNextOneIsRefused(): void
    {
        $theme = $this->theme([['Possède une Golf', PrivacyLevel::PUBLIC, null], ['Possède une Seat', PrivacyLevel::PUBLIC, null]]);
        $request = $this->anotherRequest($theme);
        $this->synthesizer(['index' => 'Golf et Seat.', 'synthesis' => 'Golf et Seat.'])->synthesizeTheme($theme);
        $this->makePrivateElsewhere($request);

        // a number none of the facts holds: the page is refused, the index entry is written
        $this->synthesizer(['index' => 'Voitures.', 'synthesis' => 'Depuis 1999.'])->synthesizeTheme($this->reload());

        $written = $this->reload();
        self::assertFalse($written->isSummaryStale());
        self::assertTrue($written->isSynthesisStale());
        self::assertNull($written->synthesisFor(PrivacyLevel::PRIVATE));
        self::assertNull($written->synthesisFor(PrivacyLevel::PUBLIC));
    }

    /** a second unit of work holding the theme as it is now, like a request running beside the worker */
    private function anotherRequest(MemoryTheme $written): MemoryTheme
    {
        $manager = new EntityManager($this->em->getConnection(), $this->em->getConfiguration());
        // find() and not the repository, which is a service bound to the main entity manager
        $theme = $manager->find(MemoryTheme::class, $written->getId()) ?? throw new \LogicException('No such theme.');
        self::assertNotSame($written, $theme);
        $theme->getFacts()->toArray();
        $this->requests[spl_object_id($theme)] = $manager;

        return $theme;
    }

    private function makePrivateElsewhere(MemoryTheme $theme): void
    {
        $theme->getFacts()->first()->setPrivacy(PrivacyLevel::PRIVATE);
        $theme->factsChanged(false);
        $this->requests[spl_object_id($theme)]->flush();
    }

    private function assertNothingPublicIsServed(): void
    {
        $theme = $this->reload();

        self::assertNull($theme->summaryFor(PrivacyLevel::PUBLIC));
        self::assertNull($theme->getPublicSummary());
        self::assertNull($theme->synthesisFor(PrivacyLevel::PUBLIC));
        self::assertNull($theme->synthesisFor(PrivacyLevel::PRIVATE));
        self::assertTrue($theme->needsWriting());
    }
}

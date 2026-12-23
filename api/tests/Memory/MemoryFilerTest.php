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

use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\ArchiveReason;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Memory\CatchAllThemeFactory;
use App\Memory\FactArchiver;
use App\Memory\MemoryFiler;
use App\Memory\MemoryLlm;
use App\Memory\SubjectSplitter;
use App\Memory\ThemeIntegrator;
use App\Memory\ThemeSynthesizer;
use App\Repository\MemoryFactArchiveRepository;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The filing rules, against a real database and a scripted model: what the model proposes is only
 * ever a suggestion, and PHP decides the themes, the deletions and the privacy.
 */
#[ResetDatabase]
final class MemoryFilerTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param array<int, string>|null         $labels   what the model answers for the facts that come without a topic
     * @param array<string, string|null>|null $subjects what it answers when asked what a fact is about, by fact content
     *                                                  (absent: a garbled line; null: the call broke down)
     */
    private function filer(?array $labels, int $minFacts = 2, int $maxThemes = 30, ?MemoryLlm $llm = null, ?array $subjects = null, ?SubjectSplitter $splitter = null): MemoryFiler
    {
        if (null === $llm) {
            /** @var Stub&MemoryLlm $llm */
            $llm = $this->createStub(MemoryLlm::class);
            $llm->method('labelFacts')->willReturn($labels);
            $llm->method('subjectsOf')->willReturnCallback(static function (array $facts) use ($subjects): ?array {
                if (null === $subjects) {
                    return null;
                }

                $answers = [];
                foreach ($facts as $i => $content) {
                    if (\array_key_exists($content, $subjects)) {
                        $answers[$i] = $subjects[$content];
                    }
                }

                return $answers;
            });
            $llm->method('writeTheme')->willReturnCallback(static fn (string $name, array $facts, ?string $locale = null, ?string $firstName = null): array => [
                'index' => 'Summary of '.$name.' ('.\count($facts).') for '.($firstName ?? 'nobody').' in '.($locale ?? 'default'),
                'synthesis' => 'Synthesis of '.$name,
            ]);
        }

        $archiver = new FactArchiver($this->em);

        return new MemoryFiler(
            self::getContainer()->get(MemoryRepository::class),
            self::getContainer()->get(MemoryThemeRepository::class),
            self::getContainer()->get(MemoryFactRepository::class),
            $llm,
            $this->em,
            $archiver,
            new CatchAllThemeFactory(self::getContainer()->get(MemoryThemeRepository::class), $this->em, self::getContainer()->get(TranslatorInterface::class)),
            new ThemeIntegrator($llm, $archiver),
            self::getContainer()->get(MemoryFactArchiveRepository::class),
            new ThemeSynthesizer(self::getContainer()->get(MemoryThemeRepository::class), $llm, $this->em),
            $maxThemes,
            $minFacts,
            60,
            $splitter,
        );
    }

    /**
     * @param list<string>      $contents
     * @param list<string|null> $topics   the subject of each fact, by position (none: a fact saved without one)
     * @param list<int|null>    $days     the day each fact was said, by position (a day number of one month)
     */
    private function inbox(User $user, array $contents, PrivacyLevel $level = PrivacyLevel::PRIVATE, array $topics = [], array $days = []): void
    {
        $owner = $this->em->getReference(User::class, $user->getId());

        foreach ($contents as $i => $content) {
            $this->em->persist((new Memory())->setOwner($owner)->setContent($content)->setTopic($topics[$i] ?? null)->setObservedAt(self::day($days[$i] ?? null))->setPrivacy($level));
        }

        $this->em->flush();
    }

    private static function day(?int $day): ?\DateTimeImmutable
    {
        return null === $day ? null : new \DateTimeImmutable(\sprintf('2026-01-%02d', $day));
    }

    private function theme(User $user, string $name): ?MemoryTheme
    {
        $this->em->clear();

        return self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($user, $name);
    }

    /**
     * @return list<string>
     */
    private function factsOf(?MemoryTheme $theme): array
    {
        self::assertNotNull($theme);

        return array_values(array_map(static fn (MemoryFact $f): string => (string) $f->getContent(), $theme->getFacts()->toArray()));
    }

    private function addTheme(User $user, string $name, string ...$facts): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em->getReference(User::class, $user->getId()))->setName($name);

        foreach ($facts as $fact) {
            $theme->addFact((new MemoryFact())->setContent($fact));
        }

        $this->em->persist($theme);
        $this->em->flush();

        return $theme;
    }

    public function testAnEmptyInboxCostsNothing(): void
    {
        $user = UserFactory::createOne();

        self::assertSame(['filed' => 0, 'themes' => 0, 'calls' => 0, 'summaries' => 0], $this->filer(null)->file($user));
    }

    public function testTwoFactsSharingASubjectEarnAThemeAndTheInboxIsEmptied(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Cycles with his daughter', 'Rides a gravel bike'], topics: ['Cyclisme', 'cyclisme']);

        $result = $this->filer(null)->file($user);

        self::assertSame(2, $result['filed']);
        self::assertSame(1, $result['themes']);
        // the integration of the first batch of the new theme, and the subject question asked after filing
        self::assertSame(2, $result['calls']);
        self::assertSame(['Cycles with his daughter', 'Rides a gravel bike'], $this->factsOf($this->theme($user, 'Cyclisme')));
        self::assertSame(0, self::getContainer()->get(MemoryRepository::class)->countByOwner($user, PrivacyLevel::cases()));
    }

    public function testALoneFactWaitsInOtherAndJoinsItsSubjectOnceAFriendArrives(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Plays the cello'], topics: ['Music']);

        $this->filer(null)->file($user);

        self::assertNull($this->theme($user, 'Music'));
        $other = self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user)[0];
        self::assertTrue($other->isCatchAll());
        self::assertSame('Other', $other->getName());
        self::assertSame(['Plays the cello'], $this->factsOf($other));

        // theme() cleared the identity map: the pass always receives a managed user
        $user = $this->em->find(User::class, $user->getId());
        $this->inbox($user, ['Sings in a choir'], topics: ['musics']);
        $result = $this->filer(null)->file($user);

        self::assertSame(1, $result['themes']);
        self::assertSame(['Plays the cello', 'Sings in a choir'], $this->factsOf($this->theme($user, 'Music')));
        $other = self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($user, 'Other');
        self::assertSame([], $this->factsOf($other));
    }

    public function testAFactThatLeftOtherForItsNewThemeIsNoLongerComparedWithWhatIsParkedThere(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Plays the cello'], topics: ['Music']);
        $this->filer(null)->file($user);

        $user = $this->em->find(User::class, $user->getId());
        $this->inbox($user, ['Sings in a choir', 'Plays the cello'], topics: ['musics', 'Orchestra']);
        $this->filer(null)->file($user);

        self::assertSame(['Plays the cello', 'Sings in a choir'], $this->factsOf($this->theme($user, 'Music')));
        self::assertSame(['Plays the cello'], $this->factsOf($this->theme($user, 'Other')));
    }

    /** the second car must not end up alone in "Other" because the first one already has a theme */
    public function testAFactWhoseSubjectAThemeAlreadyHasGoesStraightInWithoutTheModel(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Owns a Golf');
        $this->inbox($user, ['Owns a Seat Ateca'], topics: ['Voiture']);

        $llm = $this->createMock(MemoryLlm::class);
        $llm->expects($this->never())->method('labelFacts');

        $this->filer(null, llm: $llm)->file($user);

        self::assertSame(['Owns a Golf', 'Owns a Seat Ateca'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testAThemeKnowsEverySubjectItsFactsWereFiledUnder(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Informatique', 'Uses Lightroom');
        $theme->getFacts()->first()->setTopic('Logiciel');
        $this->em->flush();
        $this->inbox($user, ['Uses Jellyfin'], topics: ['Logiciel']);

        $this->filer(null)->file($user);

        self::assertSame(['Uses Lightroom', 'Uses Jellyfin'], $this->factsOf($this->theme($user, 'Informatique')));
    }

    public function testAKnownThemeIsReusedWhateverTheAccentsCaseOrPlural(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Santé', 'Is vegetarian');
        $this->inbox($user, ['Is allergic to nuts'], topics: ['sante']);

        $this->filer(null)->file($user);

        self::assertSame(['Is vegetarian', 'Is allergic to nuts'], $this->factsOf($this->theme($user, 'Santé')));
    }

    public function testAFactSavedWithoutASubjectIsLabelledByTheModel(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Has a cat', 'Has a dog']);

        $result = $this->filer([0 => 'Animaux', 1 => 'animaux'])->file($user);

        // one call to label the topics, one to integrate the new theme, one to ask the subjects
        self::assertSame(3, $result['calls']);
        self::assertSame(1, $result['themes']);
        self::assertSame(['Has a cat', 'Has a dog'], $this->factsOf($this->theme($user, 'Animaux')));
    }

    public function testAFactTheModelCouldNotLabelGoesToOtherAndIsNotLost(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Something odd']);

        $this->filer(null)->file($user);

        $other = self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user)[0];
        self::assertTrue($other->isCatchAll());
        self::assertSame(['Something odd'], $this->factsOf($other));
        self::assertSame(0, self::getContainer()->get(MemoryRepository::class)->countByOwner($user, PrivacyLevel::cases()));
    }

    public function testTheThemeCapParksTheFactsOfANewSubject(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Work', 'x');
        $this->inbox($user, ['a', 'b'], topics: ['Hobbies', 'Hobbies']);

        $this->filer(null, maxThemes: 1)->file($user);

        self::assertNull($this->theme($user, 'Hobbies'));
    }

    public function testAnInboxRowKeepsItsOwnLevelWhenFiled(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['An old public souvenir'], PrivacyLevel::PUBLIC, ['Misc']);

        $this->filer(null)->file($user);

        $other = self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user)[0];
        self::assertSame(PrivacyLevel::PUBLIC, $other->getFacts()->first()->getPrivacy());
    }

    public function testExactRepeatsAndFactsAnExistingOneAlreadySaysAreDropped(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Famille', 'A une fille de 2 ans');
        $this->inbox($user, ['  a une fille de 2 ans ', 'A une fille', 'Fille de 2 ans', 'A une fille de deux ans'], topics: ['Famille', 'Famille', 'Famille', 'Famille']);

        $this->filer(null)->file($user);

        self::assertSame(['A une fille de 2 ans'], $this->factsOf($this->theme($user, 'Famille')));
    }

    /** the model once "replaced" a second daughter and a second car: only words decide now */
    public function testFactsThatMerelyLookAlikeAreBothKept(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Famille', 'A une fille de 4 ans');
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->inbox($user, ['A une fille de 2 ans', 'Possède une Volkswagen Golf'], topics: ['Famille', 'Voiture']);

        $this->filer(null)->file($user);

        self::assertSame(['A une fille de 4 ans', 'A une fille de 2 ans'], $this->factsOf($this->theme($user, 'Famille')));
        self::assertSame(['Possède une Seat Ateca', 'Possède une Volkswagen Golf'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testAFactThatContainsAnExistingOneReplacesItWithMoreDetail(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Famille', 'A une fille', 'Femme architecte');
        $this->inbox($user, ['A une fille de 2 ans'], topics: ['Famille']);

        $this->filer(null)->file($user);

        self::assertSame(['Femme architecte', 'A une fille de 2 ans'], $this->factsOf($this->theme($user, 'Famille')));
    }

    /** the micro-facts of earlier extractions are gathered by the first sentence that says them all */
    public function testASentenceAbsorbsEveryMicroFactItCoversAndKeepsTheOthers(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca', 'Sa voiture est de 2023', 'Possède une Golf');
        $this->inbox($user, ['Possède une Seat Ateca de 2023, sa voiture principale pour les trajets du quotidien'], topics: ['Voiture']);

        $this->filer(null)->file($user);

        self::assertSame(
            ['Possède une Golf', 'Possède une Seat Ateca de 2023, sa voiture principale pour les trajets du quotidien'],
            $this->factsOf($this->theme($user, 'Voiture')),
        );
    }

    /** a private row never speaks for a public fact: the user publishes, nothing republishes for them */
    public function testAReplacementNeverCrossesPrivacyLevels(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Famille', 'A une fille');
        $theme->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        $this->em->flush();
        $this->inbox($user, ['A une fille de 2 ans'], topics: ['Famille']);

        $this->filer(null)->file($user);

        $facts = $this->theme($user, 'Famille')->getFacts()->toArray();
        self::assertCount(2, $facts);
        self::assertSame(PrivacyLevel::PUBLIC, $facts[0]->getPrivacy());
        self::assertSame(PrivacyLevel::PRIVATE, $facts[1]->getPrivacy());
    }

    public function testFilingMarksTheTouchedThemesStale(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Voiture', 'Owns a Golf');
        $theme->writeSummaries('Old', 'Old public');
        $this->em->flush();
        $this->inbox($user, ['Owns a Seat Ateca'], topics: ['Voiture']);

        $this->filer(null)->file($user);

        $voiture = $this->theme($user, 'Voiture');
        self::assertTrue($voiture->isSummaryStale());
        self::assertNull($voiture->getPublicSummary());
    }

    public function testADryRunWritesNothing(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['a'], topics: ['Work']);

        $this->filer(null)->file($user, true);

        self::assertSame(1, self::getContainer()->get(MemoryRepository::class)->countByOwner($user, PrivacyLevel::cases()));
    }

    /**
     * @param list<array<string, mixed>>|null $plan   what the model proposes when it integrates a theme (null: the call breaks down)
     * @param array<int, string>|null         $assign where it sends the facts parked in the catch-all
     */
    private function scriptedFiler(?array $plan = null, ?array $assign = null, int $minFacts = 2, int $maxThemes = 30): MemoryFiler
    {
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('integrateTheme')->willReturn($plan);
        $llm->method('assignThemes')->willReturn($assign);

        return $this->filer(null, $minFacts, $maxThemes, $llm);
    }

    private function idOf(MemoryTheme $theme, int $position = 0): int
    {
        return (int) $theme->getFacts()->toArray()[$position]->getId();
    }

    /** @return list<string> */
    private function catchAllFacts(User $user): array
    {
        $this->em->clear();

        foreach (self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user) as $theme) {
            if ($theme->isCatchAll()) {
                return $this->factsOf($theme);
            }
        }

        return [];
    }

    public function testAFactParkedInTheCatchAllMovesToTheThemeTheModelNames(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->inbox($user, ['Fait le plein de la Seat tous les dimanches'], topics: ['Loisirs']);

        $result = $this->scriptedFiler(null, [0 => 'voitures'])->file($user);

        self::assertEqualsCanonicalizing(['Possède une Seat Ateca', 'Fait le plein de la Seat tous les dimanches'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertSame([], $this->catchAllFacts($user));
        // the tidy-up, and the one that asks what the moved fact is about
        self::assertSame(2, $result['calls']);
        self::assertTrue($this->theme($user, 'Voiture')->isSummaryStale());
    }

    public function testFactsThatShareANewSubjectGetATheme(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Cultive des tomates', 'Taille ses rosiers en mars'], topics: ['A', 'B']);

        $result = $this->scriptedFiler(null, [0 => 'Jardin', 1 => 'Jardin'])->file($user);

        self::assertEqualsCanonicalizing(['Cultive des tomates', 'Taille ses rosiers en mars'], $this->factsOf($this->theme($user, 'Jardin')));
        self::assertSame([], $this->catchAllFacts($user));
        self::assertSame(1, $result['themes']);
    }

    /** a lone fact does not earn a theme, tidying or not */
    public function testALoneFactDoesNotEarnANewTheme(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Cultive des tomates'], topics: ['A']);

        $result = $this->scriptedFiler(null, [0 => 'Jardin'])->file($user);

        self::assertNull($this->theme($user, 'Jardin'));
        self::assertSame(['Cultive des tomates'], $this->catchAllFacts($user));
        self::assertSame(0, $result['themes']);
    }

    public function testTidyingNeverGoesPastTheThemeCap(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->inbox($user, ['Cultive des tomates', 'Taille ses rosiers en mars'], topics: ['A', 'B']);

        $this->scriptedFiler(null, [0 => 'Jardin', 1 => 'Jardin'], 2, 1)->file($user);

        self::assertNull($this->theme($user, 'Jardin'));
        self::assertCount(2, $this->catchAllFacts($user));
    }

    public function testAFactTheTargetAlreadySaysIsDroppedWhenTidied(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->inbox($user, ['Seat Ateca'], topics: ['Loisirs']);

        $this->scriptedFiler(null, [0 => 'Voiture'])->file($user);

        self::assertSame(['Possède une Seat Ateca'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertSame([], $this->catchAllFacts($user));
    }

    public function testTheCatchAllIsNeverAValidDestination(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Cultive des tomates', 'Taille ses rosiers en mars'], topics: ['A', 'B']);

        $this->scriptedFiler(null, [0 => 'Other', 1 => 'divers'])->file($user);

        self::assertCount(2, $this->catchAllFacts($user));
    }

    public function testTheCatchAllIsOnlyTidiedWhenSomethingWasJustFiled(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Cultive des tomates'], topics: ['A']);
        $this->filer(null)->file($user);

        $llm = $this->createMock(MemoryLlm::class);
        $llm->expects($this->never())->method('assignThemes');

        $this->filer(null, 2, 30, $llm)->file($user);
    }

    public function testFactsAreAskedTheirSubjectAfterFilingAndKeepTheAnswer(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Possède une Seat Ateca', 'A une fille'], topics: ['Voiture', 'Famille'], days: [10, 11]);
        $this->inbox($user, ['A un chat'], topics: ['Famille']);

        $result = $this->filer(null, subjects: ['Possède une Seat Ateca' => 'Seat Ateca', 'A une fille' => null, 'A un chat' => null])->file($user);

        // the first batch of "Famille", one call to tidy the catch-all ("Voiture" is alone, so it is parked), one for the subjects
        self::assertSame(3, $result['calls']);
        $facts = [];
        foreach (self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $facts[(string) $fact->getContent()] = [$fact->getAbout(), $fact->isAboutKnown(), $fact->getObservedAt()?->format('Y-m-d')];
            }
        }
        self::assertSame(['Seat Ateca', true, '2026-01-10'], $facts['Possède une Seat Ateca']);
        self::assertSame([null, true, '2026-01-11'], $facts['A une fille']);
        self::assertSame([null, true, null], $facts['A un chat']);
    }

    public function testASubjectCallBreakdownFallsBackToProperNounsAndLeavesTheRestForNextTime(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Utilise Lightroom', 'A une fille'], topics: ['Photo', 'Famille']);

        $this->filer(null, subjects: null)->file($user);

        $facts = [];
        foreach (self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $facts[(string) $fact->getContent()] = [$fact->getAbout(), $fact->isAboutKnown()];
            }
        }
        self::assertSame(['Lightroom', true], $facts['Utilise Lightroom']);
        self::assertSame([null, false], $facts['A une fille']);
    }

    /** the whole point: a car three conversations came back to gets its theme, out of "Voiture" */
    public function testARecurringSubjectEarnsItsOwnThemeAndItsFactsMoveOutOfTheBroadOne(): void
    {
        $user = UserFactory::createOne();
        $voiture = $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca', 'A une Seat Ateca grise', 'A une Golf');
        $facts = $voiture->getFacts()->toArray();
        $facts[0]->setAbout('Seat Ateca')->setObservedAt(self::day(10));
        $facts[1]->setAbout('Seat Ateca')->setObservedAt(self::day(11));
        $facts[2]->setAbout('Golf')->setObservedAt(self::day(12));
        $voiture->writeSummaries('old', 'old public');
        $other = $this->addTheme($user, 'Other');
        $other->setCatchAll(true);
        $other->addFact((new MemoryFact())->setContent('Entretien Seat Ateca')->setAbout('Seat Ateca')->setObservedAt(self::day(12))->setPrivacy(PrivacyLevel::PUBLIC));
        $this->em->flush();

        $result = $this->filer(null, subjects: [])->file($user);

        self::assertSame(1, $result['themes']);
        $ateca = $this->theme($user, 'Seat Ateca');
        self::assertSame(['Possède une Seat Ateca', 'A une Seat Ateca grise', 'Entretien Seat Ateca'], $this->factsOf($ateca));
        self::assertSame(PrivacyLevel::PUBLIC, $ateca->getFacts()->last()->getPrivacy());
        self::assertTrue($ateca->isSummaryStale());
        $voiture = $this->theme($user, 'Voiture');
        self::assertSame(['A une Golf'], $this->factsOf($voiture));
        self::assertTrue($voiture->isSummaryStale());
        self::assertNull($voiture->getPublicSummary());
        self::assertSame([], $this->factsOf($this->theme($user, 'Other')));
    }

    public function testABroadThemeEmptiedByASplitDisappears(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Informatique', 'Utilise Symfony', 'Connaît Symfony', 'Symfony Messenger');
        foreach ($theme->getFacts() as $i => $fact) {
            $fact->setAbout('Symfony')->setObservedAt(self::day(10 + $i));
        }
        $this->em->flush();

        $this->filer(null, subjects: [])->file($user);

        self::assertNull($this->theme($user, 'Informatique'));
        self::assertCount(3, $this->factsOf($this->theme($user, 'Symfony')));
    }

    public function testANewFactAboutAKnownSubjectGoesToItsThemeNotTheBroadOne(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'A une Golf');
        $ateca = $this->addTheme($user, 'Seat Ateca', 'Possède une Seat Ateca');
        $ateca->getFacts()->first()->setAbout('Seat Ateca');
        $this->em->flush();
        $this->inbox($user, ['Fait réviser sa Seat Ateca chez Midas'], topics: ['Voiture']);

        $this->filer(null, subjects: ['Fait réviser sa Seat Ateca chez Midas' => 'Seat Ateca'])->file($user);

        self::assertSame(['Possède une Seat Ateca', 'Fait réviser sa Seat Ateca chez Midas'], $this->factsOf($this->theme($user, 'Seat Ateca')));
        self::assertSame(['A une Golf'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    /** a line the model garbles is settled, not asked again every night for the same garbled line */
    public function testAFactTheModelGarbledIsSettledOnItsProperNounsOrOnNothing(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Utilise Lightroom', 'A une fille'], topics: ['Photo', 'Famille']);

        $this->filer(null, subjects: [])->file($user);

        $facts = [];
        foreach (self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $facts[(string) $fact->getContent()] = [$fact->getAbout(), $fact->isAboutKnown()];
            }
        }
        self::assertSame(['Lightroom', true], $facts['Utilise Lightroom']);
        self::assertSame([null, true], $facts['A une fille']);
    }

    /** a subject theme is known by its subject only: its facts' topics must not route a stranger into it */
    public function testASubjectThemeNeverCatchesAFactOfItsTopicsAboutSomethingElse(): void
    {
        $user = UserFactory::createOne();
        $ateca = $this->addTheme($user, 'Seat Ateca', 'Possède une Seat Ateca', 'Fait réviser sa Seat Ateca');
        foreach ($ateca->getFacts() as $fact) {
            $fact->setAbout('Seat Ateca')->setTopic('Voiture');
        }
        $this->em->flush();
        $this->inbox($user, ['Possède aussi une Renault Clio', 'La Clio est rouge'], topics: ['Voiture', 'Voiture']);

        $this->filer(null, subjects: ['Possède aussi une Renault Clio' => 'Renault Clio', 'La Clio est rouge' => 'Clio'])->file($user);

        self::assertSame(['Possède une Seat Ateca', 'Fait réviser sa Seat Ateca'], $this->factsOf($this->theme($user, 'Seat Ateca')));
        self::assertSame(['Possède aussi une Renault Clio', 'La Clio est rouge'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testANumericTopicIsCountedWithTheFactWaitingInOther(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Possède une 911 de 1987'], topics: ['911']);
        $this->filer(null)->file($user);
        self::assertSame(['Possède une 911 de 1987'], $this->factsOf($this->theme($user, 'Other')));

        $user = $this->em->find(User::class, $user->getId());
        $this->inbox($user, ['La 911 est garée au garage'], topics: ['911']);
        $this->filer(null)->file($user);

        self::assertSame(['Possède une 911 de 1987', 'La 911 est garée au garage'], $this->factsOf($this->theme($user, '911')));
        self::assertSame([], $this->factsOf($this->theme($user, 'Other')));
    }

    public function testTheDayAFactWasSaidFollowsItFromTheInboxToItsTheme(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['A un chat', 'A un chien', 'Aime le jazz'], topics: ['Animaux', 'Animaux', null], days: [3, 4, 5]);

        $this->filer(null)->file($user);

        $days = [];
        foreach (self::getContainer()->get(MemoryThemeRepository::class)->findByOwner($user) as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $days[(string) $fact->getContent()] = $fact->getObservedAt()?->format('Y-m-d');
            }
        }
        self::assertSame(['A un chat' => '2026-01-03', 'A un chien' => '2026-01-04', 'Aime le jazz' => '2026-01-05'], $days);
    }

    public function testSummariesCoverEveryFactAndThePublicOnesSeparately(): void
    {
        $user = UserFactory::createOne();
        $user->setFirstName(null)->setLocale(null);
        $mixed = $this->addTheme($user, 'Work', 'a', 'b');
        $mixed->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        $this->addTheme($user, 'Home', 'c');
        $allPublic = $this->addTheme($user, 'Sport', 'd');
        $allPublic->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        $this->em->flush();

        self::assertSame(3, $this->filer([])->summarize($user));

        $this->em->clear();
        $themes = self::getContainer()->get(MemoryThemeRepository::class);
        $work = $themes->findOneByOwnerAndName($user, 'Work');
        self::assertSame('Summary of Work (2) for nobody in default', $work->getSummary());
        self::assertSame('a.', $work->getPublicSummary());
        self::assertFalse($work->isSummaryStale());
        // the page is written beside the index: a public tier reads nothing of it when one fact is all it may see
        self::assertSame('Synthesis of Work', $work->getSynthesis());
        self::assertNull($work->getPublicSynthesis());
        self::assertFalse($work->isSynthesisStale());
        self::assertNull($themes->findOneByOwnerAndName($user, 'Home')->getPublicSummary());
        $sport = $themes->findOneByOwnerAndName($user, 'Sport');
        self::assertSame($sport->getSummary(), $sport->getPublicSummary());
        self::assertSame(0, $this->filer([])->summarize($user));
    }

    /** a theme of seventeen short facts once had the seventeen facts for a summary: only a lone fact speaks for itself */
    public function testTheModelWritesTheSummaryFromTwoFactsOnAndALoneFactIsItsOwn(): void
    {
        $user = UserFactory::createOne();
        $user->setLocale('fr')->setFirstName('Chloé');
        $this->addTheme($user, 'Work', 'a', 'b');
        $this->addTheme($user, 'Home', 'Vit dans un appartement.');

        self::assertSame(2, $this->filer(null)->summarize($user));

        $this->em->clear();
        $themes = self::getContainer()->get(MemoryThemeRepository::class);
        self::assertSame('Summary of Work (2) for Chloé in fr', $themes->findOneByOwnerAndName($user, 'Work')->getSummary());
        self::assertSame('Vit dans un appartement.', $themes->findOneByOwnerAndName($user, 'Home')->getSummary());
        // nothing to write about a lone fact: it is shown as it is
        self::assertNull($themes->findOneByOwnerAndName($user, 'Home')->getSynthesis());
    }

    public function testResummarizeRewritesEverySummaryWhetherStaleOrNot(): void
    {
        $user = UserFactory::createOne();
        $user->setFirstName(null)->setLocale(null);
        $this->addTheme($user, 'Work', 'a', 'b')->writeSummaries('old wording', null)->writeSynthesis('old page', null);
        $this->addTheme($user, 'Home', 'c', 'd');
        $this->inbox($user, ['e'], topics: ['Solo']);
        $this->filer(null)->file($user);
        $this->em->flush();

        self::assertSame(2, $this->filer(null)->resummarize($user));

        $this->em->clear();
        $themes = self::getContainer()->get(MemoryThemeRepository::class);
        self::assertSame('Summary of Work (2) for nobody in default', $themes->findOneByOwnerAndName($user, 'Work')->getSummary());
        self::assertSame(0, $this->filer(null)->summarize($user));
    }

    public function testASummaryBreakdownLeavesTheThemeStale(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Work', 'a', 'b');

        /** @var Stub&MemoryLlm $llm */
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('writeTheme')->willReturn(null);

        self::assertSame(0, $this->filer(null, llm: $llm)->summarize($user));
        self::assertTrue($this->theme($user, 'Work')->isSummaryStale());
        self::assertTrue($this->theme($user, 'Work')->isSynthesisStale());
    }

    public function testTheCatchAllThemeIsNeverSummarised(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['a'], topics: ['Solo']);
        $this->filer(null)->file($user);

        self::assertSame(0, $this->filer(null)->summarize($user));
    }

    /**
     * @param list<array{content: string, topic?: string|null, about?: string|null, day?: int, privacy?: PrivacyLevel}> $facts
     */
    private function themeWith(User $user, string $name, array $facts): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em->getReference(User::class, $user->getId()))->setName($name);

        foreach ($facts as $f) {
            $theme->addFact(
                (new MemoryFact())
                    ->setContent($f['content'])
                    ->setTopic($f['topic'] ?? null)
                    ->setAbout($f['about'] ?? null, \array_key_exists('about', $f))
                    ->setObservedAt(self::day($f['day'] ?? null))
                    ->setPrivacy($f['privacy'] ?? PrivacyLevel::PRIVATE),
            );
        }

        $theme->factsChanged();
        $this->em->persist($theme);
        $this->em->flush();

        return $theme;
    }

    /**
     * @param array<string, string|null>                                              $subjects   what the model answers for the subject of a fact, by content
     * @param list<list<string>>                                                      $asked      every list of known subjects the model was shown
     * @param list<array{0: string, 1: array<int, string>, 2: array<string, string>}> $integrated theme, facts and new facts the model was asked to integrate
     * @param list<array<string, mixed>>|null                                         $answer     what it proposes (null: the call breaks down)
     */
    private function condensingFiler(?array $answer, array $subjects = [], array &$asked = [], array &$integrated = []): MemoryFiler
    {
        /** @var Stub&MemoryLlm $llm */
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('labelFacts')->willReturn(null);
        $llm->method('subjectsOf')->willReturnCallback(static function (array $facts, array $known = []) use ($subjects, &$asked): array {
            $asked[] = $known;
            $answers = [];

            foreach ($facts as $i => $content) {
                if (\array_key_exists($content, $subjects)) {
                    $answers[$i] = $subjects[$content];
                }
            }

            return $answers;
        });
        $llm->method('integrateTheme')->willReturnCallback(static function (string $theme, array $existing, array $new) use ($answer, &$integrated): ?array {
            $integrated[] = [$theme, $existing, $new];

            return $answer;
        });
        $llm->method('writeTheme')->willReturn(['index' => 'Summary', 'synthesis' => 'Synthesis']);

        return $this->filer(null, llm: $llm);
    }

    public function testAFactTidiedIntoAThemeTakesItsTopic(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->inbox($user, ['Fait le plein de la Seat tous les dimanches'], topics: ['Loisirs']);

        $this->scriptedFiler(null, [0 => 'Voiture'])->file($user);

        $facts = $this->theme($user, 'Voiture')->getFacts()->toArray();
        self::assertSame('Voiture', $facts[1]->getTopic());
    }

    public function testFactsFiledUnderAnotherSubjectLeaveTheirBroadThemeForOneOfTheirOwn(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Équipements', [
            ['content' => 'Possède un Thermomix', 'topic' => 'Équipement'],
            ['content' => 'Possède un NAS', 'topic' => 'Équipement'],
            ['content' => 'Possède une Apple Watch', 'topic' => 'Équipements'],
            ['content' => 'Possède une Volkswagen Golf de 2017', 'topic' => 'Voiture'],
            ['content' => 'Possède une Seat Ateca', 'topic' => 'Voiture'],
        ]);

        $result = $this->filer(null, subjects: [])->file($user);

        self::assertSame(1, $result['themes']);
        self::assertSame(['Possède une Volkswagen Golf de 2017', 'Possède une Seat Ateca'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertCount(3, $this->theme($user, 'Équipements')->getFacts());
        self::assertTrue($this->theme($user, 'Voiture')->isSummaryStale());

        // nothing left to move: the next night leaves it alone
        self::assertSame(0, $this->filer(null, subjects: [])->file($user)['themes']);
    }

    public function testAStrayMovesToTheThemeItsTopicNames(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->themeWith($user, 'Équipements', [
            ['content' => 'Possède un Thermomix', 'topic' => 'Équipement'],
            ['content' => 'Possède un NAS', 'topic' => 'Équipement'],
            ['content' => 'Possède une Volkswagen Golf', 'topic' => 'voitures'],
        ]);

        $result = $this->filer(null, subjects: [])->file($user);

        self::assertSame(0, $result['themes']);
        self::assertEqualsCanonicalizing(['Possède une Seat Ateca', 'Possède une Volkswagen Golf'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertSame(['Possède un Thermomix', 'Possède un NAS'], $this->factsOf($this->theme($user, 'Équipements')));
    }

    public function testALoneStrayWithNoThemeToGoToStaysWhereItIs(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Équipements', [
            ['content' => 'Possède un Thermomix', 'topic' => 'Équipement'],
            ['content' => 'Possède un NAS', 'topic' => 'Équipement'],
            ['content' => 'Possède une Volkswagen Golf', 'topic' => 'Voiture'],
        ]);

        $result = $this->filer(null, subjects: [])->file($user);

        self::assertSame(0, $result['themes']);
        self::assertNull($this->theme($user, 'Voiture'));
        self::assertCount(3, $this->theme($user, 'Équipements')->getFacts());
    }

    public function testATopicAThemeIsMadeOfIsNotScatteredWhateverItsName(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Photographie', [
            ['content' => 'Possède un Canon EOS 850D', 'topic' => 'Photo'],
            ['content' => 'Possède un trépied', 'topic' => 'Photo'],
            ['content' => 'Possède un objectif 50mm', 'topic' => 'Photo'],
        ]);

        self::assertSame(0, $this->filer(null, subjects: [])->file($user)['themes']);
        self::assertCount(3, $this->theme($user, 'Photographie')->getFacts());
        self::assertNull($this->theme($user, 'Photo'));
    }

    public function testStraysNeverGoPastTheThemeCap(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Équipements', [
            ['content' => 'Possède un Thermomix', 'topic' => 'Équipement'],
            ['content' => 'Possède un NAS', 'topic' => 'Équipement'],
            ['content' => 'Possède une Golf', 'topic' => 'Voiture'],
            ['content' => 'Possède une Seat Ateca', 'topic' => 'Voiture'],
        ]);

        $result = $this->filer(null, maxThemes: 1, subjects: [])->file($user);

        self::assertSame(0, $result['themes']);
        self::assertCount(4, $this->theme($user, 'Équipements')->getFacts());
    }

    public function testTheModelIsShownTheSubjectsAlreadyInUseAndTheOnesItJustNamed(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Voiture', [
            ['content' => 'Possède une Volkswagen Golf', 'about' => 'Volkswagen Golf'],
            ['content' => 'Possède une Seat Ateca', 'about' => 'Seat Ateca'],
            ['content' => 'Pneus de la VW Golf'],
            ['content' => 'Vidange de la VW Golf'],
        ]);
        $asked = [];
        $this->condensingFiler(null, ['Pneus de la VW Golf' => 'Volkswagen Golf', 'Vidange de la VW Golf' => 'Volkswagen Golf'], $asked)->file($user);

        self::assertEqualsCanonicalizing(['Volkswagen Golf', 'Seat Ateca'], $asked[0]);
        $abouts = array_map(static fn (MemoryFact $f): ?string => $f->getAbout(), $this->theme($user, 'Voiture')->getFacts()->toArray());
        self::assertSame(['Volkswagen Golf', 'Seat Ateca', 'Volkswagen Golf', 'Volkswagen Golf'], $abouts);
    }

    public function testRegroupingAsksEverySubjectAgainAndGivesTheRecurringOneItsTheme(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Voiture', [
            ['content' => 'Possède une Volkswagen Golf de 2017', 'topic' => 'Voiture', 'about' => 'Volkswagen Golf', 'day' => 10],
            ['content' => 'Les roues de la VW Golf se desserrent', 'topic' => 'Voiture', 'about' => 'VW Golf', 'day' => 11],
            ['content' => 'Le moteur de recyclage de la VW Golf 6R est HS', 'topic' => 'Voiture', 'about' => 'VW Golf 6R', 'day' => 12],
            ['content' => 'Possède une Seat Ateca', 'topic' => 'Voiture', 'about' => 'Seat Ateca', 'day' => 12],
        ]);
        $subjects = [
            'Possède une Volkswagen Golf de 2017' => 'Volkswagen Golf',
            'Les roues de la VW Golf se desserrent' => 'Volkswagen Golf',
            'Le moteur de recyclage de la VW Golf 6R est HS' => 'Volkswagen Golf',
            'Possède une Seat Ateca' => 'Seat Ateca',
        ];

        // without a relabel the spellings disagree and no subject reaches three facts
        $this->condensingFiler(null, $subjects)->regroup($user, false, false);
        self::assertNull($this->theme($user, 'Volkswagen Golf'));

        // the lookup above emptied the entity manager: the owner is a reference again
        $user = $this->em->getReference(User::class, $user->getId());
        $done = $this->condensingFiler(null, $subjects)->regroup($user, true, false);

        self::assertSame(1, $done['themes']);
        self::assertSame(1, $done['calls']);
        self::assertCount(3, $this->theme($user, 'Volkswagen Golf')->getFacts());
        self::assertSame(['Possède une Seat Ateca'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testTheKeyIgnoresAccentsCasePunctuationAndAPluralS(): void
    {
        self::assertSame(MemoryFiler::key('Santé'), MemoryFiler::key(' sante '));
        self::assertSame(MemoryFiler::key('Hobbies'), MemoryFiler::key('Hobbie'));
        self::assertSame(MemoryFiler::key('Famille & amis'), MemoryFiler::key('famille amis'));
        self::assertNotSame(MemoryFiler::key('Work'), MemoryFiler::key('Home'));
    }

    public function testAFactThatDeniesAStoredOneIsNotTakenForItsDuplicate(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Goûts', "N'aime pas le café");
        $this->inbox($user, ['Aime le café'], topics: ['Goûts']);

        $this->filer([])->file($user);

        self::assertSame(["N'aime pas le café", 'Aime le café'], $this->factsOf($this->theme($user, 'Goûts')));
    }

    public function testAFactJoinsItsTwinWhateverTopicTheModelChose(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Golf de 2017');
        $this->inbox($user, ['Possède une Golf de 2017 qui a 120 000 km'], topics: ['Équipement']);

        $this->filer([])->file($user);

        self::assertNull($this->theme($user, 'Équipement'));
        self::assertSame(['Possède une Golf de 2017 qui a 120 000 km'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testAParaphraseOfAFactInAnotherThemeIsNotFiledTwice(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Golf de 2017 qui a 120 000 km');
        $this->inbox($user, ['Possède une Golf de 2017'], topics: ['Équipement']);

        $this->filer([])->file($user);

        self::assertSame(['Possède une Golf de 2017 qui a 120 000 km'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertNull($this->theme($user, 'Équipement'));
        self::assertSame(0, self::getContainer()->get(MemoryRepository::class)->countByOwner($user, PrivacyLevel::cases()));
    }

    public function testAParkedFactThatRewordsAParkedOneIsDropped(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['A une fille de 4 ans', 'A une fille de 4 ans.', 'A une petite fille de 4 ans'], topics: ['Other', 'Other', 'Other']);

        $this->filer([])->file($user);

        // the reworded copy is dropped, the sentence that says more is kept next to what it extends
        self::assertSame(['A une fille de 4 ans', 'A une petite fille de 4 ans'], $this->factsOf($this->theme($user, 'Other')));
    }

    public function testAFactThatAMoreCompleteOneReplacesGoesToTheArchive(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Golf');
        $this->inbox($user, ['Possède une Golf de 2017 qui a 120 000 km'], topics: ['Voiture']);

        $this->filer([])->file($user);

        self::assertSame(['Possède une Golf de 2017 qui a 120 000 km'], $this->factsOf($this->theme($user, 'Voiture')));
        $archive = $this->em->getRepository(MemoryFactArchive::class)->findAll();
        self::assertCount(1, $archive);
        self::assertSame('Possède une Golf', $archive[0]->getContent());
        self::assertSame(ArchiveReason::SUPERSEDED, $archive[0]->getReason());
        self::assertSame('Possède une Golf de 2017 qui a 120 000 km', $archive[0]->getReplacedBy());
        self::assertSame('Voiture', $archive[0]->getThemeName());
    }

    public function testTheModelCanDropAFactTheThemeAlreadySaysAndItGoesToTheArchive(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca achetée neuve');
        $this->inbox($user, ['Roule en Seat Ateca neuve'], topics: ['Voiture']);

        $result = $this->scriptedFiler([['op' => 'drop', 'target' => 'n1', 'same_as' => [$this->idOf($theme)]]])->file($user);

        self::assertSame(['Possède une Seat Ateca achetée neuve'], $this->factsOf($this->theme($user, 'Voiture')));
        // the integration, and the one that asks what the stored fact is about
        self::assertSame(2, $result['calls']);
        $archive = $this->em->getRepository(MemoryFactArchive::class)->findAll();
        self::assertSame(['Roule en Seat Ateca neuve'], array_map(static fn (MemoryFactArchive $a): string => $a->getContent(), $archive));
        self::assertSame(ArchiveReason::DUPLICATE, $archive[0]->getReason());
    }

    public function testTheModelCanMergeAStoredFactWithANewOne(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca', 'A un garage');
        $this->inbox($user, ['Roule en Seat Ateca depuis mars'], topics: ['Voiture']);

        $this->scriptedFiler([['op' => 'merge', 'from' => [$this->idOf($theme), 'n1'], 'text' => 'Possède et roule en Seat Ateca depuis mars']])->file($user);

        self::assertEqualsCanonicalizing(['A un garage', 'Possède et roule en Seat Ateca depuis mars'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertCount(2, $this->em->getRepository(MemoryFactArchive::class)->findAll());
    }

    /** the model proposes, PHP checks: a fact of another theme is not this theme's to merge */
    public function testAMergeNamingAFactOfAnotherThemeAddsInstead(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $other = $this->addTheme($user, 'Jardin', 'A un potager');
        $this->inbox($user, ['Roule en Seat Ateca depuis mars'], topics: ['Voiture']);

        $this->scriptedFiler([['op' => 'merge', 'from' => [$this->idOf($other), 'n1'], 'text' => 'Roule en Seat Ateca']])->file($user);

        self::assertEqualsCanonicalizing(['Possède une Seat Ateca', 'Roule en Seat Ateca depuis mars'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertSame(['A un potager'], $this->factsOf($this->theme($user, 'Jardin')));
        self::assertSame([], $this->em->getRepository(MemoryFactArchive::class)->findAll());
    }

    /** a published fact never meets a private one in the same call, whatever the model says */
    public function testAFactIsNeverMergedAcrossPrivacyLevels(): void
    {
        $user = UserFactory::createOne();
        $theme = $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $theme->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        $this->em->flush();
        $this->inbox($user, ['Roule en Seat Ateca depuis mars'], topics: ['Voiture']);

        $llm = $this->createMock(MemoryLlm::class);
        $llm->expects($this->never())->method('integrateTheme');

        $this->filer(null, 2, 30, $llm)->file($user);

        self::assertEqualsCanonicalizing(['Possède une Seat Ateca', 'Roule en Seat Ateca depuis mars'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testAFailedIntegrationAddsTheFact(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca');
        $this->inbox($user, ['Roule en Tesla Model 3 depuis mars'], topics: ['Voiture']);

        $result = $this->scriptedFiler(null)->file($user);

        self::assertEqualsCanonicalizing(['Possède une Seat Ateca', 'Roule en Tesla Model 3 depuis mars'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertSame(2, $result['calls']);
    }

    /** words settle the obvious: a fact an existing one already says is never put to the model */
    public function testTheModelIsNotAskedAboutAFactWordsAlreadySettle(): void
    {
        $user = UserFactory::createOne();
        $this->addTheme($user, 'Voiture', 'Possède une Seat Ateca achetée neuve');
        $this->inbox($user, ['Possède une Seat Ateca'], topics: ['Voiture']);

        $llm = $this->createMock(MemoryLlm::class);
        $llm->expects($this->never())->method('integrateTheme');

        $this->filer(null, 2, 30, $llm)->file($user);

        self::assertSame(['Possède une Seat Ateca achetée neuve'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testTheFirstBatchOfANewThemeIsTidiedAndItsFactsAreComparedWithEachOther(): void
    {
        $user = UserFactory::createOne();
        $this->inbox($user, ['Possède une Seat Ateca', 'Roule en Seat Ateca depuis mars'], topics: ['Voiture', 'Voiture']);

        $integrated = [];
        $this->condensingFiler([['op' => 'merge', 'from' => ['n1', 'n2'], 'text' => 'Possède et roule en Seat Ateca depuis mars']], integrated: $integrated)->file($user);

        self::assertCount(1, $integrated);
        self::assertSame([], $integrated[0][1]);
        self::assertSame(['n1' => 'Possède une Seat Ateca', 'n2' => 'Roule en Seat Ateca depuis mars'], $integrated[0][2]);
        self::assertSame(['Possède et roule en Seat Ateca depuis mars'], $this->factsOf($this->theme($user, 'Voiture')));
    }

    public function testADeduplicationArchivesTheSameFactStoredTwiceAnywhereAndKeepsThePublishedOne(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Voiture', [['content' => 'Possède une Golf de 2017', 'privacy' => PrivacyLevel::PRIVATE]]);
        $this->themeWith($user, 'Équipement', [['content' => 'Possède une Golf de 2017', 'privacy' => PrivacyLevel::PUBLIC], ['content' => 'Possède un NAS']]);
        $this->themeWith($user, 'Divers', [['content' => 'possède une golf de 2017', 'privacy' => PrivacyLevel::PRIVATE]]);

        $result = $this->filer(null)->dedupe($user);

        // the older private copy and the later private one leave; the published one stays, where it was
        self::assertSame(2, $result['archived']);
        self::assertNull($this->theme($user, 'Voiture'));
        self::assertSame(['Possède une Golf de 2017', 'Possède un NAS'], $this->factsOf($this->theme($user, 'Équipement')));
        self::assertNull($this->theme($user, 'Divers'));
    }

    public function testADeduplicationBringsRelatedFactsIntoTheThemeOfTheOldestOne(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Voiture', [['content' => 'Possède une Golf de 2017 qui a 120 000 km']]);
        $this->themeWith($user, 'Équipement', [['content' => 'Possède une Golf de 2017'], ['content' => 'Possède un NAS']]);

        $result = $this->filer(null)->dedupe($user);

        self::assertSame(1, $result['archived']);
        self::assertSame(['Possède une Golf de 2017 qui a 120 000 km'], $this->factsOf($this->theme($user, 'Voiture')));
        self::assertSame(['Possède un NAS'], $this->factsOf($this->theme($user, 'Équipement')));
    }

    public function testADryRunOfADeduplicationReportsThePlanAndWritesNothing(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Voiture', [['content' => 'Possède une Golf de 2017 qui a 120 000 km']]);
        $this->themeWith($user, 'Équipement', [['content' => 'Possède une Golf de 2017'], ['content' => 'Possède un NAS']]);
        $user = $this->em->getReference(User::class, $user->getId());

        $result = $this->filer(null)->dedupe($user, true);

        self::assertSame([['theme' => 'Équipement', 'reason' => 'duplicate', 'content' => 'Possède une Golf de 2017', 'replaced_by' => 'Possède une Golf de 2017 qui a 120 000 km']], $result['plan']);
        self::assertSame(['Possède une Golf de 2017'], \array_slice($this->factsOf($this->theme($user, 'Équipement')), 0, 1));
        self::assertSame(0, $this->em->getRepository(MemoryFactArchive::class)->count([]));
    }

    public function testADeduplicationAsksTheModelOncePerGroupOfResemblingFacts(): void
    {
        $user = UserFactory::createOne();
        $this->themeWith($user, 'Voiture', [
            ['content' => 'Possède une Volkswagen Golf de 2017 dont le frein à main est détendu', 'about' => 'Volkswagen Golf', 'day' => 10],
            ['content' => 'Possède une Volkswagen Golf de 2017 dont le bouton de vitre est défectueux', 'about' => 'Volkswagen Golf', 'day' => 12],
            ['content' => 'Habite à Nantes', 'day' => 11],
        ]);
        $merged = 'Possède une Volkswagen Golf de 2017 au frein à main détendu et au bouton de vitre défectueux';

        $integrated = [];
        $result = $this->condensingFiler([['op' => 'merge', 'from' => [0, 1], 'text' => $merged]], integrated: $integrated)->dedupe($user);

        self::assertSame(1, $result['calls']);
        self::assertCount(2, $integrated[0][1]);
        self::assertSame([], $integrated[0][2]);
    }
}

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
use App\Memory\FactArchiver;
use App\Memory\MemoryLlm;
use App\Memory\ThemeIntegrator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The model proposes, PHP disposes: every refusal here leaves the theme exactly as the words alone
 * would, and everything that leaves a theme leaves a row in the archive.
 */
#[ResetDatabase]
final class ThemeIntegratorTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $user;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->user = UserFactory::createOne();
    }

    /**
     * @param list<array<string, mixed>>|null $plan
     */
    private function integrator(?array $plan, ?MemoryLlm $llm = null): ThemeIntegrator
    {
        if (null === $llm) {
            $llm = $this->createStub(MemoryLlm::class);
            $llm->method('integrateTheme')->willReturn($plan);
        }

        return new ThemeIntegrator($llm, new FactArchiver($this->em));
    }

    /**
     * @param list<string> $facts
     */
    private function theme(array $facts, string $name = 'Voiture'): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($this->em->getReference(User::class, $this->user->getId()))->setName($name);

        foreach ($facts as $content) {
            $theme->addFact((new MemoryFact())->setContent($content));
        }

        $theme->writeSummaries('Summary', null);
        $this->em->persist($theme);
        $this->em->flush();

        return $theme;
    }

    /**
     * @return array{Memory, string|null, bool, string|null}
     */
    private function item(string $content, PrivacyLevel $level = PrivacyLevel::PRIVATE): array
    {
        $memory = (new Memory())->setOwner($this->em->getReference(User::class, $this->user->getId()))->setContent($content)->setPrivacy($level);

        return [$memory, 'Voiture', false, null];
    }

    /** @return list<string> */
    private function contents(MemoryTheme $theme): array
    {
        return array_values(array_map(static fn (MemoryFact $f): string => (string) $f->getContent(), $theme->getFacts()->toArray()));
    }

    /** @return list<string> */
    private function archived(): array
    {
        $this->em->flush();

        return array_map(static fn (MemoryFactArchive $a): string => $a->getContent(), $this->em->getRepository(MemoryFactArchive::class)->findAll());
    }

    private function id(MemoryTheme $theme, int $position): int
    {
        return (int) $theme->getFacts()->toArray()[$position]->getId();
    }

    public function testAValidPlanIsAppliedAndEveryDepartureIsArchived(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 achetée neuve', 'Possède un garage à Nantes']);

        $calls = $this->integrator([
            ['op' => 'drop', 'target' => 'n1', 'same_as' => [$this->id($theme, 0)]],
            ['op' => 'merge', 'from' => [$this->id($theme, 1), 'n2'], 'text' => 'Possède et loue un garage à Nantes'],
        ])->integrate($theme, [$this->item('Roule en Golf de 2017 neuve'), $this->item('Loue le garage de Nantes')]);

        self::assertSame(1, $calls);
        self::assertSame(['Possède une Golf de 2017 achetée neuve', 'Possède et loue un garage à Nantes'], $this->contents($theme));
        self::assertEqualsCanonicalizing(['Roule en Golf de 2017 neuve', 'Possède un garage à Nantes', 'Loue le garage de Nantes'], $this->archived());
        self::assertTrue($theme->isSummaryStale());
    }

    public function testADropWithoutAnythingToBeTheSameAsIsRefused(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017']);

        $this->integrator([['op' => 'drop', 'target' => 'n1', 'same_as' => [$this->id($theme, 0)]]])->integrate($theme, [$this->item('Habite à Nantes depuis 2020')]);

        self::assertSame(['Possède une Golf de 2017', 'Habite à Nantes depuis 2020'], $this->contents($theme));
        self::assertSame([], $this->archived());
    }

    public function testAFactThatSaysMoreThanItsSourceIsNeverDropped(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017']);

        $this->integrator([['op' => 'drop', 'target' => 'n1', 'same_as' => [$this->id($theme, 0)]]])->integrate($theme, [$this->item('Possède une Golf de 2017 qui a 120 000 km')]);

        // the new fact replaces the old one by words alone, no model involved: nothing is lost
        self::assertSame(['Possède une Golf de 2017 qui a 120 000 km'], $this->contents($theme));
        self::assertSame(['Possède une Golf de 2017'], $this->archived());
    }

    public function testAFactOfAnotherThemeOrAnUnknownIdCannotBeNamed(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 achetée neuve']);
        $other = $this->theme(['Possède une Golf de 2017 neuve'], 'Autre thème');

        $this->integrator([
            ['op' => 'drop', 'target' => 'n1', 'same_as' => [$this->id($other, 0), 999_999]],
            ['op' => 'merge', 'from' => [$this->id($other, 0), 'n1'], 'text' => 'Golf'],
        ])->integrate($theme, [$this->item('Roule en Golf de 2017 neuve')]);

        self::assertSame(['Possède une Golf de 2017 achetée neuve', 'Roule en Golf de 2017 neuve'], $this->contents($theme));
        self::assertSame(['Possède une Golf de 2017 neuve'], $this->contents($other));
        self::assertSame([], $this->archived());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untrustedMerges(): iterable
    {
        yield 'an invented number' => ['Possède une Golf de 2015 et un garage'];
        yield 'a lost number' => ['Possède une Golf et un garage'];
        yield 'an invented name' => ['Possède une Golf de 2017 et un garage à Lyon'];
        yield 'a lost name' => ['Possède une voiture de 2017 et un garage'];
        yield 'longer than what it replaces' => ['Possède une Golf de 2017 et un garage très grand et très bien situé dans la ville'];
    }

    #[DataProvider('untrustedMerges')]
    public function testAMergeThatLosesOrInventsADetailIsRefused(string $text): void
    {
        $theme = $this->theme(['Possède une Golf de 2017', 'A un garage']);

        $this->integrator([['op' => 'merge', 'from' => [$this->id($theme, 0), $this->id($theme, 1)], 'text' => $text]])->integrate($theme, []);

        self::assertSame(['Possède une Golf de 2017', 'A un garage'], $this->contents($theme));
        self::assertSame([], $this->archived());
    }

    public function testAMergeThatKeepsEveryDetailKeepsTheMostRecentDay(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 grise', 'Possède une Golf de 2017 diesel']);
        $theme->getFacts()->first()->setObservedAt(new \DateTimeImmutable('2026-01-10'));
        $theme->getFacts()->last()->setObservedAt(new \DateTimeImmutable('2026-02-20'));
        $this->em->flush();

        $this->integrator([['op' => 'merge', 'from' => [$this->id($theme, 0), $this->id($theme, 1)], 'text' => 'Possède une Golf de 2017 grise diesel']])->integrate($theme, []);

        self::assertSame(['Possède une Golf de 2017 grise diesel'], $this->contents($theme));
        self::assertSame('2026-02-20', $theme->getFacts()->first()->getObservedAt()?->format('Y-m-d'));
        self::assertCount(2, $this->archived());
        self::assertSame(ArchiveReason::MERGED, $this->em->getRepository(MemoryFactArchive::class)->findAll()[0]->getReason());
    }

    public function testAFactIsInAtMostOneOperation(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 grise', 'Possède une Golf de 2017 diesel', 'Possède une Golf de 2017 neuve']);
        $ids = array_map(fn (int $i): int => $this->id($theme, $i), [0, 1, 2]);

        $this->integrator([
            ['op' => 'merge', 'from' => [$ids[0], $ids[1]], 'text' => 'Possède une Golf de 2017 grise diesel'],
            ['op' => 'merge', 'from' => [$ids[1], $ids[2]], 'text' => 'Possède une Golf de 2017 diesel neuve'],
        ])->integrate($theme, []);

        self::assertEqualsCanonicalizing(['Possède une Golf de 2017 grise diesel', 'Possède une Golf de 2017 neuve'], $this->contents($theme));
    }

    public function testAFactTheOtherSideAnchorsCannotBeDroppedToo(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 neuve', 'Possède une Golf de 2017 neuve en diesel']);
        [$a, $b] = [$this->id($theme, 0), $this->id($theme, 1)];

        $this->integrator([
            ['op' => 'drop', 'target' => $a, 'same_as' => [$b]],
            ['op' => 'drop', 'target' => $b, 'same_as' => [$a]],
        ])->integrate($theme, []);

        self::assertSame(['Possède une Golf de 2017 neuve en diesel'], $this->contents($theme));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>|null}>
     */
    public static function unusablePlans(): iterable
    {
        yield 'a breakdown' => [null];
        yield 'nothing to change' => [[]];
    }

    /**
     * @param list<array<string, mixed>>|null $plan
     */
    #[DataProvider('unusablePlans')]
    public function testWithoutAUsablePlanEverythingIsAddedAndNothingIsArchived(?array $plan): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 achetée neuve']);

        $this->integrator($plan)->integrate($theme, [$this->item('Roule en Golf de 2017 neuve'), $this->item('Habite à Nantes')]);

        self::assertSame(['Possède une Golf de 2017 achetée neuve', 'Roule en Golf de 2017 neuve', 'Habite à Nantes'], $this->contents($theme));
        self::assertSame([], $this->archived());
    }

    public function testNewFactsAreComparedWithEachOtherInAThemeThatHasNoFactYet(): void
    {
        $theme = $this->theme([]);

        $calls = $this->integrator([['op' => 'drop', 'target' => 'n2', 'same_as' => ['n1']]])->integrate($theme, [$this->item('Possède une Golf de 2017 neuve'), $this->item('Roule en Golf de 2017 neuve')]);

        self::assertSame(1, $calls);
        self::assertSame(['Possède une Golf de 2017 neuve'], $this->contents($theme));
        self::assertSame(['Roule en Golf de 2017 neuve'], $this->archived());
    }

    public function testALoneNewFactInAnEmptyThemeNeedsNoModel(): void
    {
        $theme = $this->theme([]);
        $llm = $this->createMock(MemoryLlm::class);
        $llm->expects($this->never())->method('integrateTheme');

        self::assertSame(0, $this->integrator(null, $llm)->integrate($theme, [$this->item('Possède une Golf')]));
        self::assertSame(['Possède une Golf'], $this->contents($theme));
    }

    public function testEachPrivacyLevelGetsItsOwnCallAndNeverSeesTheOther(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017']);
        $theme->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        $this->em->flush();
        $theme->addFact((new MemoryFact())->setContent('Habite à Nantes')->setPrivacy(PrivacyLevel::PRIVATE));
        $this->em->flush();

        $seen = [];
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('integrateTheme')->willReturnCallback(static function (string $name, array $existing) use (&$seen): array {
            $seen[] = array_values($existing);

            return [];
        });

        $calls = $this->integrator(null, $llm)->integrate($theme, [$this->item('Roule en Golf de 2017 neuve', PrivacyLevel::PUBLIC), $this->item('Aime Nantes la nuit', PrivacyLevel::PRIVATE)]);

        self::assertSame(2, $calls);
        self::assertCount(2, $seen);
        self::assertStringContainsString('Golf', $seen[0][0]);
        self::assertStringContainsString('Nantes', $seen[1][0]);
        self::assertCount(1, $seen[0]);
        self::assertCount(1, $seen[1]);
    }

    public function testAPrivateFactAPublicOneAlreadySaysIsNotAddedButTheReverseIsNot(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 achetée neuve']);
        $theme->getFacts()->first()->setPrivacy(PrivacyLevel::PUBLIC);
        $theme->addFact((new MemoryFact())->setContent('Habite à Nantes depuis 2020')->setPrivacy(PrivacyLevel::PRIVATE));
        $this->em->flush();

        $this->integrator(null)->integrate($theme, [
            $this->item('Possède une Golf de 2017', PrivacyLevel::PRIVATE),
            $this->item('Habite à Nantes', PrivacyLevel::PUBLIC),
        ]);

        // the private copy of a public fact adds nothing; a public one never vanishes into a private fact
        self::assertSame(['Possède une Golf de 2017 achetée neuve', 'Habite à Nantes depuis 2020', 'Habite à Nantes'], $this->contents($theme));
    }

    public function testAnInferredSouvenirBecomesAnInferredFactAndAStatedOneDoesNot(): void
    {
        $theme = $this->theme([]);
        $inferred = $this->item('Semble faire de la course à pied une habitude');
        $inferred[0]->setSource(\App\Enum\MemorySource::DREAMED);
        $stated = $this->item('Habite à Nantes');

        $this->integrator(null)->integrate($theme, [$inferred, $stated]);

        self::assertSame([true, false], array_values(array_map(static fn (MemoryFact $f): bool => $f->isDerived(), $theme->getFacts()->toArray())));
    }

    public function testAMergeIsInferredOnlyWhenEverythingItGathersWas(): void
    {
        $theme = $this->theme(['Possède une Golf de 2017 grise', 'Possède une Golf de 2017 diesel']);
        $theme->getFacts()->first()->setDerived(true);
        $this->em->flush();
        $ids = [$this->id($theme, 0), $this->id($theme, 1)];

        $this->integrator([['op' => 'merge', 'from' => $ids, 'text' => 'Possède une Golf de 2017 grise diesel']])->integrate($theme, []);

        self::assertFalse($theme->getFacts()->first()->isDerived());
    }

    public function testAThemeWithNoGroupOfResemblingFactsCostsNoCall(): void
    {
        $theme = $this->theme(['Possède une Golf', 'Habite à Nantes', 'Aime le café']);
        $llm = $this->createMock(MemoryLlm::class);
        $llm->expects($this->never())->method('integrateTheme');

        self::assertSame(0, $this->integrator(null, $llm)->integrate($theme, []));
    }

    public function testAThemeLongerThanTheModelSeesShowsTheFactsRelatedToTheNewOnesFirst(): void
    {
        $facts = [];

        for ($i = 1; $i <= 90; ++$i) {
            $facts[] = 'Possède l\'objet numéro '.$i;
        }

        $facts[] = 'Possède une Golf de 2017';
        $theme = $this->theme($facts);

        $shown = [];
        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('integrateTheme')->willReturnCallback(static function (string $name, array $existing) use (&$shown): array {
            $shown = array_values($existing);

            return [];
        });

        $this->integrator(null, $llm)->integrate($theme, [$this->item('Roule en Golf de 2017 neuve')]);

        self::assertCount(80, $shown);
        self::assertStringContainsString('Possède une Golf de 2017', implode("\n", $shown));
    }
}

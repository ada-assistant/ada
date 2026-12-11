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
use App\Enum\PrivacyLevel;
use App\Memory\FactSync;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The mechanism that makes consolidation a diff instead of "delete all, insert all" — without it,
 * the nightly pass would silently undo every privacy toggle a user set in /memory.
 */
final class FactSyncTest extends TestCase
{
    public function testAnUnchangedFactKeepsItsOwnRowAndPrivacy(): void
    {
        $theme = new MemoryTheme();
        $fact = (new MemoryFact())->setContent('Works at Acme')->setPrivacy(PrivacyLevel::PUBLIC);
        $theme->addFact($fact);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('remove');

        $diff = (new FactSync($em))->apply($theme, ['Works at Acme'], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(['kept' => 1, 'added' => 0, 'removed' => 0], $diff);
        // the row is untouched: same instance, same privacy — a user's own toggle survives a night
        // that merely re-emits the same fact
        self::assertTrue($theme->getFacts()->contains($fact));
        self::assertSame(PrivacyLevel::PUBLIC, $fact->getPrivacy());
    }

    public function testMatchingIsCaseAndWhitespaceInsensitive(): void
    {
        $theme = new MemoryTheme();
        $fact = (new MemoryFact())->setContent('Works   at Acme')->setPrivacy(PrivacyLevel::PUBLIC);
        $theme->addFact($fact);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('remove');

        $diff = (new FactSync($em))->apply($theme, ['  works at acme  '], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(['kept' => 1, 'added' => 0, 'removed' => 0], $diff);
        self::assertSame(PrivacyLevel::PUBLIC, $fact->getPrivacy());
    }

    public function testANewFactIsAddedAtTheGivenLevel(): void
    {
        $theme = new MemoryTheme();

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('remove');

        $diff = (new FactSync($em))->apply($theme, ['Is vegetarian'], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(['kept' => 0, 'added' => 1, 'removed' => 0], $diff);
        $facts = [...$theme->getFacts()];
        self::assertCount(1, $facts);
        self::assertSame('Is vegetarian', $facts[0]->getContent());
        self::assertSame(PrivacyLevel::PRIVATE, $facts[0]->getPrivacy());
    }

    public function testAFactAbsentFromTheTargetIsRemoved(): void
    {
        $theme = new MemoryTheme();
        $fact = (new MemoryFact())->setContent('Old fact');
        $theme->addFact($fact);

        $removed = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('remove')->willReturnCallback(static function (object $o) use (&$removed): void {
            $removed[] = $o;
        });

        $diff = (new FactSync($em))->apply($theme, [], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(['kept' => 0, 'added' => 0, 'removed' => 1], $diff);
        self::assertSame([$fact], $removed);
        self::assertFalse($theme->getFacts()->contains($fact));
    }

    /**
     * The single most destructive bug this class could have: a diff scoped to one privacy level
     * must never delete a fact of a different level, because that fact was never in its target
     * list to begin with — it was never shown to whoever produced that list.
     */
    public function testScopeProtectsFactsOfAnotherLevelFromDeletion(): void
    {
        $theme = new MemoryTheme();
        $publicFact = (new MemoryFact())->setContent('Public fact')->setPrivacy(PrivacyLevel::PUBLIC);
        $privateFact = (new MemoryFact())->setContent('Private fact')->setPrivacy(PrivacyLevel::PRIVATE);
        $theme->addFact($publicFact);
        $theme->addFact($privateFact);

        $removed = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('remove')->willReturnCallback(static function (object $o) use (&$removed): void {
            $removed[] = $o;
        });

        // an empty PUBLIC-only target: without scoping, this would look like both facts were
        // dropped and delete the private one too
        $diff = (new FactSync($em))->apply($theme, [], PrivacyLevel::PUBLIC, [PrivacyLevel::PUBLIC]);

        self::assertSame([$publicFact], $removed, 'only the in-scope fact may ever be passed to remove()');

        self::assertSame(['kept' => 0, 'added' => 0, 'removed' => 1], $diff);
        self::assertTrue($theme->getFacts()->contains($privateFact), 'the private fact must survive a PUBLIC-scoped diff');
        self::assertFalse($theme->getFacts()->contains($publicFact));
    }

    public function testBlankLinesAreDropped(): void
    {
        $theme = new MemoryTheme();

        $diff = (new FactSync($this->createStub(EntityManagerInterface::class)))
            ->apply($theme, ['', '  ', 'A real fact', ''], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(1, $diff['added']);
        self::assertCount(1, $theme->getFacts());
    }

    public function testDuplicateLinesInTheTargetCollapseToOne(): void
    {
        $theme = new MemoryTheme();

        $diff = (new FactSync($this->createStub(EntityManagerInterface::class)))
            ->apply($theme, ['Drinks tea', 'drinks   tea', 'Drinks tea'], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(1, $diff['added']);
        self::assertCount(1, $theme->getFacts());
    }

    public function testReorderingTheTargetTouchesNothing(): void
    {
        $theme = new MemoryTheme();
        $a = (new MemoryFact())->setContent('A');
        $b = (new MemoryFact())->setContent('B');
        $theme->addFact($a);
        $theme->addFact($b);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('remove');

        $diff = (new FactSync($em))->apply($theme, ['B', 'A'], PrivacyLevel::PRIVATE, PrivacyLevel::cases());

        self::assertSame(['kept' => 2, 'added' => 0, 'removed' => 0], $diff);
        self::assertTrue($theme->getFacts()->contains($a));
        self::assertTrue($theme->getFacts()->contains($b));
    }

    public function testWordsTreatASpelledOutNumberAsItsDigit(): void
    {
        self::assertSame(FactSync::words('A une fille de 2 ans'), FactSync::words('A une fille de deux ans'));
        self::assertSame(['fille', '2', 'ans'], FactSync::words('A une fille de 2 ans'));
    }

    /** a fact is a sentence: its articles, prepositions and pronouns say nothing about what it is about */
    public function testWordsKeepOnlyTheContentWordsButNeverDropANegation(): void
    {
        self::assertSame(['seat', 'ateca', 'utilise', 'trajets'], FactSync::words("A une Seat Ateca qu'il utilise pour ses trajets"));
        self::assertSame(['aime', 'pas', 'café'], FactSync::words("N'aime pas le café"));
        self::assertContains('une', FactSync::words('A une fille', false));
    }

    public function testCoversNeedsEveryContentWordAndAtLeastOne(): void
    {
        self::assertTrue(FactSync::covers(FactSync::words('A une fille de 2 ans'), FactSync::words('A une fille')));
        self::assertTrue(FactSync::covers(FactSync::words('Possède une Seat Ateca achetée en 2023 pour les trajets du quotidien'), FactSync::words('Possède une Seat Ateca')));
        self::assertFalse(FactSync::covers(FactSync::words('A une fille de 2 ans'), FactSync::words('A une fille de 9 ans')));
        self::assertFalse(FactSync::covers(FactSync::words('Aime le café'), FactSync::words("N'aime pas le café")));
        self::assertFalse(FactSync::covers(FactSync::words('Possède une Seat Ateca'), FactSync::words('Fait réviser sa Seat Ateca chez Midas')));
        self::assertFalse(FactSync::covers(FactSync::words('Possède une Seat'), FactSync::words('A une')));
    }

    public function testSameSubjectAcceptsOneWordAndContainment(): void
    {
        self::assertTrue(FactSync::sameSubject('Golf', 'Volkswagen Golf'));
        self::assertTrue(FactSync::sameSubject('symfony', 'Symfony'));
        self::assertTrue(FactSync::sameSubject('A', 'a'));
        self::assertFalse(FactSync::sameSubject('Le Mans', 'Le Havre'));
        self::assertFalse(FactSync::sameSubject('Seat Ateca', 'Seat Ibiza'));
        self::assertFalse(FactSync::sameSubject('', 'Golf'));
    }

    public function testProperNounsSkipTheSentenceOpenerAndStopAtTheFirstLowercaseWord(): void
    {
        self::assertSame('Seat Ateca', FactSync::properNouns('Possède une Seat Ateca depuis 2019'));
        self::assertSame('Lightroom', FactSync::properNouns('Utilise Lightroom sur macOS'));
        self::assertSame('Canon 850D', FactSync::properNouns('Utilise un Canon 850D'));
        self::assertNull(FactSync::properNouns('A une fille'));
        self::assertNull(FactSync::properNouns('Lightroom'));
    }
}

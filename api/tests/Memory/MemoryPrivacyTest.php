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
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\PrivacyLevel;
use App\Factory\UserFactory;
use App\Memory\MemoryPin;
use App\Memory\UserMemoryProvider;
use App\Privacy\PrivacyPolicy;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Tool\Memory\MemoryReadTool;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The central test of the privacy chantier: end to end, against a real database, both consumers a
 * chat turn actually reaches — the inline `# Memory` section (UserMemoryProvider) and the
 * memory_read tool — must agree on what a PUBLIC tier may never see: a private fact's text, and
 * the very name of a theme with no public fact in it.
 */
#[ResetDatabase]
final class MemoryPrivacyTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array{User, Conversation}
     */
    private function fixture(): array
    {
        $user = UserFactory::createOne();
        $conversation = (new Conversation())->setOwner($user);
        $this->em->persist($conversation);

        // a mixed theme: one fact each side of the line
        $health = (new MemoryTheme())->setOwner($user)->setName('Health');
        $health->addFact((new MemoryFact())->setContent('Runs 5k twice a week')->setPrivacy(PrivacyLevel::PUBLIC));
        $health->addFact((new MemoryFact())->setContent('Undergoing treatment for anxiety')->setPrivacy(PrivacyLevel::PRIVATE));
        // the public summary is written from the public facts only — the one a public tier may read
        $health->writeSummaries('Runs 5k twice a week and is undergoing treatment for anxiety.', 'Runs 5k twice a week.');
        $this->em->persist($health);

        // a theme entirely private — must be invisible as a whole to a PUBLIC tier, name included
        $therapy = (new MemoryTheme())->setOwner($user)->setName('Therapy notes');
        $therapy->addFact((new MemoryFact())->setContent('Sees a therapist on Tuesdays')->setPrivacy(PrivacyLevel::PRIVATE));
        $therapy->writeSummaries('Sees a therapist on Tuesdays.', null);
        $this->em->persist($therapy);

        $this->em->flush();

        return [$user, $conversation];
    }

    private function tiers(PrivacyLevel $tierPrivacy): ConfiguredTiers
    {
        return new ConfiguredTiers(['current' => [
            'label' => 'Current', 'description' => '', 'platform' => 'p', 'model' => 'm',
            'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
            'privacy' => $tierPrivacy->value, 'inline_memory' => true, 'vision' => false,
        ]]);
    }

    private function privacyPolicy(ConversationContext $context, PrivacyLevel $tierPrivacy): PrivacyPolicy
    {
        return new PrivacyPolicy($context, new SubagentScope(), $this->tiers($tierPrivacy));
    }

    private function provider(ConversationContext $context, PrivacyLevel $tierPrivacy): UserMemoryProvider
    {
        return new UserMemoryProvider(
            $this->createStub(Security::class),
            $context,
            $this->privacyPolicy($context, $tierPrivacy),
            new MemoryPin(),
            new ActiveTierResolver($context, new SubagentScope(), $this->tiers($tierPrivacy)),
            self::getContainer()->get(MemoryRepository::class),
            self::getContainer()->get(MemoryThemeRepository::class),
            self::getContainer()->get(MemoryFactRepository::class),
        );
    }

    private function readTool(ConversationContext $context, PrivacyPolicy $policy): MemoryReadTool
    {
        return new MemoryReadTool(
            $context,
            $policy,
            self::getContainer()->get(MemoryThemeRepository::class),
            self::getContainer()->get(MemoryFactRepository::class),
            self::getContainer()->get(MemoryRepository::class),
        );
    }

    public function testAPublicTierNeverRendersAPrivateFactOrAPrivateOnlyThemeName(): void
    {
        [, $conversation] = $this->fixture();

        $context = new ConversationContext();
        $context->set($conversation);
        $provider = $this->provider($context, PrivacyLevel::PUBLIC);

        $result = $provider->load(new Input('gpt', new MessageBag()));
        self::assertCount(1, $result);
        $block = $result[0]->getContent();

        self::assertStringContainsString('Runs 5k twice a week', $block);
        self::assertStringNotContainsString('anxiety', $block);
        self::assertStringNotContainsString('Therapy notes', $block);
        self::assertStringNotContainsString('therapist', $block);
    }

    /**
     * Fail closed: a theme whose public summary was dropped (a fact just changed level) is named
     * and nothing more — never rendered from the summary that covers private facts.
     */
    public function testAPublicTierSeesOnlyTheNameWhenThePublicSummaryIsMissing(): void
    {
        [$user, $conversation] = $this->fixture();
        $health = self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($user, 'Health');
        $health->factsChanged(false);
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);

        $block = $this->provider($context, PrivacyLevel::PUBLIC)->load(new Input('gpt', new MessageBag()))[0]->getContent();

        self::assertStringContainsString('Other themes: Health.', $block);
        self::assertStringNotContainsString('anxiety', $block);
        self::assertStringNotContainsString('Runs 5k', $block);
    }

    public function testAPrivateTierRendersEverything(): void
    {
        [, $conversation] = $this->fixture();

        $context = new ConversationContext();
        $context->set($conversation);
        $provider = $this->provider($context, PrivacyLevel::PRIVATE);

        $result = $provider->load(new Input('gpt', new MessageBag()));
        self::assertCount(1, $result);
        $block = $result[0]->getContent();

        self::assertStringContainsString('Runs 5k twice a week', $block);
        self::assertStringContainsString('anxiety', $block);
        self::assertStringContainsString('Therapy notes', $block);
        self::assertStringContainsString('therapist', $block);
    }

    public function testMemoryReadOnAPrivateOnlyThemeReportsNotFoundUnderAPublicTier(): void
    {
        [, $conversation] = $this->fixture();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PUBLIC));

        /** @var array<string, mixed> $data */
        $data = json_decode(($tool)('Therapy notes'), true);

        self::assertFalse($data['found']);
        self::assertNotContains('Therapy notes', $data['known_themes'], 'the hidden theme must not be named as a hint either');
    }

    public function testMemoryReadServesTheNoteWrittenForTheTierAndOnlyThatOne(): void
    {
        [$user, $conversation] = $this->fixture();
        $health = self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($user, 'Health');
        $health->writeSynthesis('Runs 5k twice a week and is treated for anxiety.', 'Runs 5k twice a week.');
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);

        /** @var array<string, mixed> $public */
        $public = json_decode(($this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PUBLIC)))('Health'), true);
        /** @var array<string, mixed> $private */
        $private = json_decode(($this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE)))('Health'), true);

        self::assertSame('Runs 5k twice a week.', $public['synthesis']);
        self::assertStringNotContainsString('anxiety', (string) json_encode($public));
        self::assertSame('Runs 5k twice a week and is treated for anxiety.', $private['synthesis']);
        // a note replaces the facts: they are listed only when asked for
        self::assertArrayNotHasKey('facts', $public);
        self::assertArrayNotHasKey('facts', $private);
    }

    public function testMemoryReadListsTheFactsWhenAskedForOrWhenTheNoteIsMissingOrStale(): void
    {
        [$user, $conversation] = $this->fixture();
        $health = self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($user, 'Health');
        $health->getFacts()->first()->setObservedAt(new \DateTimeImmutable('2026-03-12'));
        $health->writeSynthesis('A note.', 'A public note.');
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE));

        /** @var array<string, mixed> $asked */
        $asked = json_decode(($tool)('Health', true), true);
        self::assertSame('A note.', $asked['synthesis']);
        self::assertSame(['(2026-03) Runs 5k twice a week', 'Undergoing treatment for anxiety'], $asked['facts']);

        // a fact changed: the note may describe what is no longer true, so it is not served at all
        $health->factsChanged(false);
        $this->em->flush();

        /** @var array<string, mixed> $stale */
        $stale = json_decode(($tool)('Health'), true);
        self::assertArrayNotHasKey('synthesis', $stale);
        self::assertSame(['(2026-03) Runs 5k twice a week', 'Undergoing treatment for anxiety'], $stale['facts']);
    }

    public function testMemoryReadMarksAnInferredFact(): void
    {
        [$user, $conversation] = $this->fixture();
        $health = self::getContainer()->get(MemoryThemeRepository::class)->findOneByOwnerAndName($user, 'Health');
        $health->getFacts()->first()->setDerived(true);
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);

        /** @var array<string, mixed> $data */
        $data = json_decode(($this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE)))('Health'), true);

        self::assertSame(['(inferred) Runs 5k twice a week', 'Undergoing treatment for anxiety'], $data['facts']);
    }

    public function testMemoryReadOnAMixedThemeUnderAPublicTierOmitsThePrivateFact(): void
    {
        [, $conversation] = $this->fixture();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PUBLIC));

        /** @var array<string, mixed> $data */
        $data = json_decode(($tool)('Health'), true);

        self::assertTrue($data['found']);
        self::assertSame(['Runs 5k twice a week'], $data['facts']);
        self::assertSame('Runs 5k twice a week.', $data['summary']);
        self::assertStringNotContainsString('anxiety', (string) json_encode($data));
    }

    public function testMemoryReadWithSeveralNamesReturnsEachReadableOneAndNamesTheRest(): void
    {
        [, $conversation] = $this->fixture();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PUBLIC));

        /** @var array<string, mixed> $data */
        $data = json_decode(($tool)('Health, Therapy notes, Nope'), true);

        self::assertSame(['Health'], array_column($data['themes'], 'theme'));
        self::assertSame(['Runs 5k twice a week'], $data['themes'][0]['facts']);
        self::assertSame(['Therapy notes', 'Nope'], $data['not_found']);
        self::assertArrayNotHasKey('known_themes', $data);
        self::assertStringNotContainsString('anxiety', (string) json_encode($data));

        $private = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE));
        /** @var array<string, mixed> $data */
        $data = json_decode(($private)('health,therapy notes'), true);
        self::assertSame(['Health', 'Therapy notes'], array_column($data['themes'], 'theme'));
        self::assertSame([], $data['not_found']);

        /** @var array<string, mixed> $data */
        $data = json_decode(($tool)('Nope, Therapy notes'), true);
        self::assertSame([], $data['themes']);
        self::assertSame(['Health'], $data['known_themes']);
    }

    public function testMemoryReadCapsTheNamesOfOneCallAndResolvesANameCarryingAComma(): void
    {
        [$user, $conversation] = $this->fixture();
        $family = (new MemoryTheme())->setOwner($user)->setName('Family, friends');
        $family->addFact((new MemoryFact())->setContent('Has two sisters'));
        $this->em->persist($family);
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE));

        /** @var array<string, mixed> $data */
        $data = json_decode(($tool)('Family, friends'), true);
        self::assertTrue($data['found']);
        self::assertSame(['Has two sisters'], $data['facts']);

        /** @var array<string, mixed> $data */
        $data = json_decode(($tool)(implode(', ', [...array_map(static fn (int $i): string => 'n'.$i, range(1, 10)), 'Health'])), true);
        self::assertSame([], $data['themes']);
        self::assertTrue($data['truncated']);
        self::assertCount(10, $data['not_found']);
    }

    public function testMemoryReadSharesOneBudgetAcrossSeveralThemes(): void
    {
        [$user, $conversation] = $this->fixture();
        foreach (['Big one', 'Big two'] as $name) {
            $theme = (new MemoryTheme())->setOwner($user)->setName($name);
            for ($i = 0; $i < 60; ++$i) {
                $theme->addFact((new MemoryFact())->setContent($name.' fact '.$i.' '.str_repeat('x', 100)));
            }
            $this->em->persist($theme);
        }
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE));

        $raw = ($tool)('Big one, Big two');
        /** @var array<string, mixed> $data */
        $data = json_decode($raw, true);

        self::assertLessThan(10_000, \strlen($raw));
        self::assertSame(['Big one', 'Big two'], array_column($data['themes'], 'theme'));
        self::assertCount(60, $data['themes'][0]['facts']);
        self::assertTrue($data['themes'][1]['truncated']);
        self::assertLessThan(60, \count($data['themes'][1]['facts']));
    }

    public function testMemoryReadWithNoArgumentUnderAPublicTierListsOnlyReadableThemesAndInbox(): void
    {
        [$user, $conversation] = $this->fixture();

        $this->em->persist((new Memory())->setOwner($user)->setContent('Prefers tea')->setPrivacy(PrivacyLevel::PUBLIC));
        $this->em->persist((new Memory())->setOwner($user)->setContent('Considering a divorce')->setPrivacy(PrivacyLevel::PRIVATE));
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PUBLIC));

        /** @var array{themes: list<array{theme: string, summary: ?string, facts: list<string>}>, recently_noted: list<string>} $data */
        $data = json_decode(($tool)(), true);

        $names = array_column($data['themes'], 'theme');
        self::assertContains('Health', $names);
        self::assertNotContains('Therapy notes', $names);

        self::assertStringNotContainsString('anxiety', (string) json_encode($data['themes'][array_search('Health', $names, true)]));

        self::assertContains('Prefers tea', $data['recently_noted']);
        self::assertNotContains('Considering a divorce', $data['recently_noted']);
    }

    public function testMemoryReadWithNoArgumentUnderAPrivateTierSeesEverything(): void
    {
        [$user, $conversation] = $this->fixture();
        $this->em->persist((new Memory())->setOwner($user)->setContent('Considering a divorce')->setPrivacy(PrivacyLevel::PRIVATE));
        $this->em->flush();

        $context = new ConversationContext();
        $context->set($conversation);
        $tool = $this->readTool($context, $this->privacyPolicy($context, PrivacyLevel::PRIVATE));

        /** @var array{themes: list<array{theme: string, summary: ?string, facts: list<string>}>, recently_noted: list<string>} $data */
        $data = json_decode(($tool)(), true);

        self::assertContains('Therapy notes', array_column($data['themes'], 'theme'));
        self::assertContains('Considering a divorce', $data['recently_noted']);
    }
}

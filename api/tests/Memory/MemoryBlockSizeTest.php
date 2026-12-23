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
use App\Ai\InputProcessor\UserMemoryInputProcessor;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Memory\MemoryPin;
use App\Memory\UserMemoryProvider;
use App\Privacy\PrivacyPolicy;
use App\Repository\MemoryFactRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * The size ratchet on the memory section, and the reason it does not live in PromptBudgetTest:
 * PromptBudgetReporter::assemble() builds an Input with no ConversationContext and no authenticated
 * Security user, so UserMemoryProvider::load() returns [] and "# Memory" is structurally absent from
 * the report's sections. The heaviest single block of the prompt is invisible to that ratchet.
 *
 * The worst case is no longer "every theme rendered in full" — only a budget-fitting prefix of
 * theme summaries is ever rendered, the rest is a name in the "Other themes" list, and the inbox never
 * appears here at all (see UserMemoryProvider::flatBlock()'s docblock). The worst case is therefore
 * one theme filled to the brim of max_chars, plus every other configured theme's name.
 *
 * Lowering these numbers is welcome; raising one asks for a reason in the commit message.
 */
final class MemoryBlockSizeTest extends TestCase
{
    // deliberately large — the point is that the block stays bounded relative to whatever
    // max_chars is configured to, not tied to the smaller default that ships in the configuration
    private const int MAX_CHARS = 4_000;
    private const int MAX_THEMES = 30;

    private static int $themeIdSeq = 0;

    /**
     * One theme rendered up to max_chars, plus the "Other themes" notice naming the rest — at most
     * 100 chars (the name column's length) per remaining theme.
     */
    public function testTheKnowledgeBlockCannotExceedTheCharBudget(): void
    {
        $block = $this->render($this->worstCase(), withSummary: false);

        self::assertLessThan(self::MAX_CHARS + 3_300, mb_strlen($block));
    }

    public function testTheWholeMemorySectionStaysUnderItsCeiling(): void
    {
        // knowledge block (max_chars + the "Other themes" notice) + summary (2000) + the
        // processor's own preamble
        self::assertLessThan(self::MAX_CHARS + 5_700, mb_strlen($this->render($this->worstCase(), withSummary: true)));
    }

    /**
     * The worst case the caps allow: one theme large enough to fill max_chars on its own, plus
     * max_themes - 1 siblings with the longest possible name, none of which render — only list.
     *
     * @return array{list<MemoryTheme>, list<Memory>}
     */
    private function worstCase(): array
    {
        $owner = new User();

        $themes = [$this->theme($owner, 'oldest', str_repeat('c', self::MAX_CHARS))];
        for ($i = 1; $i < self::MAX_THEMES; ++$i) {
            $themes[] = $this->theme($owner, str_repeat('n', 100), 'irrelevant, never rendered');
        }

        // the inbox no longer appears in the block at all, however large — kept here only to
        // confirm that a full one still doesn't move the ceiling
        $memories = [];
        for ($i = 0; $i < 40; ++$i) {
            $memories[] = (new Memory())->setOwner($owner)->setContent(str_repeat('m', 200));
        }

        return [$themes, $memories];
    }

    private function theme(User $owner, string $name, string $factContent): MemoryTheme
    {
        $theme = (new MemoryTheme())->setOwner($owner)->setName($name);
        (new \ReflectionProperty(MemoryTheme::class, 'id'))->setValue($theme, ++self::$themeIdSeq);
        $theme->addFact((new MemoryFact())->setContent($factContent));
        $theme->writeSummaries($factContent, $factContent);

        return $theme;
    }

    /**
     * @param array{list<MemoryTheme>, list<Memory>} $fixture
     */
    private function render(array $fixture, bool $withSummary): string
    {
        [$themes, $memories] = $fixture;
        $owner = new User();

        $memoryRepository = $this->createStub(MemoryRepository::class);
        $memoryRepository->method('findByOwner')->willReturn($memories);
        $memoryRepository->method('countByOwner')->willReturn(\count($memories));

        $themeRepository = $this->createStub(MemoryThemeRepository::class);
        $themeRepository->method('findByOwner')->willReturn($themes);

        $facts = [];
        foreach ($themes as $theme) {
            foreach ($theme->getFacts() as $fact) {
                $facts[] = $fact;
            }
        }
        $factRepository = $this->createStub(MemoryFactRepository::class);
        $factRepository->method('findByOwner')->willReturn($facts);

        $conversation = (new Conversation())->setOwner($owner);
        if ($withSummary) {
            $conversation->setSummary(str_repeat('s', 5_000));
        }

        $context = new ConversationContext();
        $context->set($conversation);

        $configuredTiers = new ConfiguredTiers([
            'default' => [
                'label' => 'Default', 'description' => '', 'platform' => 'p', 'model' => 'm',
                'options' => [], 'quota_multiplier' => 1.0, 'is_default' => true, 'reasoning' => null,
                'privacy' => 'private', 'inline_memory' => true, 'vision' => false,
            ],
        ]);

        $provider = new UserMemoryProvider(
            $this->createStub(\Symfony\Bundle\SecurityBundle\Security::class),
            $context,
            new PrivacyPolicy($context, new SubagentScope(), $configuredTiers),
            new MemoryPin(),
            new ActiveTierResolver($context, new SubagentScope(), $configuredTiers),
            $memoryRepository,
            $themeRepository,
            $factRepository,
            maxSouvenirs: 40,
            maxChars: self::MAX_CHARS,
        );

        if (!$withSummary) {
            $loaded = $provider->load(new Input('gpt', new MessageBag()));

            return [] === $loaded ? '' : $loaded[0]->getContent();
        }

        // measured through the processor so the preamble it wraps the block in is counted too
        $input = new Input('gpt', new MessageBag(Message::forSystem('.')));
        (new UserMemoryInputProcessor(new ConversationContext(), $provider))->processInput($input);

        return (string) $input->getMessageBag()->getSystemMessage()?->getContent();
    }
}

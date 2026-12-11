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

namespace App\Tests\Ai\Tier;

use App\Ai\Tier\ConfiguredTiers;
use PHPUnit\Framework\TestCase;

final class ConfiguredTiersTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: array<string, array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}>|null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool, inline_memory: bool, vision: bool, context_budget_tokens?: int|null}
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'platform' => 'mistral',
            'model' => 'mistral-small-latest',
            'options' => [],
            'reasoning' => null,
            'privacy' => 'public',
            'label' => 'Fast',
            'description' => 'Quick answers',
            'quota_multiplier' => 1.0,
            'is_default' => false,
            'inline_memory' => true,
            'vision' => false,
        ], $overrides);
    }

    public function testAllReturnsTiersInDeclarationOrder(): void
    {
        // input order is scrambled on purpose: all() must preserve it, not sort it
        $tiers = new ConfiguredTiers([
            'raisonnement' => $this->row(),
            'rapide' => $this->row(['is_default' => true]),
        ]);

        self::assertSame(['raisonnement', 'rapide'], array_map(static fn ($t) => $t->name, $tiers->all()));
    }

    public function testAllReturnsEmptyWhenNothingConfigured(): void
    {
        self::assertSame([], (new ConfiguredTiers([]))->all());
    }

    public function testGetReturnsTheFullValueObject(): void
    {
        $tiers = new ConfiguredTiers([
            'rapide' => $this->row([
                'platform' => 'scaleway',
                'model' => 'mistral-small-3.2',
                'options' => ['temperature' => 0.3],
                'label' => 'Rapide',
                'description' => 'Réponses instantanées',
                'quota_multiplier' => 2.0,
                'is_default' => true,
            ]),
        ]);

        $tier = $tiers->get('rapide');

        self::assertNotNull($tier);
        self::assertSame('rapide', $tier->name);
        self::assertSame('Rapide', $tier->label);
        self::assertSame('Réponses instantanées', $tier->description);
        self::assertSame('scaleway', $tier->platform);
        self::assertSame('mistral-small-3.2', $tier->model);
        self::assertSame(['temperature' => 0.3], $tier->options);
        self::assertSame(2.0, $tier->quotaMultiplier);
        self::assertTrue($tier->isDefault);
    }

    public function testVisionIsOffUnlessTheRowSaysSo(): void
    {
        $row = $this->row();
        // a container compiled before the key existed carries no "vision" at all
        unset($row['vision']);

        // @phpstan-ignore argument.type (the stale row is the point of the test)
        $tiers = new ConfiguredTiers(['blind' => $row, 'seer' => $this->row(['vision' => true])]);

        self::assertFalse($tiers->get('blind')?->vision);
        self::assertTrue($tiers->get('seer')?->vision);
    }

    public function testGetReturnsNullForAnUnknownName(): void
    {
        self::assertNull((new ConfiguredTiers([]))->get('unknown'));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}
     */
    private function mode(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Mode',
            'description' => '',
            'options' => [],
            'is_internal' => false,
            'is_default' => false,
        ], $overrides);
    }

    private function reasoningTier(): ConfiguredTiers
    {
        return new ConfiguredTiers([
            'expert' => $this->row([
                'is_default' => true,
                'reasoning' => [
                    'off' => $this->mode(['label' => 'Off', 'options' => ['reasoning_effort' => 'none'], 'is_internal' => true]),
                    'deep' => $this->mode(['label' => 'Deep', 'description' => 'Slowest', 'options' => ['reasoning_effort' => 'high']]),
                ],
            ]),
        ]);
    }

    public function testReasoningModesAreBuiltFromTheRowInDeclarationOrder(): void
    {
        $reasoning = $this->reasoningTier()->get('expert')?->reasoning;

        self::assertNotNull($reasoning);
        self::assertSame(['off', 'deep'], array_map(static fn ($m) => $m->name, $reasoning->all()));

        $deep = $reasoning->get('deep');
        self::assertNotNull($deep);
        self::assertSame('Deep', $deep->label);
        self::assertSame('Slowest', $deep->description);
        self::assertSame(['reasoning_effort' => 'high'], $deep->options);
        self::assertFalse($deep->isInternal);
        self::assertTrue($reasoning->get('off')?->isInternal);
    }

    public function testTheFirstDeclaredModeIsTheDefault(): void
    {
        $reasoning = $this->reasoningTier()->get('expert')?->reasoning;

        self::assertNotNull($reasoning);
        self::assertSame('off', $reasoning->default()->name);
        self::assertSame('deep', $reasoning->resolve('deep')->name);
        // null, empty or a mode removed since all fall back to the default
        self::assertSame('off', $reasoning->resolve(null)->name);
        self::assertSame('off', $reasoning->resolve('')->name);
        self::assertSame('off', $reasoning->resolve('gone')->name);
        self::assertNull($reasoning->get('gone'));
    }

    public function testAFlaggedModeIsTheDefaultWhateverItsPosition(): void
    {
        $reasoning = (new ConfiguredTiers([
            'expert' => $this->row([
                'is_default' => true,
                'reasoning' => [
                    'off' => $this->mode(['is_internal' => true]),
                    'balanced' => $this->mode(['is_default' => true]),
                    'deep' => $this->mode(),
                ],
            ]),
        ]))->get('expert')?->reasoning;

        self::assertNotNull($reasoning);
        self::assertSame('balanced', $reasoning->default()->name);
        self::assertSame('balanced', $reasoning->resolve(null)->name);
        self::assertSame('off', $reasoning->internal()->name);
        self::assertSame(['off', 'balanced', 'deep'], array_map(static fn ($m) => $m->name, $reasoning->all()));
    }

    public function testTheInternalModeIsTheFlaggedOneNotTheDefault(): void
    {
        // "deep" is declared first (so it is the default) but "quick" carries the flag
        $tiers = new ConfiguredTiers([
            'expert' => $this->row([
                'is_default' => true,
                'reasoning' => [
                    'deep' => $this->mode(['options' => ['reasoning_effort' => 'high']]),
                    'quick' => $this->mode(['options' => ['reasoning_effort' => 'none'], 'is_internal' => true]),
                ],
            ]),
        ]);

        $reasoning = $tiers->get('expert')?->reasoning;

        self::assertNotNull($reasoning);
        self::assertSame('deep', $reasoning->default()->name);
        self::assertSame('quick', $reasoning->internal()->name);
    }

    public function testTheInternalModeFallsBackToTheDefaultWhenNoneIsFlagged(): void
    {
        // AdaConfig always flags one; this covers a container compiled before the flag existed
        $tiers = new ConfiguredTiers([
            'expert' => $this->row([
                'is_default' => true,
                'reasoning' => ['deep' => $this->mode(), 'quick' => $this->mode()],
            ]),
        ]);

        self::assertSame('deep', $tiers->get('expert')?->reasoning?->internal()->name);
    }

    public function testASingleDeclaredModeIsNotSelectable(): void
    {
        // it always applies, so there is nothing for the user to pick
        $tiers = new ConfiguredTiers([
            'expert' => $this->row(['is_default' => true, 'reasoning' => ['deep' => $this->mode(['is_internal' => true])]]),
        ]);

        self::assertFalse($tiers->get('expert')?->reasoning?->isSelectable());
        self::assertTrue($this->reasoningTier()->get('expert')?->reasoning?->isSelectable());
    }

    public function testReasoningIsNullWhenTheModelDeclaresNone(): void
    {
        $tiers = new ConfiguredTiers(['rapide' => $this->row(['is_default' => true])]);

        self::assertNull($tiers->get('rapide')?->reasoning);
    }

    public function testResolveReturnsTheNamedTier(): void
    {
        $tiers = new ConfiguredTiers([
            'rapide' => $this->row(['is_default' => true]),
            'raisonnement' => $this->row(),
        ]);

        self::assertSame('raisonnement', $tiers->resolve('raisonnement')->name);
    }

    public function testResolveFallsBackToTheDefaultForNullEmptyOrUnknown(): void
    {
        $tiers = new ConfiguredTiers([
            'raisonnement' => $this->row(),
            'rapide' => $this->row(['is_default' => true]),
        ]);

        self::assertSame('rapide', $tiers->resolve(null)->name);
        self::assertSame('rapide', $tiers->resolve('')->name);
        self::assertSame('rapide', $tiers->resolve('gone')->name);
    }

    public function testDefaultThrowsWhenNothingIsConfigured(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('config.json');

        (new ConfiguredTiers([]))->default();
    }

    public function testResolveThrowsWhenNothingIsConfigured(): void
    {
        $this->expectException(\RuntimeException::class);

        (new ConfiguredTiers([]))->resolve('anything');
    }

    public function testATierCarriesItsModelsContextBudget(): void
    {
        $tiers = new ConfiguredTiers([
            'expert' => $this->row(['is_default' => true, 'context_budget_tokens' => 100000]),
            'fast' => $this->row(),
        ]);

        self::assertSame(100000, $tiers->get('expert')?->contextBudgetTokens);
        self::assertNull($tiers->get('fast')?->contextBudgetTokens);
    }
}

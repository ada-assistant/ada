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

namespace App\Tool\Support;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

final class SetupAwareToolRegistry implements ResetInterface
{
    /** @var array<class-string, SetupAwareToolInterface> */
    private array $byClass = [];

    /** @var array<string, SetupAwareToolInterface> */
    private array $byKey = [];

    /** @var array<int, bool> keyed by spl_object_id() */
    private array $isSetUpCache = [];

    /**
     * @param iterable<SetupAwareToolInterface> $tools
     */
    public function __construct(
        #[AutowireIterator('app.setup_aware_tool')]
        iterable $tools,
    ) {
        foreach ($tools as $tool) {
            $this->byClass[$tool::class] = $tool;
            $this->byKey[$tool->setupKey()] = $tool;
        }
    }

    // non-managed classes (core tools) are always allowed; managed ones only when set up
    public function isClassAllowed(string $class): bool
    {
        if (!isset($this->byClass[$class])) {
            return true;
        }

        return $this->isSetUp($this->byClass[$class]);
    }

    // whether this class's exposure depends on setup at all — regardless of whether it currently
    // passes. Used to sort a setup-gated tool after the ones that are never gated, so the always-on
    // tool block stays a stable prefix across users instead of interleaving alphabetically
    public function isClassSetupAware(string $class): bool
    {
        return isset($this->byClass[$class]);
    }

    // a skill with no matching managed tool is treated as not set up
    public function isSkillSetUp(string $skillId): bool
    {
        if (!isset($this->byKey[$skillId])) {
            return false;
        }

        return $this->isSetUp($this->byKey[$skillId]);
    }

    private function isSetUp(SetupAwareToolInterface $tool): bool
    {
        $id = spl_object_id($tool);

        return $this->isSetUpCache[$id] ??= $tool->isSetUp();
    }

    public function reset(): void
    {
        $this->isSetUpCache = [];
    }
}

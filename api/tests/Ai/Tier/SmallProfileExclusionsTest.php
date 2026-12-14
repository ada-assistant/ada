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

use App\Ai\Debug\PromptBudgetReporter;
use App\Config\AdaConfig;
use App\Tool\Skill\SkillCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The `small` profile's exclusions are names in AdaConfig, checked nowhere else: a misspelled one would
 * exclude nothing, and half of a skill's tools would leave its playbook naming tools the model cannot see.
 */
final class SmallProfileExclusionsTest extends KernelTestCase
{
    public function testEveryExcludedToolExists(): void
    {
        self::bootKernel();
        $reporter = self::getContainer()->get(PromptBudgetReporter::class);
        self::assertInstanceOf(PromptBudgetReporter::class, $reporter);
        $known = $reporter->allToolNames();

        foreach (AdaConfig::PROFILES['small']['exclude_tools'] as $tool) {
            self::assertContains($tool, $known, \sprintf('The small profile excludes "%s", which is not a registered tool.', $tool));
        }
    }

    public function testNoSkillIsLeftWithSomeOfItsToolsExcluded(): void
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(SkillCatalog::class);
        self::assertInstanceOf(SkillCatalog::class, $catalog);
        $excluded = AdaConfig::PROFILES['small']['exclude_tools'];

        foreach ($catalog->all() as $skill) {
            $hit = array_intersect($skill['tools'], $excluded);

            self::assertTrue(
                [] === $hit || [] === array_diff($skill['tools'], $excluded),
                \sprintf('Skill "%s" would lose only %s of its tools: exclude all of them or none.', $skill['skill_id'], implode(', ', $hit)),
            );
        }
    }
}

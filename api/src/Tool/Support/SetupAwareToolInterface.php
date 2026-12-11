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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('app.setup_aware_tool')]
interface SetupAwareToolInterface
{
    // must equal the skill_id (SKILL.md directory name) of the skill documenting this tool
    public function setupKey(): string;

    public function isSetUp(): bool;
}

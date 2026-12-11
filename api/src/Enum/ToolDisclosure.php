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

namespace App\Enum;

/**
 * When a tool's schema reaches the model (see App\Ai\Round\SkillScopedToolRoundProcessor).
 */
enum ToolDisclosure: string
{
    // on the wire from the first completion: the last-resort tools, and the ones whose schema
    // already says everything their playbook would
    case ALWAYS = 'always';

    // withheld until a skill claiming it has been read this turn
    case SKILL = 'skill';

    public function isAlwaysOn(): bool
    {
        return self::ALWAYS === $this;
    }
}

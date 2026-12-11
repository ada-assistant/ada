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

use Symfony\Component\Translation\TranslatableMessage;

enum OnboardingTopic: string
{
    case PREFERENCES = 'preferences';
    case COMMUNICATION = 'communication';
    case WORK = 'work';
    case ROUTINE = 'routine';
    case INTERESTS = 'interests';
    case GOALS = 'goals';
    case SOURCES = 'sources';
    case PERSONAL = 'personal';

    public function label(): TranslatableMessage
    {
        return new TranslatableMessage(match ($this) {
            self::PREFERENCES => 'enum.onboarding.preferences.label',
            self::COMMUNICATION => 'enum.onboarding.communication.label',
            self::WORK => 'enum.onboarding.work.label',
            self::ROUTINE => 'enum.onboarding.routine.label',
            self::INTERESTS => 'enum.onboarding.interests.label',
            self::GOALS => 'enum.onboarding.goals.label',
            self::SOURCES => 'enum.onboarding.sources.label',
            self::PERSONAL => 'enum.onboarding.personal.label',
        });
    }

    public function description(): TranslatableMessage
    {
        return new TranslatableMessage(match ($this) {
            self::PREFERENCES => 'enum.onboarding.preferences.description',
            self::COMMUNICATION => 'enum.onboarding.communication.description',
            self::WORK => 'enum.onboarding.work.description',
            self::ROUTINE => 'enum.onboarding.routine.description',
            self::INTERESTS => 'enum.onboarding.interests.description',
            self::GOALS => 'enum.onboarding.goals.description',
            self::SOURCES => 'enum.onboarding.sources.description',
            self::PERSONAL => 'enum.onboarding.personal.description',
        });
    }

    public function icon(): string
    {
        return match ($this) {
            self::PREFERENCES => 'lucide:sliders-horizontal',
            self::COMMUNICATION => 'lucide:message-circle',
            self::WORK => 'lucide:briefcase',
            self::ROUTINE => 'lucide:calendar-clock',
            self::INTERESTS => 'lucide:heart',
            self::GOALS => 'lucide:target',
            self::SOURCES => 'lucide:database',
            self::PERSONAL => 'lucide:user',
        };
    }

    public function prompt(): TranslatableMessage
    {
        return new TranslatableMessage(match ($this) {
            self::PREFERENCES => 'enum.onboarding.preferences.prompt',
            self::COMMUNICATION => 'enum.onboarding.communication.prompt',
            self::WORK => 'enum.onboarding.work.prompt',
            self::ROUTINE => 'enum.onboarding.routine.prompt',
            self::INTERESTS => 'enum.onboarding.interests.prompt',
            self::GOALS => 'enum.onboarding.goals.prompt',
            self::SOURCES => 'enum.onboarding.sources.prompt',
            self::PERSONAL => 'enum.onboarding.personal.prompt',
        });
    }
}

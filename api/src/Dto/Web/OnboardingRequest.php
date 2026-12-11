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

namespace App\Dto\Web;

use App\Enum\OnboardingTopic;

/**
 * Payload of `POST /api/web/memory/onboarding`.
 */
final readonly class OnboardingRequest
{
    public function __construct(public OnboardingTopic $topic)
    {
    }
}

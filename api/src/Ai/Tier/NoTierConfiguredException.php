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

namespace App\Ai\Tier;

/**
 * Nothing can answer: no tier is configured, or none on the surface that asks. The state of an
 * instance before its administrator set it up, not a fault.
 */
final class NoTierConfiguredException extends \RuntimeException
{
}

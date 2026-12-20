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

namespace App\Schedule\Draft;

// the owner's monthly quota is spent: a draft on their own tier is refused, not degraded
final class QuotaExhaustedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The monthly token quota is exhausted.');
    }
}

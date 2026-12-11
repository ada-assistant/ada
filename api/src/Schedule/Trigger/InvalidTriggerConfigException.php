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

namespace App\Schedule\Trigger;

final class InvalidTriggerConfigException extends \InvalidArgumentException
{
    public function __construct(string $message, public readonly string $field, public readonly string $messageKey)
    {
        parent::__construct($message);
    }
}

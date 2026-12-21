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

namespace App\Backup;

interface ByteSink
{
    public function write(string $bytes): void;

    /** flushes what is buffered and closes; the sink is not used afterwards */
    public function close(): void;
}

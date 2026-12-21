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

/** an error whose message is meant for the operator: it never carries a secret, a path of a user or a content */
final class BackupException extends \RuntimeException
{
}

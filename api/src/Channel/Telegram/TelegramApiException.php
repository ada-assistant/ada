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

namespace App\Channel\Telegram;

// Telegram refused a call: its own code and description, which never repeat the token
final class TelegramApiException extends \RuntimeException
{
    public function __construct(string $method, public readonly int $errorCode, public readonly string $description)
    {
        parent::__construct(\sprintf('Telegram answered %d to %s: %s', $errorCode, $method, $description));
    }

    // the HTML of a message was refused: the text itself can still be sent plain
    public function isUnreadableFormatting(): bool
    {
        return 400 === $this->errorCode && str_contains(strtolower($this->description), 'parse entities');
    }
}

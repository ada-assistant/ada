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

namespace App\Channel\Slack;

// Slack refused a call: its error code (`channel_not_found`, `invalid_auth`…), which never holds what was sent
final class SlackApiException extends \RuntimeException
{
    public function __construct(string $method, public readonly string $error)
    {
        parent::__construct(\sprintf('Slack answered "%s" to %s.', $error, $method));
    }
}

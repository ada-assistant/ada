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

use App\Channel\ThreadRef;

/**
 * What a thread key means on Slack: `channel:thread_ts`. A message that answers nothing is the
 * root of its own thread, so the first message of a conversation and its replies share one key.
 */
final readonly class SlackThread
{
    private function __construct(
        public string $channel,
        public string $ts,
    ) {
    }

    public static function key(string $channel, string $rootTs): string
    {
        return $channel.':'.$rootTs;
    }

    public static function of(ThreadRef $thread): self
    {
        [$channel, $ts] = explode(':', $thread->key, 2) + [1 => ''];

        return new self($channel, $ts);
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    public function addressed(array $parameters = []): array
    {
        return ['channel' => $this->channel, 'thread_ts' => $this->ts] + $parameters;
    }
}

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

namespace App\Ai;

/**
 * The `prompt_cache_key` sent with every model call: providers that honour it (Mistral, OpenAI) route
 * the requests of one key to the same cache, the others ignore it. One key per conversation keeps a
 * conversation's rounds together while spreading load; it is a keyed hash so the provider learns
 * neither the conversation id nor how many conversations the installation holds.
 */
final class PromptCacheKey
{
    public static function for(string $secret, int $conversationId, string $scope = 'chat'): string
    {
        return 'ada-'.substr(rtrim(strtr(base64_encode(hash_hmac('sha256', $scope.':'.$conversationId, $secret, true)), '+/', '-_'), '='), 0, 32);
    }
}

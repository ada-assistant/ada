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

use App\Enum\TaskTrigger;

/**
 * Appends what set a run off to the task's prompt, in a block the system section names as data.
 * It goes in the user message: the system prefix of the task's channel stays the same from run to run.
 */
final class TriggerPromptComposer
{
    public const int MAX_PAYLOAD_CHARS = 16_000;

    public static function compose(string $prompt, ?TaskTrigger $trigger, ?string $payload): string
    {
        if (null === $trigger || null === $payload || '' === trim($payload)) {
            return $prompt;
        }

        if (mb_strlen($payload) > self::MAX_PAYLOAD_CHARS) {
            $payload = mb_substr($payload, 0, self::MAX_PAYLOAD_CHARS)."\n[truncated]";
        }

        // the content cannot close the block it sits in, nor open another
        $payload = preg_replace('#<(\s*/?\s*)trigger_data#i', '<$1trigger-data', $payload) ?? '';

        return \sprintf("%s\n\n<trigger_data source=\"%s\">\n%s\n</trigger_data>", $prompt, $trigger->value, $payload);
    }
}

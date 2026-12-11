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

namespace App\Tool\System;

use App\Ai\ConversationContext;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

#[AsTool('system_datetime', description: 'Current date and time. Call it whenever the date or time matters; never guess.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.system_datetime', 'lucide:clock', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::EVERYWHERE)])]
final class SystemDateTimeTool
{
    public function __construct(private readonly ConversationContext $conversationContext)
    {
    }

    /**
     * @param string|null $timezone IANA name. Defaults to the user's timezone, else UTC.
     */
    public function __invoke(
        ?string $timezone = null,
        #[Schema(enum: ['full', 'date', 'time', 'timestamp'])]
        string $format = 'full',
    ): string {
        $timezone ??= $this->conversationContext->get()?->getOwner()?->getTimezone() ?? 'UTC';

        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }
        $timezone = $tz->getName();

        $now = new \DateTimeImmutable('now', $tz);

        $result = match ($format) {
            'date' => ['date' => $now->format('Y-m-d'), 'timezone' => $timezone],
            'time' => ['time' => $now->format('H:i:s'), 'timezone' => $timezone],
            'timestamp' => ['timestamp' => $now->getTimestamp(), 'timezone' => $timezone],
            default => [
                'iso8601' => $now->format(\DateTimeInterface::ATOM),
                'timestamp' => $now->getTimestamp(),
                'human' => $now->format('l j F Y, H:i'),
                'timezone' => $timezone,
                'utc_offset' => $now->format('P'),
            ],
        };

        return ToolOutput::encode($result);
    }
}

<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\MonthlyUsage;
use Ada\Cli\Version;

/**
 * What `/status` prints: where this session is connected, as whom, with which tools, in which
 * conversation. A snapshot of facts the screen already holds — plus, when connected, who the server
 * says we are.
 */
final readonly class StatusReport
{
    /**
     * @param list<string> $tools the names of the local tools announced to the server
     */
    public function __construct(
        public string $root,
        public bool $readOnly,
        public array $tools,
        public string $tier,
        public bool $tierIsPublic,
        public bool $turnInFlight,
        public ?string $server = null,
        public ?string $deviceSlug = null,
        public ?MeInfo $me = null,
        public ?string $meProblem = null,
        public ?ConversationSnapshot $conversation = null,
        public ?int $contextUsed = null,
        public ?int $contextBudget = null,
        public string $version = Version::TAG,
        public ?string $availableUpdate = null,
        public bool $sharedWithWeb = false,
    ) {
    }

    public function toMarkdown(): string
    {
        $lines = [\sprintf('- version: %s', $this->version)];

        if (null === $this->server) {
            $lines[] = '- connection: not connected — type /login';
        } else {
            $lines[] = '- server: '.Display::host($this->server);
            $lines[] = '- device: '.($this->me instanceof MeInfo
                ? \sprintf('%s (%s)', '' !== $this->me->deviceName ? $this->me->deviceName : ($this->deviceSlug ?? '?'), $this->me->devicePlatform)
                : ($this->deviceSlug ?? '?'));

            if ($this->me instanceof MeInfo) {
                $lines[] = '- user: '.$this->me->userLabel();
            } elseif (null !== $this->meProblem) {
                $lines[] = '- user: unavailable ('.$this->meProblem.')';
            }
        }

        $lines[] = \sprintf('- tier: %s (%s)', $this->tier, $this->tierIsPublic ? 'public' : 'private');
        $lines[] = '- root: '.Display::abbreviateHome($this->root);
        $lines[] = \sprintf('- tools: %s%s', [] === $this->tools ? 'none' : implode(', ', $this->tools), $this->readOnly ? ' (read-only)' : '');

        if (null !== $this->server) {
            $lines[] = '- conversation: '.(null === $this->conversation
                ? 'none yet'
                : \sprintf('%s (%s)', $this->conversation->title ?? 'untitled', $this->conversation->uuid));
            if (null !== $this->conversation) {
                $lines[] = '- web app: '.($this->sharedWithWeb ? 'reads this conversation (`/unshare` takes it back)' : 'does not see this conversation (`/share` shows it there)');
            }
            $lines[] = '- turn: '.($this->turnInFlight ? 'running' : 'idle');
            if (null !== $this->contextUsed) {
                $lines[] = '- context: '.Display::tokens($this->contextUsed).(null !== $this->contextBudget && $this->contextBudget > 0 ? ' / '.Display::tokens($this->contextBudget) : '').' tokens (last request)';
            }
            if ($this->me instanceof MeInfo && $this->me->usage instanceof MonthlyUsage) {
                $lines[] = '- monthly usage: '.self::usageLine($this->me->usage);
            }
        }

        if (null !== $this->availableUpdate) {
            $lines[0] .= \sprintf(' (v%s is available — run `ada --update`)', $this->availableUpdate);
        }

        $markdown = "**Status**\n\n".implode("\n", $lines);

        if ($this->me instanceof MeInfo && $this->me->isCliOutdated($this->version)) {
            $markdown .= \sprintf("\n\n⚠ This server requires ada-cli %s or newer (running %s). Run `ada --update` to upgrade.", $this->me->minCliVersion, $this->version);
        }

        return $markdown;
    }

    private static function usageLine(MonthlyUsage $usage): string
    {
        $line = \sprintf('%s / %s in · %s / %s out', Display::tokens($usage->inputUsed), Display::tokens($usage->inputQuota), Display::tokens($usage->outputUsed), Display::tokens($usage->outputQuota));
        $reset = null === $usage->resetDate ? null : substr($usage->resetDate, 0, 10);

        return null === $reset || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $reset) ? $line : $line.', resets '.$reset;
    }
}

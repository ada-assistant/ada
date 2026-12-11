<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Support\Clock;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * The line under the input, always there:
 *
 *     ⠹ Generating… 12s · tier expert · ctx 14k/22k · ~/www/foo · ada.example.org · macbook
 *                         tier expert · ctx 14k/22k · ~/www/foo · ada.example.org · macbook      (idle)
 *                         tier default · ~/www/foo · not connected                 (disconnected)
 *
 * While an activity runs it leads the line with a spinner and the seconds elapsed. A flash replaces
 * the whole line (until refresh(), or its time-to-live) — the activity keeps counting behind it.
 *
 * The spinner is drawn by hand: the vendor LoaderWidget renders a blank line above its own, and a
 * widget of its own would take a row of the screen for what is one line of text.
 */
final class StatusBar
{
    private const array SPINNER_FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
    private const float SPINNER_INTERVAL_SECONDS = 0.08;

    private ?string $server = null;
    private ?string $deviceSlug = null;
    private bool $connected = false;
    private bool $planMode = false;
    private string $tier = 'default';
    private ?string $reasoning = null;
    private ?int $contextUsed = null;
    private ?int $contextBudget = null;
    private int $backgroundTasks = 0;
    private ?string $flash = null;
    private ?float $flashUntil = null;
    private ?string $activity = null;
    private float $activityStartedAt = 0.0;
    private string $rendered = '';

    public function __construct(
        private readonly TextWidget $widget,
        private readonly Clock $clock,
        private readonly string $root,
    ) {
    }

    public function setConnection(?string $server, ?string $deviceSlug, bool $connected): void
    {
        $this->server = $server;
        $this->deviceSlug = $deviceSlug;
        $this->connected = $connected;
    }

    public function setPlanMode(bool $active): void
    {
        $this->planMode = $active;
    }

    public function setTier(string $tier, ?string $reasoning = null): void
    {
        $this->tier = $tier;
        $this->reasoning = $reasoning;
    }

    public function setBackgroundTasks(int $running): void
    {
        $this->backgroundTasks = max(0, $running);
    }

    /**
     * The room the conversation takes: `ctx 14k/22k`, `ctx 14k` when nothing says how much there is,
     * nothing while unknown. From 80 % it is flagged.
     */
    public function setContext(?int $used, ?int $budget = null): void
    {
        $this->contextUsed = $used;
        $this->contextBudget = null !== $budget && $budget > 0 ? $budget : null;
    }

    /**
     * Starts the activity indicator, or relabels it when one is already running (its clock goes on).
     */
    public function startActivity(string $label): void
    {
        if (null === $this->activity) {
            $this->activityStartedAt = $this->clock->now();
        }

        $this->activity = $label;
        $this->render();
    }

    /**
     * Changes what the running activity says; nothing when none is running.
     */
    public function relabelActivity(string $label): void
    {
        if (null !== $this->activity) {
            $this->activity = $label;
            $this->render();
        }
    }

    public function stopActivity(): void
    {
        $this->activity = null;
        $this->render();
    }

    /**
     * Replaces the line until the next refresh(), or until $ttl seconds have passed.
     */
    public function flash(string $message, ?float $ttl = null): void
    {
        $this->flash = $message;
        $this->flashUntil = null === $ttl ? null : $this->clock->now() + $ttl;
        $this->render();
    }

    public function refresh(): void
    {
        $this->flash = null;
        $this->flashUntil = null;
        $this->render();
    }

    /**
     * Called on every UI tick: expires a flash, advances the spinner and the clock.
     */
    public function tick(): void
    {
        if (null !== $this->flashUntil && $this->clock->now() >= $this->flashUntil) {
            $this->flash = null;
            $this->flashUntil = null;
        }

        $this->render();
    }

    private function render(): void
    {
        $text = $this->flash ?? $this->line();

        // a tick lands every 10 ms while busy: only a changed string is worth a redraw
        if ($text !== $this->rendered) {
            $this->rendered = $text;
            $this->widget->setText($text);
        }
    }

    private function line(): string
    {
        $segments = ['tier '.$this->tier.(null === $this->reasoning ? '' : ' · '.TerminalText::sanitize($this->reasoning))];
        if (null !== $this->contextUsed) {
            $segments[] = $this->contextText($this->contextUsed);
        }
        if ($this->backgroundTasks > 0) {
            $segments[] = \sprintf('%d background %s', $this->backgroundTasks, 1 === $this->backgroundTasks ? 'task' : 'tasks');
        }
        $segments[] = Display::abbreviateHome($this->root);

        if ($this->connected) {
            $segments[] = TerminalText::sanitize(Display::host($this->server ?? ''));
            $segments[] = TerminalText::sanitize($this->deviceSlug ?? '…');
        } else {
            if (null !== $this->server) {
                $segments[] = TerminalText::sanitize(Display::host($this->server));
            }
            $segments[] = 'not connected';
        }

        if ($this->planMode) {
            array_unshift($segments, 'plan');
        }
        if (null !== $this->activity) {
            array_unshift($segments, $this->activityText());
        }

        return implode(' · ', $segments);
    }

    private function contextText(int $used): string
    {
        $text = 'ctx '.Display::tokens($used);
        if (null === $this->contextBudget) {
            return $text;
        }

        return ($used >= $this->contextBudget * 0.8 ? '⚠ ' : '').$text.'/'.Display::tokens($this->contextBudget);
    }

    private function activityText(): string
    {
        $now = $this->clock->now();
        $frame = self::SPINNER_FRAMES[(int) floor($now / self::SPINNER_INTERVAL_SECONDS) % \count(self::SPINNER_FRAMES)];
        $seconds = max(0, (int) floor($now - $this->activityStartedAt));
        $elapsed = $seconds < 60 ? $seconds.'s' : \sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60);

        return \sprintf('%s %s %s', $frame, $this->activity, $elapsed);
    }
}

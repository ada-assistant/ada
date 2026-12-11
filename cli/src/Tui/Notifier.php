<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Config\Settings;
use Symfony\Component\Tui\Terminal\TerminalInterface;

/**
 * OSC 9 ("post a notification") — an iTerm2-originated but widely honoured escape sequence
 * that asks the terminal itself to post the system notification, under its own identity and
 * icon, with zero external binary and zero extra OS permission dialog. A terminal that does
 * not understand it just swallows it silently. Three heavier alternatives were tried
 * and abandoned before this (jolicode/jolinotif, terminal-notifier, a hand-compiled macOS .app) — each hit a real, undocumented-until-tested macOS restriction
 * on customising a background process's notification icon.
 */
final class Notifier
{
    public const int MIN_TURN_SECONDS = 20;

    public function __construct(
        private readonly TerminalInterface $terminal,
        private readonly Settings $settings,
    ) {
    }

    /**
     * A prompt (approval, question) is waiting for the user.
     */
    public function prompt(string $title, string $body): void
    {
        if ('off' === $this->settings->notifications()) {
            return;
        }

        $this->post($title.': '.$body);
    }

    /**
     * A turn ended while nobody was asked anything; short turns stay silent, the user is still looking.
     */
    public function turnFinished(float $seconds, bool $ok): void
    {
        if ('all' !== $this->settings->notifications() || $seconds < self::MIN_TURN_SECONDS) {
            return;
        }

        // never the answer itself: a system notification shows on a locked screen
        $this->post(\sprintf('ada: %s (%s)', $ok ? 'answer ready' : 'turn failed', self::duration($seconds)));
    }

    public function turnStalled(): void
    {
        if ('all' !== $this->settings->notifications()) {
            return;
        }

        $this->post('ada: no response from the server');
    }

    private function post(string $text): void
    {
        // a raw escape-sequence write: an unsanitized \x1b/\x07 in server- or model-controlled text
        // would end the OSC 9 sequence early and inject escape sequences of its own
        $sequence = \sprintf("\x1b]9;%s\x07", TerminalText::sanitize($text));
        if ($this->settings->bellEnabled()) {
            $sequence .= "\x07";
        }

        $this->terminal->write($sequence);
    }

    private static function duration(float $seconds): string
    {
        $seconds = (int) round($seconds);

        return $seconds < 60 ? $seconds.'s' : \sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60);
    }
}

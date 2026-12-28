<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

/**
 * Strips the one class of byte that lets text rendered in the terminal do something other than
 * render — server- and model-controlled strings (a tool's argument summary, an approval card's
 * arguments, a clarifying question) reach a widget or a raw terminal write with no filtering
 * otherwise, and an embedded `\x1b` (ESC, opening a CSI/OSC escape sequence) or `\x07` (BEL,
 * closing one early) lets that text reposition the cursor, rewrite what was already printed, or —
 * on a terminal honouring OSC 52 — write the clipboard. The Tui widgets add their own styling
 * escape sequences on top of whatever text they are given; they do not filter what is already
 * inside it.
 */
final class TerminalText
{
    public static function sanitize(string $text): string
    {
        // every C0 control byte (0x00-0x1F) and DEL (0x7F) is a literal single-byte ASCII
        // character that can never appear as part of a multi-byte UTF-8 sequence (those only ever
        // use bytes >= 0x80), so stripping them is always safe on arbitrary UTF-8 text — no mb_*
        // pass needed. \n and \t are kept for readability; \r is dropped along with the rest since
        // it has no legitimate use in a single-line header or a Markdown transcript.
        $stripped = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);

        // the joiners (U+200C, U+200D) stay: an emoji sequence and several scripts are built with them
        // bidirectional overrides and zero-width characters render as nothing yet reorder or hide
        // what a human reads ("Trojan Source"): a command can look different from what runs. Invalid
        // UTF-8 is scrubbed first so the /u pass cannot fail and blank the whole text.
        // The C1 controls go with them: some terminals read U+009B as CSI and U+009D as OSC.
        return (string) preg_replace('/[\x{80}-\x{9F}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', mb_scrub($stripped));
    }
}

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

/**
 * The two directions of Slack's own markup: what people write arrives escaped and with links and
 * mentions in angle brackets; what Ada says must not be able to notify a whole channel.
 */
final readonly class SlackText
{
    // what a person wrote, as plain text a model reads: `<https://x|label>` is a link, `&lt;` a character
    public static function incoming(string $text, string $botUserId): string
    {
        // the mention that called the bot is an address, not a part of the question
        $text = str_replace('<@'.$botUserId.'>', '', $text);
        $text = (string) preg_replace_callback('/<((?:https?|mailto):[^|>\s]+)(?:\|([^>]*))?>/', static function (array $m): string {
            $target = (string) preg_replace('/^mailto:/', '', $m[1]);
            $label = $m[2] ?? '';

            return '' === $label || $label === $target || $label === $m[1] ? $target : $label.' ('.$target.')';
        }, $text);
        $text = (string) preg_replace('/<#[A-Z0-9]+\|([^>]+)>/', '#$1', $text);
        $text = (string) preg_replace('/<!(channel|here|everyone)(?:\|[^>]*)?>/', '@$1', $text);

        return trim(str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $text));
    }

    /**
     * The text comes from a model, which other people may have fed. A zero-width space breaks the
     * special mentions (`<!channel>`, `<!here>`, `<!subteam^…>`) and their plain spelling.
     */
    public static function quiet(string $text): string
    {
        $text = str_replace('<!', "<\u{200B}!", $text);

        return (string) preg_replace('/@(channel|here|everyone)\b/iu', "@\u{200B}$1", $text);
    }
}

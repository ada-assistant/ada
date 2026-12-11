<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Version;
use Symfony\Component\Tui\Style\BorderPattern;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * The transcript's static head, shown until Transcript::clear() drops it: the logo, and a box saying
 * where this session is — version, server and device, workspace root, tier. The box is updated in
 * place as the connection and the tier change.
 */
final class WelcomeBanner
{
    private readonly ContainerWidget $widget;
    private readonly TextWidget $info;

    public function __construct(private readonly string $root = '')
    {
        // The blank lines wrapping the art are baked into this TextWidget's own content —
        // a separate empty TextWidget renders nothing at all (TextWidget::render() treats blank
        // text as "nothing to show"), so it can't be used as a spacer.
        $logo = new TextWidget(implode("\n", [
            '',
            '   █████████       █████          ',
            '  ███░░░░░███     ░░███           ',
            ' ░███    ░███   ███████   ██████  ',
            ' ░███████████  ███░░███  ░░░░░███ ',
            ' ░███░░░░░███ ░███ ░███   ███████ ',
            ' ░███    ░███ ░███ ░███  ███░░███ ',
            ' █████   █████░░████████░░████████',
            '░░░░░   ░░░░░  ░░░░░░░░  ░░░░░░░░ ',
            '',
        ]));
        $logo->setStyle((new Style())->withColor('cyan'));

        $this->info = new TextWidget('');
        $box = (new ContainerWidget())->add($this->info);
        $box->setStyle((new Style())->withBorder([1], BorderPattern::ROUNDED, color: 'bright_black')->withPadding([0, 1]));

        $this->widget = (new ContainerWidget())->add($logo)->add($box);
        $this->update(null, null, null, false);
    }

    public function widget(): ContainerWidget
    {
        return $this->widget;
    }

    public function update(?string $server, ?string $deviceSlug, ?string $tier, bool $tierIsPublic, ?string $reasoning = null, ?string $availableUpdate = null): void
    {
        $where = null === $server
            ? 'not connected'
            : \sprintf('server %s · device %s', TerminalText::sanitize(Display::host($server)), TerminalText::sanitize($deviceSlug ?? '…'));

        $lines = [
            \sprintf('ada v%s', Version::TAG),
            $where,
            'root '.TerminalText::sanitize(Display::abbreviateHome($this->root)),
            \sprintf(
                'tier %s%s%s',
                TerminalText::sanitize($tier ?? 'default'),
                null === $reasoning ? '' : ' · '.TerminalText::sanitize($reasoning),
                null === $tier ? '' : ($tierIsPublic ? ' (public)' : ' (private)'),
            ),
            '/help for a list of commands',
        ];

        if (null !== $availableUpdate) {
            $lines[] = \sprintf('ada v%s is available — run `ada --update`', TerminalText::sanitize($availableUpdate));
        }

        $this->info->setText(implode("\n", $lines));
    }
}

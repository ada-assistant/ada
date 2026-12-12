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

namespace App\MessageHandler;

use App\Memory\MemoryMaintenanceGuard;
use App\Memory\ThemeSynthesizer;
use App\Message\RefreshMemoryTheme;
use App\Repository\MemoryThemeRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RefreshMemoryThemeHandler
{
    public function __construct(
        private MemoryThemeRepository $themes,
        private ThemeSynthesizer $synthesizer,
        private MemoryMaintenanceGuard $guard,
    ) {
    }

    public function __invoke(RefreshMemoryTheme $message): void
    {
        $theme = $this->themes->find($message->themeId);
        $ownerId = $theme?->getOwner()?->getId();

        // several edits in a minute queue several messages: the first one writes, the others find a fresh theme
        if (null === $theme || null === $ownerId || !$theme->needsWriting()) {
            return;
        }

        // the nightly pass or a manual run already works on this owner: it writes the theme too
        if (!$this->guard->claim($ownerId)) {
            return;
        }

        try {
            $this->synthesizer->synthesizeTheme($theme);
        } finally {
            $this->guard->release($ownerId);
        }
    }
}

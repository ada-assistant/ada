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

namespace App\Security\Webauthn;

use App\Http\UserAgentSummary;

// a rough "browser on OS" guess (e.g. "Chrome on macOS") used only to pre-fill the rename field
// right after registration — the user can always edit it, so this never needs to be exact.
final readonly class PasskeyLabelGuesser
{
    public function guess(?string $userAgent): ?string
    {
        $summary = UserAgentSummary::of($userAgent);

        if (null === $summary->browser || null === $summary->os) {
            return $summary->browser ?? $summary->os;
        }

        return \sprintf('%s on %s', $summary->browser, $summary->os);
    }
}

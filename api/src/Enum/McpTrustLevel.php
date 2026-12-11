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

namespace App\Enum;

/**
 * How much a remote tool source is trusted, chosen by the user who owns it — a CLI device's tools
 * are not written by Ada and carry no ToolMetadata of their own, so this is what stands in for
 * it (a device is never FULL in v1 — see App\Entity\UserDevice::$trust).
 */
enum McpTrustLevel: string
{
    case READ_ONLY = 'read_only';
    case FULL = 'full';
    case ALWAYS_ASK = 'always_ask';

    /**
     * @param bool $readOnly the tool's own `annotations.readOnlyHint`, per the MCP spec — nullable
     *                       upstream, so an absent hint is treated as "not proven read-only"
     */
    public function approvalFor(bool $readOnly): PolicyDecision
    {
        return match ($this) {
            self::READ_ONLY => $readOnly ? PolicyDecision::ALLOW : PolicyDecision::ASK_USER,
            self::FULL => PolicyDecision::ALLOW,
            self::ALWAYS_ASK => PolicyDecision::ASK_USER,
        };
    }
}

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

namespace App\Audit;

use App\Entity\AuditEvent;

/**
 * What the journal shows an administrator, who manages accounts and the instance and never what an account holds:
 * the name its owner gave a device, a connector or a passkey, and which tool a conversation called, are the owner's.
 */
final readonly class AdminAuditView
{
    public const array LABELLED_TARGETS = ['user', 'config'];
    public const array WITHHELD_CONTEXT = ['tool', 'conversation_id'];

    public static function targetLabel(AuditEvent $event): ?string
    {
        return \in_array($event->getTargetType(), self::LABELLED_TARGETS, true) ? $event->getTargetLabel() : null;
    }

    /**
     * @return array<string, scalar|null>
     */
    public static function context(AuditEvent $event): array
    {
        return array_diff_key($event->getContext(), array_flip(self::WITHHELD_CONTEXT));
    }
}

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

namespace App\Factory;

use App\Entity\ToolApprovalRequest;
use App\Enum\ApprovalStatus;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<ToolApprovalRequest>
 */
final class ToolApprovalRequestFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return ToolApprovalRequest::class;
    }

    protected function defaults(): array
    {
        return [
            'conversation' => ConversationFactory::new(),
            'toolName' => 'demo_tool',
            'toolLabel' => 'Demo tool',
            'status' => ApprovalStatus::PENDING,
            'rememberForConversation' => false,
        ];
    }

    protected function initialize(): static
    {
        return $this;
    }
}

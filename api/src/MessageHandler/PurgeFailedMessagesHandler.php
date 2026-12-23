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

use App\Message\PurgeFailedMessages;
use App\Messenger\FailedMessages;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

// a failed message holds a user's words or an e-mail with a link: it is not kept for ever
#[AsMessageHandler]
final readonly class PurgeFailedMessagesHandler
{
    private const int KEEP_DAYS = 30;

    public function __construct(
        private FailedMessages $messages,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PurgeFailedMessages $message): void
    {
        $deleted = $this->messages->purge(self::KEEP_DAYS);
        if ($deleted > 0) {
            $this->logger->info('Old failed messages were deleted.', ['count' => $deleted]);
        }
    }
}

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

namespace App\Quota;

use App\Entity\User;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Notification\NotificationDispatcher;
use App\Repository\UserTokenUsageRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells an account, once a month, that its quota is nearly used up.
 */
class QuotaAlert
{
    public function __construct(
        private readonly UserTokenUsageRepository $repository,
        private readonly NotificationDispatcher $notifications,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_USAGE_ALERT_THRESHOLD)%')]
        private readonly int $threshold = 80,
    ) {
    }

    public function check(User $user, int $inputUsed, int $outputUsed, string $period): void
    {
        $percent = max(self::percent($inputUsed, $user->getInputTokenQuota()), self::percent($outputUsed, $user->getOutputTokenQuota()));
        if ($this->threshold <= 0 || $percent < $this->threshold) {
            return;
        }

        try {
            // several workers may cross the line together: only the one that takes the mark speaks
            if (!$this->repository->claimAlert((int) $user->getId(), $period)) {
                return;
            }

            $locale = $user->getLocale();
            $this->notifications->notify(
                $user,
                $this->translator->trans('notification.quota_threshold.subject', ['percent' => min(100, $percent)], locale: $locale),
                $this->translator->trans('notification.quota_threshold.content', locale: $locale),
                NotificationImportance::MEDIUM,
                '/profile/usage',
                kind: NotificationKind::SYSTEM,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('A quota alert could not be sent.', ['owner_id' => $user->getId(), 'exception' => $e]);
        }
    }

    private static function percent(int $used, int $quota): int
    {
        return $quota > 0 ? (int) floor($used / $quota * 100) : 0;
    }
}

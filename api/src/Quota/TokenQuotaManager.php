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

use App\Ai\Tier\Tier;
use App\Entity\User;
use App\Entity\UserTokenUsage;
use App\Enum\UsageSource;
use App\Repository\UserTokenUsageRepository;
use Doctrine\ORM\EntityManagerInterface;

class TokenQuotaManager
{
    public function __construct(
        private readonly UserTokenUsageRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly UsageRecorder $recorder,
        private readonly QuotaAlert $alert,
    ) {
    }

    public function isExhausted(User $user): bool
    {
        $status = $this->getUsage($user);

        return $status->isExhausted;
    }

    // a free tier (quota_multiplier: 0, e.g. a self-hosted model) doesn't count against quota, yet is in the history
    public function recordUsage(User $user, int $promptTokens, int $completionTokens, Tier $tier, UsageSource $source = UsageSource::CHAT, int $cachedTokens = 0): void
    {
        $weightedInput = (int) round($promptTokens * $tier->quotaMultiplier);
        $weightedOutput = (int) round($completionTokens * $tier->quotaMultiplier);

        $this->recorder->record(new UsageEntry($user->getId(), $source, $tier->name, $tier->modelRef, $promptTokens, $completionTokens, $cachedTokens, $weightedInput, $weightedOutput));
        $this->debit($user, $weightedInput, $weightedOutput);
    }

    /**
     * A generated media, whose cost App\Media\MediaEndpoint has already weighted.
     *
     * @param array{input: int, output: int, raw_input: int, raw_output: int, model: string} $cost
     */
    public function recordMedia(User $user, array $cost): void
    {
        $this->recorder->record(new UsageEntry($user->getId(), UsageSource::MEDIA, '', $cost['model'], $cost['raw_input'], $cost['raw_output'], 0, $cost['input'], $cost['output']));
        $this->debit($user, $cost['input'], $cost['output']);
    }

    private function debit(User $user, int $inputTokens, int $outputTokens): void
    {
        if (0 === $inputTokens && 0 === $outputTokens) {
            return;
        }

        $userId = $user->getId();
        \assert(null !== $userId);

        $currentPeriod = $this->currentPeriodKey();
        $row = $this->getOrCreateRow($user, $currentPeriod);

        // flush the new/reset row so the atomic UPDATE below finds it
        $this->entityManager->flush();

        // atomic UPDATE avoids the read-modify-write race between concurrent workers
        $this->repository->incrementTokens($userId, $inputTokens, $outputTokens);

        // the UPDATE bypasses the identity map: a second generation in the same turn must see this one
        $this->entityManager->refresh($row);

        $this->alert->check($user, $row->getInputTokens(), $row->getOutputTokens(), $currentPeriod);
    }

    public function getUsage(User $user): TokenQuotaStatus
    {
        $currentPeriod = $this->currentPeriodKey();
        $row = $this->getOrCreateRow($user, $currentPeriod);

        if ($this->entityManager->contains($row) && $this->entityManager->getUnitOfWork()->isScheduledForInsert($row)) {
            $this->entityManager->flush();
        } elseif ($this->entityManager->getUnitOfWork()->isScheduledForUpdate($row)) {
            $this->entityManager->flush();
        }

        $isExhausted = $row->getInputTokens() >= $user->getInputTokenQuota()
            || $row->getOutputTokens() >= $user->getOutputTokenQuota();

        return new TokenQuotaStatus(
            inputUsed: $row->getInputTokens(),
            inputQuota: $user->getInputTokenQuota(),
            outputUsed: $row->getOutputTokens(),
            outputQuota: $user->getOutputTokenQuota(),
            isExhausted: $isExhausted,
            resetDate: $this->getResetDate(),
        );
    }

    public function getResetDate(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('first day of next month 00:00:00');
    }

    // leaves the period key untouched: a stale key is already treated as zero and folded in on next access
    public function resetUsage(User $user): void
    {
        $userId = $user->getId();
        \assert(null !== $userId);

        $this->repository->resetTokens($userId);
    }

    private function getOrCreateRow(User $user, string $currentPeriod): UserTokenUsage
    {
        $row = $this->repository->findOneByUser($user);

        if (null === $row) {
            $row = new UserTokenUsage($user, $currentPeriod);
            $this->entityManager->persist($row);

            return $row;
        }

        if ($row->getPeriodKey() !== $currentPeriod) {
            $row->setPeriodKey($currentPeriod);
            $row->setInputTokens(0);
            $row->setOutputTokens(0);
        }

        return $row;
    }

    private function currentPeriodKey(): string
    {
        return (new \DateTimeImmutable('first day of this month'))->format('Y-m');
    }
}

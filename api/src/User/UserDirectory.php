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

namespace App\User;

use App\Api\Resource\AdminUserResource;
use App\Api\Resource\AdminUserSignInResource;
use App\Entity\Passkey;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Entity\UserIdentity;
use App\Entity\UserTokenUsage;
use App\Entity\WebSession;
use App\Repository\UserRepository;
use App\Security\Totp\TotpManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The accounts as the administration lists them. Read-only on purpose: TokenQuotaManager::getUsage()
 * writes the month's row, which a GET over every account must not do, so the usage is read here
 * and a row of an earlier month counts as zero.
 */
final readonly class UserDirectory
{
    public const array STATUSES = ['all', 'active', 'blocked', 'admin'];
    public const array SORTS = ['recent', 'name', 'email'];

    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $users,
        private TotpManager $totp,
    ) {
    }

    /**
     * @return list<AdminUserResource>
     */
    public function list(string $search = '', string $status = 'all', string $sort = 'recent'): array
    {
        $users = array_values(array_filter(
            $this->users->search($search, \in_array($sort, self::SORTS, true) ? $sort : 'recent'),
            static fn (User $user): bool => match ($status) {
                'active' => !$user->isBlocked(),
                'blocked' => $user->isBlocked(),
                'admin' => $user->isAdmin(),
                default => true,
            },
        ));

        $usage = $this->usage();
        $lastSeen = $this->lastSeen();

        return array_map(fn (User $user): AdminUserResource => $this->present($user, $usage, $lastSeen), $users);
    }

    public function detail(User $user): AdminUserResource
    {
        $providers = array_map(
            static fn (UserIdentity $identity): string => (string) $identity->getProvider(),
            $this->em->getRepository(UserIdentity::class)->findBy(['user' => $user], ['id' => 'ASC']),
        );

        return $this->present($user, $this->usage($user), $this->lastSeen($user), new AdminUserSignInResource(
            $user->hasPassword(),
            $this->em->getRepository(Passkey::class)->count(['user' => $user]),
            $this->totp->isEnabled($user),
            array_values(array_unique($providers)),
        ));
    }

    /**
     * @param array<int, array{int, int}>    $usage
     * @param array<int, \DateTimeImmutable> $lastSeen
     */
    private function present(User $user, array $usage, array $lastSeen, ?AdminUserSignInResource $signIn = null): AdminUserResource
    {
        $id = (int) $user->getId();
        [$inputUsed, $outputUsed] = $usage[$id] ?? [0, 0];

        return new AdminUserResource(
            $id,
            (string) $user->getEmail(),
            $user->getFirstName(),
            $user->getLastName(),
            $user->getFullName(),
            $user->isAdmin(),
            $user->isBlocked(),
            $user->getCreatedAt()?->format(\DATE_ATOM),
            ($lastSeen[$id] ?? null)?->format(\DATE_ATOM),
            $user->getInputTokenQuota(),
            $user->getOutputTokenQuota(),
            $inputUsed,
            $outputUsed,
            $signIn,
        );
    }

    /**
     * @return array<int, array{int, int}> input and output tokens of the current month, by account
     */
    private function usage(?User $only = null): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('IDENTITY(u.user) AS owner', 'u.inputTokens AS input', 'u.outputTokens AS output')
            ->from(UserTokenUsage::class, 'u')
            ->where('u.periodKey = :period')
            ->setParameter('period', (new \DateTimeImmutable('first day of this month'))->format('Y-m'));
        if (null !== $only) {
            $query->andWhere('u.user = :user')->setParameter('user', $only);
        }

        $usage = [];
        foreach ($query->getQuery()->getArrayResult() as $row) {
            $usage[(int) $row['owner']] = [(int) $row['input'], (int) $row['output']];
        }

        return $usage;
    }

    /**
     * @return array<int, \DateTimeImmutable> the latest sign of life, in a browser or from a device
     */
    private function lastSeen(?User $only = null): array
    {
        $lastSeen = [];
        foreach ([[WebSession::class, 'owner'], [UserDevice::class, 'user']] as [$entity, $field]) {
            $query = $this->em->createQueryBuilder()
                ->select(\sprintf('IDENTITY(e.%s) AS owner', $field), 'MAX(e.lastSeenAt) AS seen')
                ->from($entity, 'e')
                ->groupBy('e.'.$field);
            if (null !== $only) {
                $query->where(\sprintf('e.%s = :user', $field))->setParameter('user', $only);
            }

            foreach ($query->getQuery()->getArrayResult() as $row) {
                if (null === $row['seen']) {
                    continue;
                }
                $seen = new \DateTimeImmutable((string) $row['seen']);
                $owner = (int) $row['owner'];
                if (!isset($lastSeen[$owner]) || $seen > $lastSeen[$owner]) {
                    $lastSeen[$owner] = $seen;
                }
            }
        }

        return $lastSeen;
    }
}

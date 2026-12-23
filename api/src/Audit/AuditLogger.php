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
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use App\Enum\AuditOutcome;
use App\Http\RequestOrigin;
use App\Http\RequestPath;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Writes the audit journal. Call it once the act is committed: it never throws, so a journal that
 * cannot be written says so on the `audit` log channel and the act stands.
 *
 * A targeted INSERT and never persist() + flush(): it runs from login listeners and GET requests,
 * where a flush would carry off somebody else's pending changes.
 */
#[WithMonologChannel('audit')]
readonly class AuditLogger
{
    private const int CONTEXT_LENGTH = 100;

    public function __construct(
        private Connection $connection,
        private RequestStack $requests,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%env(bool:ada:ADA_AUDIT_STORE_IP)%')]
        private bool $storeIp = true,
    ) {
    }

    /**
     * @param User|null            $actor      who did it
     * @param User|null            $subject    the account concerned, when it is not the actor
     * @param array<string, mixed> $context    only the keys of AuditAction::contextKeys() are kept
     * @param string|null          $actorLabel for an actor whose account is gone by now
     */
    public function record(
        AuditAction $action,
        ?User $actor = null,
        ?User $subject = null,
        ?AuditTarget $target = null,
        array $context = [],
        bool $success = true,
        ?AuditOrigin $origin = null,
        ?string $actorLabel = null,
    ): void {
        if (null !== $subject && $subject->getId() === $actor?->getId()) {
            $subject = null;
        }
        $origin ??= $this->origin();

        try {
            $request = $this->requests->getMainRequest();
            $context = self::context($action, $context);

            $values = [
                'occurred_at' => $this->clock->now(),
                'action' => $action->value,
                'outcome' => ($success ? AuditOutcome::SUCCESS : AuditOutcome::FAILURE)->value,
                'actor_id' => $actor?->getId(),
                'actor_label' => self::clean($actorLabel ?? $actor?->getEmail(), AuditEvent::LABEL_LENGTH),
                'subject_id' => $subject?->getId(),
                'target_type' => $target?->type,
                'target_id' => null === $target?->id ? null : self::clean((string) $target->id, 64),
                'target_label' => self::clean($target?->label, AuditEvent::TARGET_LABEL_LENGTH),
                'origin' => $origin->value,
                'ip' => null === $request ? null : ($this->storeIp ? self::clean($request->getClientIp(), 45) : RequestOrigin::anonymizedIp($request)),
                'user_agent' => self::clean($request?->headers->get('User-Agent'), 255),
                'context' => [] === $context ? null : $context,
            ];

            // a savepoint inside the caller's transaction: a failed statement would otherwise poison it on PostgreSQL
            $this->connection->transactional(static fn (Connection $connection) => $connection->insert('audit_event', $values, ['occurred_at' => Types::DATETIME_IMMUTABLE, 'context' => Types::JSON]));
        } catch (\Throwable $e) {
            $this->logger->error('An audit event could not be written.', [
                'action' => $action->value,
                'success' => $success,
                'owner_id' => ($subject ?? $actor)?->getId(),
                'actor_id' => $actor?->getId(),
                'origin' => $origin->value,
                // the message of a failed statement quotes its values: the class says enough
                'error_class' => $e::class,
            ]);
        }
    }

    private function origin(): AuditOrigin
    {
        $request = $this->requests->getMainRequest();

        return match (true) {
            null === $request => AuditOrigin::SYSTEM,
            RequestPath::isUnder($request, '/api/cli') => AuditOrigin::CLI,
            default => AuditOrigin::WEB,
        };
    }

    /**
     * What keeps content out of the journal, whatever a caller passes.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, bool|int|float|string>
     */
    private static function context(AuditAction $action, array $context): array
    {
        $kept = [];
        foreach ($action->contextKeys() as $key) {
            $value = $context[$key] ?? null;
            if (\is_string($value)) {
                $kept[$key] = (string) self::clean($value, self::CONTEXT_LENGTH);
            } elseif (\is_bool($value) || \is_int($value) || \is_float($value)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    // some of this is typed by anyone: PostgreSQL refuses invalid UTF-8 and NUL bytes
    private static function clean(?string $value, int $length): ?string
    {
        return null === $value ? null : mb_substr(str_replace("\0", '', mb_scrub($value, 'UTF-8')), 0, $length);
    }
}

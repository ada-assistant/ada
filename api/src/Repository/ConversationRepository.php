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

namespace App\Repository;

use App\Doctrine\LikePattern;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\DeviceSession;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\ConversationSurface;
use App\Enum\ConversationType;
use App\Enum\PrivacyLevel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Conversation>
 */
class ConversationRepository extends ServiceEntityRepository
{
    // the owner's own chats; a terminal session is about code and a shared thread is other people talking
    private const array REMEMBERED_SURFACES = [ConversationSurface::WEB, ConversationSurface::DIRECT];

    // Conversation::isHiddenFromWeb() for a query on the alias `c`: every listing and count of the web app carries it
    public const string ON_WEB = "(c.surface <> 'cli' OR c.webVisible = true)";

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Conversation::class);
    }

    public const int PAGE_SIZE = 50;

    /**
     * The sidebar's one query: the three lists, the search box and the listing all come through here.
     *
     * $query matches the title or any non-error message body. It uses EXISTS rather than a join
     * because a join would multiply rows per match and make setMaxResults count matches instead of
     * conversations. chat_message.content is TEXT with no index, so this is a scan — fine at
     * self-hosted scale; a PostgreSQL full-text index is the way out, but SQLite (the test database)
     * has no equivalent.
     *
     * @param bool|null             $favorite null searches both, true or false restricts to one list
     * @param ConversationType|null $type     null searches every type; defaults to CHAT alone
     * @param bool|null             $archived null searches both; defaults to what is not archived
     *
     * @return list<Conversation>
     */
    public function searchByOwner(User $user, string $query = '', ?bool $favorite = null, int $limit = self::PAGE_SIZE, int $offset = 0, ?ConversationType $type = ConversationType::CHAT, ?bool $archived = false): array
    {
        return $this->ownedBy($user, $query, $favorite, $type, $archived)
            ->orderBy('c.lastActivityAt', \SortDirection::Descending)
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * What the assistant may recall: the owner's own chats, archived or not, from the conversations whose
     * content already feeds their memory (web and direct). Never the one running.
     *
     * @return list<Conversation>
     */
    public function searchForAssistant(User $user, string $query, ?Conversation $except, int $limit): array
    {
        $qb = $this->ownedBy($user, $query, null, ConversationType::CHAT, null)
            ->andWhere('c.surface IN (:surfaces)')
            ->setParameter('surfaces', [ConversationSurface::WEB->value, ConversationSurface::DIRECT->value])
            ->orderBy('c.lastActivityAt', \SortDirection::Descending)
            ->setMaxResults($limit);

        if (null !== $except) {
            $qb->andWhere('c != :except')->setParameter('except', $except);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * The same scope as searchForAssistant(): a foreign, temporary or unknown id simply has no row.
     *
     * @throws \InvalidArgumentException on something that is not a uuid
     */
    public function findOneForAssistant(User $user, string $uuid, ?Conversation $except): ?Conversation
    {
        $conversation = $this->createQueryBuilder('c')
            ->andWhere('c.owner = :owner')
            ->andWhere('c.uuid = :uuid')
            ->andWhere('c.temporary = false')
            ->andWhere('c.type = :type')
            ->andWhere('c.surface IN (:surfaces)')
            ->setParameter('owner', $user)
            ->setParameter('uuid', Uuid::fromString($uuid), UuidType::NAME)
            ->setParameter('type', ConversationType::CHAT)
            ->setParameter('surfaces', [ConversationSurface::WEB->value, ConversationSurface::DIRECT->value])
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $except && $conversation === $except ? null : $conversation;
    }

    // every type, favourites included: the total the listing shows next to its title
    public function countByOwner(User $user, string $query, bool $archived): int
    {
        return (int) $this->ownedBy($user, $query, null, null, $archived)
            ->select('COUNT(c.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function ownedBy(User $user, string $query, ?bool $favorite, ?ConversationType $type, ?bool $archived): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.owner = :user')
            // a temporary conversation is only ever reached by its address
            ->andWhere('c.temporary = false')
            ->andWhere(self::ON_WEB)
            ->setParameter('user', $user);

        if (null !== $type) {
            $qb->andWhere('c.type = :type')->setParameter('type', $type);
        }

        if (null !== $favorite) {
            $qb->andWhere('c.favorite = :favorite')->setParameter('favorite', $favorite);
        }

        if (null !== $archived) {
            $qb->andWhere($archived ? 'c.archivedAt IS NOT NULL' : 'c.archivedAt IS NULL');
        }

        $query = trim($query);
        if ('' !== $query) {
            $body = $this->getEntityManager()->createQueryBuilder()
                ->select('m.id')
                ->from(ChatMessage::class, 'm')
                ->andWhere('m.conversation = c')
                ->andWhere('m.error = false')
                // DQL only accepts a literal after ESCAPE, never a bound parameter
                ->andWhere("LOWER(m.content) LIKE :q ESCAPE '!'");

            $qb
                ->andWhere($qb->expr()->orX(
                    "LOWER(c.title) LIKE :q ESCAPE '!'",
                    $qb->expr()->exists($body->getDQL()),
                ))
                // lowercased here rather than relying on the collation. Note LOWER() is
                // ASCII-only on SQLite, so an accented letter only matches case-insensitively on
                // PostgreSQL, and "cafe" never finds "café" — acceptable, and the alternative is a
                // per-platform branch.
                // The wildcards a user may legitimately type are escaped with '!' itself:
                // addcslashes() would prefix a backslash, which LIKE ... ESCAPE '!' reads as a
                // literal character and the pattern would never match.
                ->setParameter('q', LikePattern::contains($query));
        }

        return $qb;
    }

    /**
     * @return list<Conversation>
     */
    public function findRecentByDevice(UserDevice $device, int $limit = 20, ?string $workspaceKey = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.device = :device')
            ->andWhere('c.type = :type')
            ->setParameter('device', $device)
            ->setParameter('type', ConversationType::CHAT);

        // one folder of the device only: a conversation started elsewhere describes another project
        if (null !== $workspaceKey) {
            $qb->andWhere('c.workspaceKey = :workspace')->setParameter('workspace', $workspaceKey);
        }

        return $qb
            ->orderBy('c.lastActivityAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Conversation>
     */
    public function findByOwner(User $user): array
    {
        return $this->searchByOwner($user, favorite: false);
    }

    /**
     * @return list<Conversation>
     */
    public function findFavoritesByOwner(User $user): array
    {
        return $this->searchByOwner($user, favorite: true);
    }

    /**
     * @return list<Conversation>
     */
    public function findByProject(Project $project): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.project = :project')
            ->andWhere('c.type = :type')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere(self::ON_WEB)
            ->setParameter('project', $project)
            ->setParameter('type', ConversationType::CHAT)
            ->orderBy('c.createdAt', \SortDirection::Descending)
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();
    }

    /**
     * Newest conversation activity in a project — the project's own updatedAt only moves when it is
     * edited, which is not what "last activity" means to a user.
     */
    public function findLastActivityAt(Project $project): ?\DateTimeImmutable
    {
        $value = $this->createQueryBuilder('c')
            ->select('MAX(c.lastActivityAt)')
            ->andWhere('c.project = :project')
            ->andWhere('c.type = :type')
            ->andWhere(self::ON_WEB)
            ->setParameter('project', $project)
            ->setParameter('type', ConversationType::CHAT)
            ->getQuery()
            ->getSingleScalarResult();

        // aggregates come back as a raw scalar, never as a mapped DateTime
        return null !== $value ? new \DateTimeImmutable((string) $value) : null;
    }

    /**
     * Conversations holding at least $minNewChars of text the consolidation pass has never read.
     * The threshold belongs in the query, not in the caller's loop: a conversation whose unread tail
     * is a bare "thanks" never grows, so filtered afterwards it would keep one of the $limit slots
     * (oldest activity first) every night and, once enough of them pile up, starve the recent ones.
     * Deliberately blind to c.summary: the raw rows are never deleted, so the transcript is always
     * the faithful source — gating long-term memory on the working-memory fold is what kept short
     * conversations, i.e. most of them, from ever producing a souvenir.
     *
     * Scheduled channels are excluded: runScheduledTask() persists no user row, so they are
     * assistant monologues from which "facts about the human user" can only ever be NONE — and they
     * grow daily, which would mean one wasted LLM call per user per night, forever.
     *
     * Terminal conversations are excluded too: long-term memory is about the person, and a CLI
     * transcript is code, file contents and command output — never something to mine for facts.
     *
     * So are temporary conversations: staying out of memory is what they are for.
     *
     * @return list<Conversation>
     */
    public function findConsolidationCandidates(User $owner, int $limit, int $minNewChars, bool $ignoreMarks = false): array
    {
        $qb = $this->createQueryBuilder('c');

        $unread = $this->getEntityManager()->createQueryBuilder()
            ->select('COALESCE(SUM(LENGTH(m.content)), 0)')
            ->from(ChatMessage::class, 'm')
            ->andWhere('m.conversation = c')
            ->andWhere('m.error = false');

        if (!$ignoreMarks) {
            $unread->andWhere($qb->expr()->orX(
                'c.consolidatedUntilId IS NULL',
                'm.id > c.consolidatedUntilId',
            ));
        }

        return $qb
            ->andWhere('c.owner = :owner')
            ->andWhere('c.type = :type')
            ->andWhere('c.surface IN (:surfaces)')
            ->andWhere('c.temporary = false')
            ->andWhere('('.$unread->getDQL().') >= :minNewChars')
            ->setParameter('owner', $owner)
            ->setParameter('minNewChars', max(1, $minNewChars))
            ->setParameter('type', ConversationType::CHAT)
            ->setParameter('surfaces', self::REMEMBERED_SURFACES)
            ->orderBy('c.lastActivityAt', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The conversations of a person worth reading together: web chats, not temporary, active since
     * a date (all of them with none), the most recent first.
     *
     * @return list<Conversation>
     */
    public function findActiveSince(User $owner, ?\DateTimeImmutable $since, int $limit): array
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.owner = :owner')
            ->andWhere('c.type = :type')
            ->andWhere('c.surface IN (:surfaces)')
            ->andWhere('c.temporary = false')
            ->setParameter('owner', $owner)
            ->setParameter('type', ConversationType::CHAT)
            ->setParameter('surfaces', self::REMEMBERED_SURFACES)
            ->orderBy('c.lastActivityAt', \SortDirection::Descending)
            ->setMaxResults($limit);

        if (null !== $since) {
            $qb->andWhere('c.lastActivityAt > :since')->setParameter('since', $since);
        } else {
            $qb->andWhere('c.lastActivityAt IS NOT NULL');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Same targeted-UPDATE approach as persistReadMark(), for an unrelated reason: this one is not
     * about updatedAt any more (that no longer drives "Recents" or isUnread() — see
     * Conversation::$lastActivityAt). It bypasses flush() because the caller must not set these on
     * the entity either — a mutated entity stays dirty in the UnitOfWork and the next flush() of
     * the pass writes it back through the ORM, undoing the bypass. Detaching it instead was worse —
     * the ChatMessage rows the pass just read still point at it, and the next flush walks into a
     * "new entity found through the association graph" on every single run.
     */
    public function persistConsolidationMark(int $conversationId, int $untilId): void
    {
        $this->updateColumn($conversationId, 'consolidatedUntilId', $untilId);
    }

    /**
     * Makes every conversation the extraction pass reads (same filters as findConsolidationCandidates())
     * unread again, for `ada:memory:maintenance --full`. Targeted UPDATE for the same reason as
     * persistConsolidationMark(); the per-theme comparison keeps a replay from duplicating known facts.
     */
    public function resetConsolidationMarks(User $owner): int
    {
        return (int) $this->createQueryBuilder('c')
            ->update()
            ->set('c.consolidatedUntilId', ':none')
            ->where('c.owner = :owner')
            ->andWhere('c.type = :type')
            ->andWhere('c.surface IN (:surfaces)')
            ->andWhere('c.temporary = false')
            ->andWhere('c.consolidatedUntilId IS NOT NULL')
            ->setParameter('none', null)
            ->setParameter('owner', $owner)
            ->setParameter('type', ConversationType::CHAT)
            ->setParameter('surfaces', self::REMEMBERED_SURFACES)
            ->getQuery()
            ->execute();
    }

    /**
     * Writes a working-memory fold only if no other fold moved the watermark since it was read, so
     * two folds racing (the worker's after a turn, a manual one) cannot move it backwards. Also
     * clears the context gauge: the context just shrank. A targeted UPDATE, like the marks above:
     * a fold is not activity and must not re-stamp updatedAt.
     */
    public function persistFold(int $conversationId, ?int $expectedWatermark, int $newWatermark, string $summary): bool
    {
        $query = $this->createQueryBuilder('c')
            ->update()
            ->set('c.summary', ':summary')
            ->set('c.summarizedUntilId', ':newWatermark')
            ->set('c.contextTokens', 'NULL')
            ->where('c.id = :id')
            ->setParameter('summary', $summary)
            ->setParameter('newWatermark', $newWatermark)
            ->setParameter('id', $conversationId);

        if (null === $expectedWatermark || 0 === $expectedWatermark) {
            $query->andWhere('c.summarizedUntilId IS NULL OR c.summarizedUntilId = 0');
        } else {
            $query->andWhere('c.summarizedUntilId = :expected')->setParameter('expected', $expectedWatermark);
        }

        return $query->getQuery()->execute() > 0;
    }

    // same formula as Conversation::isUnread(); spans chat + scheduled (no type filter) since
    // both drive the app badge. No IS NOT NULL needed on lastActivityAt: NULL > x is NULL, so a
    // never-active row is already excluded. A temporary or an archived conversation is in no list:
    // it cannot be the one the badge points at.
    public function countUnreadByOwner(User $owner): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.owner = :owner')
            ->andWhere('c.temporary = false')
            ->andWhere(self::ON_WEB)
            ->andWhere('c.lastReadAt IS NOT NULL')
            ->andWhere('c.lastActivityAt > c.lastReadAt')
            ->andWhere('c.archivedAt IS NULL')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<Conversation>
     */
    public function findExpiredTemporary(\DateTimeImmutable $threshold, int $limit): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.temporary = true')
            ->andWhere('c.lastActivityAt < :threshold')
            ->setParameter('threshold', $threshold)
            ->orderBy('c.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The terminal conversations nothing happened in since $threshold, shared with the web app or not.
     *
     * @return list<Conversation>
     */
    public function findExpiredTerminal(\DateTimeImmutable $threshold, int $limit): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.surface = :surface')
            ->andWhere('c.lastActivityAt < :threshold')
            ->setParameter('surface', ConversationSurface::CLI)
            ->setParameter('threshold', $threshold)
            ->orderBy('c.id', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    // takes the row lock before the flush inserts a child row and updates the conversation, so two
    // writers of one conversation (a second message, a retry) queue up instead of interleaving
    public function flushLocked(int $conversationId): void
    {
        $em = $this->getEntityManager();
        $connection = $em->getConnection();
        $table = $em->getClassMetadata(Conversation::class)->getTableName();

        $em->wrapInTransaction(static function () use ($em, $connection, $table, $conversationId): void {
            // the SQLite test database has no row locks (DBAL refuses FOR UPDATE there)
            if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
                $connection->createQueryBuilder()
                    ->select('id')
                    ->from($table)
                    ->where('id = :id')
                    ->setParameter('id', $conversationId)
                    ->forUpdate()
                    ->executeQuery();
            }
            $em->flush();
        });
    }

    // Writes last_read_at with a direct UPDATE rather than through flush(). No longer load-bearing
    // for the unread state — $lastActivityAt (not $updatedAt) drives isUnread() now, and nothing
    // re-stamps that behind our back. It stays because the caller is a GET
    // (ChatController::show()): a flush() there would write out the request's whole UnitOfWork for
    // a single column.
    // a targeted UPDATE: written by the worker at the start of a turn, whatever that turn then flushes
    public function persistMemorySnapshot(Conversation $conversation, ?string $snapshot, PrivacyLevel $level): void
    {
        $this->createQueryBuilder('c')
            ->update()
            ->set('c.memorySnapshot', ':snapshot')
            ->set('c.memorySnapshotLevel', ':level')
            ->where('c.id = :id')
            ->setParameter('snapshot', $snapshot)
            ->setParameter('level', $level->value)
            ->setParameter('id', $conversation->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * What the owner removes, corrects or reclassifies must stop being sent at once: their open
     * conversations render their memory again on their next turn.
     */
    public function forgetMemorySnapshots(User $owner): int
    {
        return (int) $this->createQueryBuilder('c')
            ->update()
            ->set('c.memorySnapshot', ':none')
            ->set('c.memorySnapshotLevel', ':none')
            ->where('c.owner = :owner')
            ->andWhere('c.memorySnapshotLevel IS NOT NULL')
            ->setParameter('none', null)
            ->setParameter('owner', $owner)
            ->getQuery()
            ->execute();
    }

    public function persistReadMark(Conversation $conversation): void
    {
        $this->updateColumn((int) $conversation->getId(), 'lastReadAt', $conversation->getLastReadAt());
    }

    // a targeted UPDATE too, but for another reason: the worker reads the binding to route the turn's tool
    // calls, so it must be written before the message is dispatched, whatever flush comes later
    public function persistDeviceSession(Conversation $conversation, ?DeviceSession $session): void
    {
        $this->updateColumn((int) $conversation->getId(), 'deviceSession', $session);
    }

    /**
     * The device and the device session a conversation's tools run on, read fresh from the table (raw
     * DBAL: the turn lock must see a binding written by another process a moment ago).
     *
     * @return array{0: int|null, 1: int|null}
     */
    public function findDeviceBinding(int $conversationId): array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT device_id, device_session_id FROM conversation WHERE id = ?',
            [$conversationId],
        );

        if (false === $row) {
            return [null, null];
        }

        return [null === $row['device_id'] ? null : (int) $row['device_id'], null === $row['device_session_id'] ? null : (int) $row['device_session_id']];
    }

    // same targeted-UPDATE rationale as persistReadMark(): toggling favorite through a normal
    // flush() would still re-stamp updatedAt via TimestampableTrait's #[ORM\PreUpdate] — harmless
    // now that ordering/unread run off lastActivityAt, but there is no reason to pay for a whole
    // UnitOfWork flush for one boolean column.
    public function persistFavoriteMark(Conversation $conversation): void
    {
        $this->updateColumn((int) $conversation->getId(), 'favorite', $conversation->isFavorite());
    }

    // same targeted-UPDATE rationale as persistFavoriteMark(): moving a conversation between
    // projects through a normal flush() would still re-stamp updatedAt, but that no longer drives
    // "Recents" or the unread dot — this is purely an optimization now, not a correctness guard.
    public function persistProjectMark(Conversation $conversation): void
    {
        $this->updateColumn((int) $conversation->getId(), 'project', $conversation->getProject());
    }

    // same targeted-UPDATE rationale as persistFavoriteMark(): archiving is tidying, not an edit
    public function persistArchiveMark(Conversation $conversation): void
    {
        $this->updateColumn((int) $conversation->getId(), 'archivedAt', $conversation->getArchivedAt(), Types::DATETIME_IMMUTABLE);
    }

    /**
     * The conversations of a bulk request that are the user's: ownership is part of the query, so a
     * foreign or unknown uuid simply has no row.
     *
     * @param list<string> $uuids
     *
     * @return list<Conversation>
     */
    public function findByOwnerAndUuids(User $owner, array $uuids): array
    {
        if ([] === $uuids) {
            return [];
        }

        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.owner = :owner')
            // in no list, so never part of a selection
            ->andWhere('c.temporary = false')
            ->andWhere(self::ON_WEB)
            ->setParameter('owner', $owner);

        // one typed parameter each: how a uuid is stored (native or binary) is the platform's, and an
        // array parameter cannot carry a Doctrine type
        $any = [];
        foreach ($uuids as $i => $uuid) {
            $any[] = 'c.uuid = :uuid'.$i;
            $qb->setParameter('uuid'.$i, Uuid::fromString($uuid), UuidType::NAME);
        }

        return $qb->andWhere($qb->expr()->orX(...$any))->getQuery()->getResult();
    }

    /**
     * @param list<int> $ids
     */
    public function archiveMany(User $owner, array $ids, ?\DateTimeImmutable $at): void
    {
        $this->updateColumn($ids, 'archivedAt', $at, Types::DATETIME_IMMUTABLE, $owner);
    }

    /**
     * @param list<int> $ids
     */
    public function moveMany(User $owner, array $ids, ?Project $project): void
    {
        $this->updateColumn($ids, 'project', $project, owner: $owner);
    }

    /**
     * One column of one row (or of the owner's rows among $ids), written without touching the rest of the entity.
     *
     * @param int|list<int> $ids
     */
    private function updateColumn(int|array $ids, string $field, mixed $value, ?string $type = null, ?User $owner = null): void
    {
        $query = $this->createQueryBuilder('c')
            ->update()
            ->set('c.'.$field, ':value')
            ->where('c.id IN (:ids)')
            ->setParameter('value', $value, $type)
            ->setParameter('ids', (array) $ids);

        if (null !== $owner) {
            $query->andWhere('c.owner = :owner')->setParameter('owner', $owner);
        }

        $query->getQuery()->execute();
    }
}

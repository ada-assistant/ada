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

namespace App\Artifact;

use App\Artifact\Search\PassageSplitter;
use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\Conversation;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Repository\ArtifactVersionRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The one place an artifact is written, whoever writes it: size, storage quota and the number of versions
 * kept are decided here, so a tool and the editor cannot disagree.
 */
final readonly class ArtifactWriter
{
    public function __construct(
        private StorageQuota $storage,
        private ArtifactVersionRepository $versions,
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ada:ADA_ARTIFACT_MAX_CONTENT_KB)%')]
        private int $maxContentKb = 512,
        #[Autowire('%env(int:ada:ADA_ARTIFACT_MAX_VERSIONS)%')]
        private int $maxVersions = 50,
    ) {
    }

    public function create(User $owner, ArtifactType $type, string $title, string $content, ArtifactAuthor $author, PrivacyLevel $privacy = PrivacyLevel::PRIVATE, ?Conversation $conversation = null): Artifact
    {
        $artifact = new Artifact($owner, $type, $title, $privacy, $conversation);
        $this->append($artifact, $content, $author);
        $this->entityManager->persist($artifact);
        $this->entityManager->flush();

        return $artifact;
    }

    /**
     * A document the user imported: the text read from its file is the one version it will ever have. The
     * artifact is handed back unpersisted, since its file has to be on disk before its row exists.
     */
    public function import(User $owner, string $filename, string $text, string $mime, int $fileBytes, bool $truncated, ?Project $project = null): Artifact
    {
        $artifact = Artifact::imported($owner, $filename, $mime, $fileBytes, $truncated, $project);
        $this->append($artifact, $text, ArtifactAuthor::USER);

        return $artifact;
    }

    /**
     * A new version holding the whole content. Writing what is already there changes nothing.
     *
     * The artifact is read again under a row lock first: the worker keeps its copy for a whole turn while the
     * editor writes from another process, and a version numbered from a stale copy would collide with theirs.
     * Anything set on the artifact and not flushed yet is lost to that read: write first, rename after.
     *
     * @param int|null $onTopOf the version the writer started from, when a newer one must not be covered unseen
     */
    public function revise(Artifact $artifact, string $content, ArtifactAuthor $author, ?int $onTopOf = null): ArtifactVersion
    {
        return $this->locked($artifact, function () use ($artifact, $content, $author, $onTopOf): ArtifactVersion {
            if (null !== $onTopOf && $onTopOf !== $artifact->getCurrentVersion()) {
                throw new ArtifactRefused(ArtifactRefused::CONFLICT, \sprintf('The artifact is at version %d, no longer at version %d.', $artifact->getCurrentVersion(), $onTopOf));
            }

            return $this->replace($artifact, $this->versions->findVersion($artifact), $content, $author);
        });
    }

    /**
     * A new version where one passage of the current source is replaced. The passage is looked for in the
     * source read under the lock, never in a copy the caller read earlier.
     */
    public function amend(Artifact $artifact, string $old, string $new, ArtifactAuthor $author): ArtifactVersion
    {
        return $this->locked($artifact, function () use ($artifact, $old, $new, $author): ArtifactVersion {
            $current = $this->versions->findVersion($artifact);
            $source = $current?->getContent() ?? '';
            $old = self::normalize($old);
            $count = '' === $old ? 0 : substr_count($source, $old);
            if (0 === $count) {
                throw new ArtifactRefused(ArtifactRefused::PASSAGE_NOT_FOUND, '"old_text" is not in the artifact. It must match the current source exactly, spaces and line breaks included: read it with artifact_read first.');
            }
            if ($count > 1) {
                throw new ArtifactRefused(ArtifactRefused::PASSAGE_AMBIGUOUS, \sprintf('"old_text" occurs %d times in the artifact. Include more of the surrounding text so it occurs once.', $count));
            }

            return $this->replace($artifact, $current, str_replace($old, $new, $source), $author);
        });
    }

    // going back is a new version too: nothing after the restored one is lost
    public function restore(Artifact $artifact, int $number): ArtifactVersion
    {
        return $this->locked($artifact, function () use ($artifact, $number): ArtifactVersion {
            $version = $this->versions->findVersion($artifact, $number)
                ?? throw new ArtifactRefused(ArtifactRefused::UNKNOWN_VERSION, \sprintf('Version %d is not kept any more.', $number));

            return $this->replace($artifact, $this->versions->findVersion($artifact), $version->getContent(), ArtifactAuthor::USER);
        });
    }

    private function replace(Artifact $artifact, ?ArtifactVersion $current, string $content, ArtifactAuthor $author): ArtifactVersion
    {
        if (null !== $current && $current->getContent() === self::normalize($content)) {
            return $current;
        }

        $version = $this->append($artifact, $content, $author);
        $this->prune($artifact);

        return $version;
    }

    /**
     * The transaction is driven by hand: wrapInTransaction() closes the entity manager on any exception, and
     * a refused write is an ordinary answer that must leave the rest of the turn standing.
     *
     * @param \Closure(): ArtifactVersion $write
     */
    private function locked(Artifact $artifact, \Closure $write): ArtifactVersion
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->refresh($artifact, LockMode::PESSIMISTIC_WRITE);
            if ($artifact->getType()->isReadOnly()) {
                throw new ArtifactRefused(ArtifactRefused::READ_ONLY, 'An imported document cannot be changed: its source is the text of the file. Put what you want to write in a new artifact.');
            }
            $version = $write();
            $this->entityManager->flush();
            $connection->commit();

            return $version;
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    private function append(Artifact $artifact, string $content, ArtifactAuthor $author): ArtifactVersion
    {
        $content = self::normalize($content);
        $this->check($artifact, $content);

        $version = new ArtifactVersion($artifact, $artifact->getCurrentVersion() + 1, $content, $author);
        $artifact->addVersion($version);
        // what a temporary conversation made is never searched; an artifact of markup never had passages to drop
        if ($artifact->getType()->isSearchable() && !$artifact->isTemporary()) {
            $artifact->index(PassageSplitter::split($content));
        }

        return $version;
    }

    private function check(Artifact $artifact, string $content): void
    {
        if ('' === trim($content)) {
            throw new ArtifactRefused(ArtifactRefused::EMPTY, 'The content is empty.');
        }

        if (ArtifactType::SVG === $artifact->getType() && 1 !== preg_match('/^\s*(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*<svg[\s>]/s', $content)) {
            throw new ArtifactRefused(ArtifactRefused::INVALID, 'An svg artifact is one <svg> element and nothing else.');
        }

        $bytes = \strlen($content);
        // the text of an upload is bounded where it is extracted, by its own cap
        if (!$artifact->getType()->isReadOnly() && $bytes > $this->maxContentKb * 1024) {
            throw new ArtifactRefused(ArtifactRefused::TOO_LARGE, \sprintf('The content is %d kB, over the %d kB an artifact may hold. Make it shorter or split it.', (int) ceil($bytes / 1024), $this->maxContentKb));
        }

        if (!$this->storage->hasRoomFor($artifact->getOwner(), $bytes)) {
            throw new ArtifactRefused(ArtifactRefused::STORAGE_FULL, \sprintf('The storage space is full (%d MB). Nothing was saved: tell the user to delete files or artifacts from their library.', $this->storage->megabytes()));
        }
    }

    private function prune(Artifact $artifact): void
    {
        foreach ($this->versions->findBeyond($artifact, max(1, $this->maxVersions)) as $old) {
            $artifact->release($old->getByteSize());
            $this->entityManager->remove($old);
        }
    }

    private static function normalize(string $content): string
    {
        return str_replace(["\r\n", "\r"], "\n", $content);
    }
}

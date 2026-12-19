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

use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\Repository\ArtifactRepository;
use App\Repository\ArtifactVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The one place an artifact is written, whoever writes it: size, storage quota and the number of versions
 * kept are decided here, so a tool and the editor cannot disagree.
 */
final readonly class ArtifactWriter
{
    public function __construct(
        private ArtifactRepository $artifacts,
        private ArtifactVersionRepository $versions,
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ADA_ARTIFACT_MAX_CONTENT_KB)%')]
        private int $maxContentKb = 512,
        #[Autowire('%env(int:ADA_ARTIFACT_MAX_VERSIONS)%')]
        private int $maxVersions = 50,
        #[Autowire('%env(int:ADA_STORAGE_MAX_MB)%')]
        private int $maxStorageMb = 500,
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
     * A new version holding the whole content. Writing what is already there changes nothing.
     */
    public function revise(Artifact $artifact, string $content, ArtifactAuthor $author): ArtifactVersion
    {
        $current = $this->versions->findVersion($artifact);
        if (null !== $current && $current->getContent() === self::normalize($content)) {
            return $current;
        }

        $version = $this->append($artifact, $content, $author);
        $this->prune($artifact);
        $this->entityManager->flush();

        return $version;
    }

    // going back is a new version too: nothing after the restored one is lost
    public function restore(Artifact $artifact, int $number): ArtifactVersion
    {
        $version = $this->versions->findVersion($artifact, $number)
            ?? throw new ArtifactRefused(ArtifactRefused::UNKNOWN_VERSION, \sprintf('Version %d is not kept any more.', $number));

        return $this->revise($artifact, $version->getContent(), ArtifactAuthor::USER);
    }

    public function storageLimit(): int
    {
        return $this->maxStorageMb * 1024 * 1024;
    }

    private function append(Artifact $artifact, string $content, ArtifactAuthor $author): ArtifactVersion
    {
        $content = self::normalize($content);
        $this->check($artifact, $content);

        $version = new ArtifactVersion($artifact, $artifact->getCurrentVersion() + 1, $content, $author);
        $artifact->addVersion($version);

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
        if ($bytes > $this->maxContentKb * 1024) {
            throw new ArtifactRefused(ArtifactRefused::TOO_LARGE, \sprintf('The content is %d kB, over the %d kB an artifact may hold. Make it shorter or split it.', (int) ceil($bytes / 1024), $this->maxContentKb));
        }

        if ($this->artifacts->storageUsed($artifact->getOwner()) + $bytes > $this->storageLimit()) {
            throw new ArtifactRefused(ArtifactRefused::STORAGE_FULL, \sprintf('The storage space is full (%d MB). Nothing was saved: tell the user to delete files or artifacts from their library.', $this->maxStorageMb));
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

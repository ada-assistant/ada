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

use App\Attachment\AttachmentException;
use App\Attachment\UploadValidator;
use App\Entity\Artifact;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Documents the user puts in their library: each becomes an artifact whose source is the text read from the
 * file. The batch is taken whole or not at all.
 */
final readonly class ArtifactImporter
{
    public function __construct(
        private UploadValidator $validator,
        private ArtifactWriter $writer,
        private StorageQuota $storage,
        private UploadedFileStorage $files,
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ada:ADA_ARTIFACT_MAX_FILE_CHARS)%')]
        private int $maxFileChars = 400_000,
    ) {
    }

    /**
     * @param list<UploadedFile> $uploads
     *
     * @return list<Artifact>
     *
     * @throws AttachmentException
     */
    public function import(User $owner, array $uploads, ?Project $project = null): array
    {
        $prepared = $this->validator->prepare($uploads, false, $this->maxFileChars);
        if ([] === $prepared) {
            throw new AttachmentException('artifact.import.none');
        }

        $bytes = 0;
        foreach ($prepared as $file) {
            // a scanned document has no text layer: there would be nothing to read nor to search
            if ('' === trim((string) $file->text)) {
                throw new AttachmentException('artifact.import.no_text', 422, ['name' => $file->filename]);
            }
            $bytes += $file->size + \strlen((string) $file->text);
        }
        if (!$this->storage->hasRoomFor($owner, $bytes)) {
            throw $this->full();
        }

        $artifacts = [];
        try {
            foreach ($prepared as $file) {
                $artifact = $this->writer->import($owner, $file->filename, (string) $file->text, $file->mime, $file->size, $file->truncated, $project);
                $artifacts[] = $artifact;
                $this->files->write($artifact, $file->file->getPathname());
                $this->entityManager->persist($artifact);
            }
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            // no row will ever point at them
            foreach ($artifacts as $artifact) {
                $this->files->delete($artifact);
            }

            throw $e instanceof ArtifactRefused ? $this->full($e) : $e;
        }

        return $artifacts;
    }

    private function full(?\Throwable $previous = null): AttachmentException
    {
        return new AttachmentException('artifact.refused.storage_full', 413, [], $previous);
    }
}

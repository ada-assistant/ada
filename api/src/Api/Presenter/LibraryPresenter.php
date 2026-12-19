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

namespace App\Api\Presenter;

use App\Api\Resource\LibraryItemResource;
use App\Api\Resource\LibraryResource;
use App\Api\Resource\MediaResource;
use App\Artifact\StorageQuota;
use App\Entity\Artifact;
use App\Entity\GeneratedMedia;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\GeneratedMediaRepository;

/**
 * The library is a read model over two stores: artifacts and generated files have nothing else in common
 * than being what the assistant made for this user.
 */
final readonly class LibraryPresenter
{
    // per store; the listing is filtered and sorted by the client, like every other one
    private const int LIMIT = 500;

    public function __construct(
        private ArtifactRepository $artifacts,
        private GeneratedMediaRepository $media,
        private StorageQuota $storage,
    ) {
    }

    public function present(User $owner): LibraryResource
    {
        // one more than listed, to know whether something was left out
        $artifacts = $this->artifacts->findLibrary($owner, self::LIMIT + 1);
        $media = $this->media->findLibrary($owner, self::LIMIT + 1);
        $items = [
            ...array_map(self::artifact(...), \array_slice($artifacts, 0, self::LIMIT)),
            ...array_map(self::media(...), \array_slice($media, 0, self::LIMIT)),
        ];
        usort($items, static fn (LibraryItemResource $a, LibraryItemResource $b): int => $b->updatedAt <=> $a->updatedAt);

        return new LibraryResource($items, $this->storage->used($owner), $this->storage->limit(), \count($artifacts) > self::LIMIT || \count($media) > self::LIMIT);
    }

    private static function artifact(Artifact $artifact): LibraryItemResource
    {
        return new LibraryItemResource(
            $artifact->getUuid()->toRfc4122(),
            'artifact',
            $artifact->getType()->value,
            $artifact->getTitle(),
            $artifact->getByteSize(),
            $artifact->getUpdatedAt()->format(\DATE_ATOM),
            version: $artifact->getCurrentVersion(),
        );
    }

    private static function media(GeneratedMedia $media): LibraryItemResource
    {
        $uuid = $media->getUuid()->toRfc4122();
        // a file has its name; an image, a sound or a video is known by what was asked for
        $title = $media->getFilename() ?? mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', $media->getPrompt())), 0, 80, '…');

        return new LibraryItemResource(
            $uuid,
            'media',
            $media->getKind()->value,
            '' === $title ? $media->getKind()->value : $title,
            $media->getByteSize(),
            $media->getCreatedAt()->format(\DATE_ATOM),
            MediaResource::of($uuid, $media->getKind()->value)->url,
        );
    }
}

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

/**
 * A write the store would not take. The message is written for whoever asked, model or person; the reason
 * is the stable part.
 */
final class ArtifactRefused extends \DomainException
{
    public const string EMPTY = 'artifact_empty';
    public const string INVALID = 'artifact_invalid';
    public const string TOO_LARGE = 'artifact_too_large';
    public const string STORAGE_FULL = 'storage_full';
    public const string CONFLICT = 'artifact_conflict';
    public const string UNKNOWN_VERSION = 'artifact_version_not_found';
    public const string PASSAGE_NOT_FOUND = 'artifact_passage_not_found';
    public const string PASSAGE_AMBIGUOUS = 'artifact_passage_ambiguous';
    public const string READ_ONLY = 'artifact_read_only';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

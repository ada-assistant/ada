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

namespace App\Enum;

/**
 * What a model or a piece of memory may be exposed to. Fail-closed both ways, but in opposite
 * directions: an unrecognised *model* is PUBLIC (a third party we cannot vouch for), an
 * unclassified *souvenir* is PRIVATE (see Memory/MemoryFact defaults) — never share the same
 * default constant between the two.
 */
enum PrivacyLevel: string
{
    case PUBLIC = 'public';
    case PRIVATE = 'private';

    // the configuration models.<x>.privacy: absent or unrecognised reads as PUBLIC — a model this
    // install cannot vouch for is treated as a third party, not trusted by omission
    public static function fromConfig(mixed $raw): self
    {
        return self::PRIVATE->value === $raw ? self::PRIVATE : self::PUBLIC;
    }

    // PRIVATE reads everything; PUBLIC only reads what is itself PUBLIC
    public function canRead(self $classification): bool
    {
        return self::PRIVATE === $this || self::PUBLIC === $classification;
    }

    /**
     * The classifications this level may read — the shape every repository filter takes, so
     * "which levels" is answered once instead of re-derived at each call site.
     *
     * @return list<self>
     */
    public function readable(): array
    {
        return self::PRIVATE === $this ? [self::PUBLIC, self::PRIVATE] : [self::PUBLIC];
    }

    public function isPrivate(): bool
    {
        return self::PRIVATE === $this;
    }
}

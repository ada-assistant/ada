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
 * What an artifact is made of, which decides how the web app shows it: Markdown it renders itself
 * (document, slides), markup that only ever runs inside the isolated frame (html, diagram) or as an image (svg),
 * or source it only ever shows as text (code), whose title is its file name. An upload is a document the user
 * imported: its source is the text read from the file, which is kept beside it and never changes.
 */
enum ArtifactType: string
{
    case DOCUMENT = 'document';
    case SLIDES = 'slides';
    case HTML = 'html';
    case SVG = 'svg';
    case DIAGRAM = 'diagram';
    case CODE = 'code';
    case UPLOAD = 'upload';

    public function extension(): string
    {
        return match ($this) {
            self::DOCUMENT, self::SLIDES => 'md',
            self::HTML => 'html',
            self::SVG => 'svg',
            self::DIAGRAM => 'mmd',
            self::CODE, self::UPLOAD => 'txt',
        };
    }

    // whether the source is shown by a document of its own, served for the isolated frame
    public function isFramed(): bool
    {
        return self::HTML === $this || self::DIAGRAM === $this;
    }

    public function isReadOnly(): bool
    {
        return self::UPLOAD === $this;
    }

    // what is text to read; markup is found by its title
    public function isSearchable(): bool
    {
        return \in_array($this, [self::DOCUMENT, self::SLIDES, self::CODE, self::UPLOAD], true);
    }
}

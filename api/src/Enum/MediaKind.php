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
 * What a generated file is. The values of the first three are the "modalities.output" of a model in the configuration;
 * File is written by the assistant itself (App\Tool\File), no model is involved.
 */
enum MediaKind: string
{
    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case File = 'file';

    // what finfo may report for a file of this kind, folded onto one spelling each
    private const array ALIASES = [
        'application/ogg' => 'audio/ogg',
        'audio/x-wav' => 'audio/wav',
        'audio/vnd.wave' => 'audio/wav',
        'audio/x-flac' => 'audio/flac',
        'audio/x-hx-aac-adts' => 'audio/aac',
        'audio/x-m4a' => 'audio/mp4',
    ];

    public static function canonicalMime(string $mime): string
    {
        return self::ALIASES[$mime] ?? $mime;
    }

    /**
     * Mime type → file extension. svg is deliberately absent from the images: served from our
     * origin it would run script.
     *
     * @return array<string, string>
     */
    public function extensions(): array
    {
        return match ($this) {
            self::Image => ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'],
            self::Audio => ['audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/ogg' => 'ogg', 'audio/flac' => 'flac', 'audio/aac' => 'aac', 'audio/mp4' => 'm4a'],
            self::Video => ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'],
            // every text format shares text/plain; the name the user sees is GeneratedMedia::$filename
            self::File => [
                'text/plain' => 'txt',
                'text/csv' => 'csv',
                'application/pdf' => 'pdf',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            ],
        };
    }

    public static function extensionForMime(string $mime): string
    {
        foreach (self::cases() as $kind) {
            if (isset($kind->extensions()[$mime])) {
                return $kind->extensions()[$mime];
            }
        }

        return 'bin';
    }

    public function maxBytes(): int
    {
        return match ($this) {
            self::Image => 20 * 1024 * 1024,
            self::Audio => 25 * 1024 * 1024,
            self::Video => 50 * 1024 * 1024,
            self::File => 5 * 1024 * 1024,
        };
    }

    // a generation is a single paid call: the whole of it must fit under the chat transport's redelivery timeout
    public function maxDuration(): int
    {
        return self::Video === $this ? 300 : 180;
    }

    public function timeout(): int
    {
        return self::Video === $this ? 300 : 120;
    }
}

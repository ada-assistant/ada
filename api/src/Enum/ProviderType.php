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
 * What a provider of the configuration speaks: its own API through its Symfony AI bridge, or the
 * OpenAI-compatible one every other server answers.
 */
enum ProviderType: string
{
    case GENERIC = 'generic';
    case ANTHROPIC = 'anthropic';
    case OPENAI = 'openai';
    case GEMINI = 'gemini';
    case MISTRAL = 'mistral';

    // OpenAI's data residency, as its bridge names it
    public const array REGIONS = ['EU', 'US'];

    // Anthropic's prompt cache: off, five minutes, an hour
    public const array CACHE_RETENTIONS = ['none', 'short', 'long'];

    public function label(): string
    {
        return match ($this) {
            self::GENERIC => 'OpenAI-compatible',
            self::ANTHROPIC => 'Anthropic',
            self::OPENAI => 'OpenAI',
            self::GEMINI => 'Google Gemini',
            self::MISTRAL => 'Mistral',
        };
    }

    // null: the address is the administrator's to give
    public function defaultBaseUrl(?string $region = null): ?string
    {
        return match ($this) {
            self::GENERIC => null,
            self::ANTHROPIC => 'https://api.anthropic.com',
            self::OPENAI => null === $region ? 'https://api.openai.com' : \sprintf('https://%s.api.openai.com', strtolower($region)),
            self::GEMINI => 'https://generativelanguage.googleapis.com',
            self::MISTRAL => 'https://api.mistral.ai',
        };
    }

    // the OpenAI bridge takes no address: it only knows its own
    public function acceptsBaseUrl(): bool
    {
        return self::OPENAI !== $this;
    }

    // the image, speech and video endpoints Ada calls are OpenAI's
    public function servesMedia(): bool
    {
        return self::GENERIC === $this || self::OPENAI === $this;
    }
}

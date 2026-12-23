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

namespace App\Ai\Platform\Dialect;

use App\Enum\ProviderType;

final class Dialects
{
    public static function of(ProviderType $type): ProviderDialect
    {
        return match ($type) {
            ProviderType::GENERIC => new GenericDialect(),
            ProviderType::ANTHROPIC => new AnthropicDialect(),
            ProviderType::OPENAI => new OpenAiDialect(),
            ProviderType::GEMINI => new GeminiDialect(),
            ProviderType::MISTRAL => new MistralDialect(),
        };
    }
}

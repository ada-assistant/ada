<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * Mirrors the server's own App\Tool\Support\ToolOutput — every local tool answers with a single
 * compact JSON text blob, the shape the model already expects from every other tool it calls.
 */
final class ToolOutput
{
    // a command's output can be binary or cut mid-character: substitute, never throw after the
    // command already ran. Slashes stay as they are: a model copies `<\/div>` into its next edit
    public static function encode(mixed $data): string
    {
        return json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

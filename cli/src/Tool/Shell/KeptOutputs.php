<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Shell;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Tool\ToolCallException;

/**
 * What the last commands printed in full, when their result had to be cut: the model reads the part
 * it needs with `shell_output` instead of running the command again. In memory, a few at a time,
 * gone with the process; an output belongs to the conversation that ran its command.
 */
final class KeptOutputs
{
    public const int MAX_KEPT = 5;
    public const int MAX_LINES = 500;
    private const int DEFAULT_LINES = 200;
    private const int MAX_LINE_CHARS = 400;
    private const int MAX_CHARS = 8_000;

    /** @var array<string, array{conversation: string, stdout: string, stderr: string}> */
    private array $outputs = [];

    public function __construct(private readonly ConversationHandle $conversation)
    {
    }

    public function keep(string $stdout, string $stderr): string
    {
        $id = bin2hex(random_bytes(4));
        $this->outputs[$id] = ['conversation' => $this->conversation->uuid() ?? '', 'stdout' => $stdout, 'stderr' => $stderr];
        $this->outputs = \array_slice($this->outputs, -self::MAX_KEPT, null, true);

        return $id;
    }

    /**
     * @param 'stdout'|'stderr' $stream
     * @param ?string           $search keeps the lines holding this text, whatever its case
     *
     * @return array<string, mixed>
     */
    public function read(string $id, string $stream, int $offset, ?int $limit, ?string $search): array
    {
        $kept = $this->outputs[$id] ?? null;
        if (null === $kept || $kept['conversation'] !== ($this->conversation->uuid() ?? '')) {
            throw ToolCallException::because(\sprintf('No output is kept under "%s": only the last %d cut outputs are, and they do not outlive ada. Run the command again, filtered (grep, tail) so that its output fits.', $id, self::MAX_KEPT));
        }

        $lines = '' === $kept[$stream] ? [] : (preg_split('/\r\n|\r|\n/', rtrim($kept[$stream], "\r\n")) ?: []);
        $limit = clamp($limit ?? self::DEFAULT_LINES, 1, self::MAX_LINES);
        $offset = max(1, $offset);

        $picked = [];
        $matches = 0;
        $size = 0;
        $more = false;
        foreach ($lines as $i => $line) {
            // the offset counts lines, or matches when a text is searched
            if (null !== $search) {
                if (false === mb_stripos($line, $search) || ++$matches < $offset) {
                    continue;
                }
            } elseif ($i + 1 < $offset) {
                continue;
            }

            if (\count($picked) >= $limit || $size > self::MAX_CHARS) {
                $more = true;
                if (null === $search) {
                    break;
                }

                // the matches are still counted to the end
                continue;
            }

            $text = ($i + 1).': '.(mb_strlen($line) > self::MAX_LINE_CHARS ? mb_substr($line, 0, self::MAX_LINE_CHARS).' […]' : $line);
            $picked[] = $text;
            $size += \strlen($text);
        }

        return [
            'output_id' => $id,
            'stream' => $stream,
            'total_lines' => \count($lines),
            ...(null === $search ? [] : ['search' => $search, 'matching_lines' => $matches]),
            'lines' => implode("\n", $picked),
            'more' => $more,
        ];
    }
}

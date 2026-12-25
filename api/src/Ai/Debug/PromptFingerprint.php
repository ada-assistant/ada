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

namespace App\Ai\Debug;

use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Tool\Tool;

/**
 * What a self-hosted backend's prompt cache actually keys on, hashed part by part: each `# `
 * section of the system message, the resolved tools[] block (names, descriptions and schemas, in
 * the order they are sent) and the head of the history window. Two fingerprints of the same
 * conversation that differ name the part that moved — which is the whole question when a turn
 * logs a cache_hit_ratio that suddenly dropped.
 */
final readonly class PromptFingerprint
{
    public const string TOOLS = 'tools';
    public const string HISTORY = 'history';

    /**
     * @param array<string, string> $sections  heading => sha256, in system-message order
     * @param list<string>          $toolNames
     */
    public function __construct(
        public array $sections,
        public string $tools,
        public array $toolNames,
        public string $history,
    ) {
    }

    /**
     * @param list<Tool> $tools
     */
    public static function fromRound(MessageBag $bag, array $tools): self
    {
        $sections = [];
        foreach (self::splitSections($bag) as $heading => $body) {
            $sections[$heading] = hash('sha256', $body);
        }

        $toolNames = [];
        $toolsBlob = '';
        foreach ($tools as $tool) {
            $toolNames[] = $tool->getName();
            $toolsBlob .= $tool->getName().'|'.$tool->getDescription().'|'.json_encode($tool->getParameters())."\n";
        }

        // the oldest message of the window: a working-memory fold moves the watermark and
        // replaces it, which is what tells a fold apart from a genuine prefix mutation. Text
        // only — every message is rebuilt with a fresh time-based id on every turn
        $head = '';
        foreach ($bag->getMessages() as $message) {
            if (!$message instanceof SystemMessage) {
                $head = $message->getRole()->value.':'.self::textOf($message);
                break;
            }
        }

        return new self($sections, hash('sha256', $toolsBlob), $toolNames, hash('sha256', $head));
    }

    /**
     * The parts that differ from $previous, in prompt order — sections first (a section present
     * on one side only counts as changed), then tools, then the history head.
     *
     * @return list<string>
     */
    public function diff(self $previous): array
    {
        $changed = [];
        foreach (array_keys($this->sections + $previous->sections) as $heading) {
            if (($this->sections[$heading] ?? null) !== ($previous->sections[$heading] ?? null)) {
                $changed[] = $heading;
            }
        }

        if ($this->tools !== $previous->tools) {
            $changed[] = self::TOOLS;
        }

        if ($this->history !== $previous->history) {
            $changed[] = self::HISTORY;
        }

        return $changed;
    }

    /**
     * diff() without the one change that costs a cache nothing before it: a block of tools that only
     * grew, which is what reading a skill does.
     *
     * @return list<string>
     */
    public function rewrites(self $previous): array
    {
        $grew = \array_slice($this->toolNames, 0, \count($previous->toolNames)) === $previous->toolNames;

        return array_values(array_filter($this->diff($previous), static fn (string $part): bool => self::TOOLS !== $part || !$grew));
    }

    /**
     * Short hashes, enough to eyeball two log lines side by side.
     *
     * @return array<string, string>
     */
    public function summary(): array
    {
        $short = static fn (string $hash): string => substr($hash, 0, 12);

        return [...array_map($short, $this->sections), self::TOOLS => $short($this->tools), self::HISTORY => $short($this->history)];
    }

    private static function textOf(MessageInterface $message): string
    {
        if ($message instanceof SystemMessage) {
            return (string) $message->getContent();
        }

        $parts = [];
        foreach ($message->getContent() as $content) {
            $parts[] = $content instanceof Text ? $content->getText() : $content::class;
        }

        return implode("\n", $parts);
    }

    /**
     * Splits the system message on its `# ` headings — the sections Ada's input processors
     * append (AbstractSystemSectionInputProcessor), plus the base prompt's own first heading.
     *
     * @return array<string, string> heading => full section text
     */
    private static function splitSections(MessageBag $bag): array
    {
        $system = $bag->getSystemMessage();
        if (null === $system) {
            return [];
        }

        $sections = [];
        foreach (preg_split('/\n\n(?=# )/', trim((string) $system->getContent())) ?: [] as $index => $chunk) {
            $heading = preg_match('/^# (.+)$/m', $chunk, $m) ? trim($m[1]) : 'section-'.$index;
            // a duplicated heading would silently overwrite the earlier one — keep both visible
            while (isset($sections[$heading])) {
                $heading .= ' (bis)';
            }
            $sections[$heading] = $chunk;
        }

        return $sections;
    }
}

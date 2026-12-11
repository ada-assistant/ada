<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Slash;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\XdgPaths;
use Ada\Cli\Tui\SlashCommandName;

/**
 * The commands saved as Markdown files: `<workspace>/.agents/commands/<name>.md` (a folder other
 * agents read too) and `~/.config/ada/commands/<name>.md`. A built-in name always wins, the project
 * wins over the user. The project's files are untrusted (a cloned repository): they are read through
 * PathGuard, so a link out of the workspace or a denied file is never opened, and all they can do is
 * write a message in the user's place.
 *
 * A file may start with a front matter holding a `description`; the rest is the prompt, in which
 * `$ARGUMENTS` stands for what follows the command.
 */
final class CustomCommands
{
    public const int MAX_BODY_LENGTH = 8_000;
    public const int MAX_COMMANDS = 50;
    private const int MAX_DESCRIPTION_LENGTH = 200;
    private const string PROJECT_DIR = '.agents/commands';

    /** @var array<string, CustomCommand> */
    private array $commands = [];

    public function __construct(
        private readonly PathGuard $pathGuard,
        private readonly ?string $userDir,
    ) {
        $this->reload();
    }

    public static function default(PathGuard $pathGuard): self
    {
        return new self($pathGuard, XdgPaths::configDir().'/commands');
    }

    public function reload(): void
    {
        $this->commands = [];

        foreach ([[$this->projectDir(), CustomCommand::PROJECT, true], [$this->userDir, CustomCommand::USER, false]] as [$dir, $source, $guarded]) {
            if (null === $dir || !is_dir($dir)) {
                continue;
            }

            $files = scandir($dir) ?: [];
            sort($files);
            foreach ($files as $file) {
                if (\count($this->commands) >= self::MAX_COMMANDS) {
                    return;
                }

                $command = $this->load($dir, $file, $source, $guarded);
                if (null !== $command && !isset($this->commands[$command->name])) {
                    $this->commands[$command->name] = $command;
                }
            }
        }
    }

    public function find(string $name): ?CustomCommand
    {
        return $this->commands[$name] ?? null;
    }

    /**
     * @return list<CustomCommand>
     */
    public function all(): array
    {
        $commands = array_values($this->commands);
        usort($commands, static fn (CustomCommand $a, CustomCommand $b): int => $a->name <=> $b->name);

        return $commands;
    }

    /**
     * @return list<CustomCommand>
     */
    public function matching(string $prefix): array
    {
        $prefix = strtolower($prefix);

        return array_values(array_filter(
            $this->all(),
            static fn (CustomCommand $command): bool => str_starts_with($command->name, $prefix),
        ));
    }

    private function projectDir(): ?string
    {
        try {
            return $this->pathGuard->resolve(self::PROJECT_DIR);
        } catch (PathRefusedException) {
            return null;
        }
    }

    private function load(string $dir, string $file, string $source, bool $guarded): ?CustomCommand
    {
        if (!str_ends_with($file, '.md')) {
            return null;
        }

        $name = substr($file, 0, -3);
        if (1 !== preg_match('/^[a-z0-9][a-z0-9-]*$/', $name) || null !== SlashCommandName::tryFrom($name)) {
            return null;
        }

        $path = $dir.'/'.$file;
        if ($guarded) {
            try {
                $path = $this->pathGuard->resolve(self::PROJECT_DIR.'/'.$file);
            } catch (PathRefusedException) {
                return null;
            }
        }

        if (!is_file($path)) {
            return null;
        }

        $content = @file_get_contents($path, length: self::MAX_BODY_LENGTH * 4 + 1024);
        if (false === $content) {
            return null;
        }

        [$description, $body] = self::split(str_replace("\r\n", "\n", $content));
        $body = trim($body);
        if ('' === $body || mb_strlen($body) > self::MAX_BODY_LENGTH) {
            return null;
        }

        return new CustomCommand($name, $description, $body, $source);
    }

    /**
     * @return array{0: ?string, 1: string} the description and the prompt
     */
    private static function split(string $content): array
    {
        if (!str_starts_with($content, "---\n")) {
            return [null, $content];
        }

        $end = strpos($content, "\n---", 3);
        if (false === $end) {
            return [null, $content];
        }

        $description = null;
        foreach (explode("\n", substr($content, 4, max(0, $end - 4))) as $line) {
            if (1 === preg_match('/^description\s*:\s*(.*)$/', $line, $match)) {
                $value = trim($match[1], " \t\"'");
                $description = '' === $value ? null : mb_substr($value, 0, self::MAX_DESCRIPTION_LENGTH);
            }
        }

        return [$description, substr($content, $end + 4)];
    }
}

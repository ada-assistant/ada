<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Api\Dto\UploadLimits;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PolicyException;
use Ada\Cli\Tui\TerminalText;

/**
 * The files waiting to go with the next message. A file leaves the machine, so every path goes through the
 * same PathGuard/DenyList as the agent's own reads, even though the human asked for it; the server stays the
 * authority on types (it opens the bytes), this only refuses early what it would refuse anyway.
 */
final class Attachments
{
    private const array IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    // office files are zip archives finfo cannot tell apart: the extension vouches, the server opens them
    private const array OFFICE_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods'];

    /** @var array<string, Attachment> by resolved path, in the order they were added */
    private array $items = [];

    public function __construct(
        private readonly PathGuard $guard,
        private UploadLimits $limits = new UploadLimits(10 * 1024 * 1024, 5, 30 * 1024 * 1024),
    ) {
    }

    public function useLimits(UploadLimits $limits): void
    {
        $this->limits = $limits;
    }

    public function add(string $path): Attachment
    {
        $path = self::unquote($path);
        $label = TerminalText::sanitize($path);
        if ('' === $path) {
            throw new AttachmentRefusedException('No file given.');
        }

        try {
            $resolved = $this->guard->resolve($path);
        } catch (PolicyException) {
            throw new AttachmentRefusedException(\sprintf('%s: refused by local policy (outside the workspace root or denied).', $label));
        }

        if (isset($this->items[$resolved])) {
            return $this->items[$resolved];
        }

        if (!is_file($resolved) || !is_readable($resolved)) {
            throw new AttachmentRefusedException(\sprintf('%s: not a readable file.', $label));
        }

        $name = TerminalText::sanitize(basename($resolved));
        $size = (int) filesize($resolved);
        if (0 === $size) {
            throw new AttachmentRefusedException(\sprintf('%s: the file is empty.', $name));
        }
        if ($size > $this->limits->maxFileBytes) {
            throw new AttachmentRefusedException(\sprintf('%s: %s is over the %s limit for one file.', $name, self::megabytes($size), self::megabytes($this->limits->maxFileBytes)));
        }
        if (\count($this->items) >= $this->limits->maxFiles) {
            throw new AttachmentRefusedException(\sprintf('At most %d files go with one message.', $this->limits->maxFiles));
        }
        if ($this->totalSize() + $size > $this->limits->maxTotalBytes) {
            throw new AttachmentRefusedException(\sprintf('%s: the files of one message may not exceed %s in total.', $name, self::megabytes($this->limits->maxTotalBytes)));
        }

        $mime = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($resolved);
        $isImage = \in_array($mime, self::IMAGE_MIMES, true);
        if (!$isImage && !$this->isSupportedDocument($resolved, $mime)) {
            throw new AttachmentRefusedException(\sprintf('%s: this type of file is not supported (images, PDF, Office documents and text files are).', $name));
        }

        return $this->items[$resolved] = new Attachment($resolved, $name, $mime, $size, $isImage);
    }

    /**
     * @throws AttachmentRefusedException when an image waits and the model cannot see
     */
    public function assertSendable(bool $tierSeesImages): void
    {
        if ($tierSeesImages) {
            return;
        }

        foreach ($this->items as $attachment) {
            if ($attachment->isImage) {
                throw new AttachmentRefusedException(\sprintf('%s is an image and the selected tier cannot read images: pick another tier or run /attach clear.', $attachment->name));
            }
        }
    }

    /**
     * @return list<Attachment>
     */
    public function all(): array
    {
        return array_values($this->items);
    }

    public function count(): int
    {
        return \count($this->items);
    }

    public function isEmpty(): bool
    {
        return [] === $this->items;
    }

    public function clear(): void
    {
        $this->items = [];
    }

    // a path dropped on a terminal arrives quoted or with escaped spaces
    private static function unquote(string $path): string
    {
        $path = trim($path);
        if (\strlen($path) >= 2 && \in_array($path[0], ['"', "'"], true) && $path[0] === $path[-1]) {
            return substr($path, 1, -1);
        }

        return str_replace('\ ', ' ', $path);
    }

    private function isSupportedDocument(string $resolved, string $mime): bool
    {
        if ('application/pdf' === $mime || \in_array(strtolower(pathinfo($resolved, \PATHINFO_EXTENSION)), self::OFFICE_EXTENSIONS, true)) {
            return true;
        }

        $handle = fopen($resolved, 'r');
        if (false === $handle) {
            return false;
        }
        $head = (string) fread($handle, 8192);
        fclose($handle);

        // the bytes have the last word, as on the server: a NUL is never text
        return !str_contains($head, "\0");
    }

    private function totalSize(): int
    {
        return array_sum(array_map(static fn (Attachment $a): int => $a->size, $this->items));
    }

    private static function megabytes(int $bytes): string
    {
        return \sprintf('%s MB', rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.'));
    }
}

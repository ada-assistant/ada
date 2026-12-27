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

namespace App\Attachment;

use App\Api\Resource\UploadLimitsResource;
use App\Enum\AttachmentKind;
use App\Enum\MediaKind;
use App\File\FilenameCleaner;
use App\File\GeneratedFileBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Decides what an upload is from its bytes — never from the name or the type the browser claims — and
 * refuses the whole batch if one file is wrong, so nothing is stored for a message that fails.
 */
final readonly class UploadValidator
{
    private const string PDF = 'application/pdf';

    // what finfo says about a source file, besides text/*
    private const array TEXT_MIMES = [
        'application/json', 'application/xml', 'application/javascript', 'application/x-javascript',
        'application/x-sh', 'application/x-httpd-php', 'application/x-yaml', 'application/sql', 'application/x-empty',
    ];

    private const array TABLE_EXTENSIONS = ['csv', 'tsv'];

    public function __construct(
        private AttachmentTextExtractor $extractor,
        private FilenameCleaner $names,
        #[Autowire('%env(int:ada:ADA_ATTACHMENT_MAX_FILE_MB)%')]
        private int $maxFileMb,
        #[Autowire('%env(int:ada:ADA_ATTACHMENT_MAX_PER_MESSAGE)%')]
        private int $maxPerMessage,
        #[Autowire('%env(int:ada:ADA_ATTACHMENT_MAX_TOTAL_MB)%')]
        private int $maxTotalMb,
        #[Autowire('%env(int:ada:ADA_ATTACHMENT_MAX_TEXT_CHARS)%')]
        private int $maxTextChars,
        private ?LoggerInterface $logger = null,
        private ?\Closure $iniReader = null,
    ) {
    }

    // what the client may send is the lower of Ada's limit and PHP's: a file PHP cuts never reaches `one()`
    public function limits(): UploadLimitsResource
    {
        return new UploadLimitsResource($this->fileLimit(), $this->maxPerMessage, $this->totalLimit());
    }

    private function fileLimit(): int
    {
        $limit = $this->maxFileMb * 1024 * 1024;
        foreach (['upload_max_filesize', 'post_max_size'] as $name) {
            $php = $this->iniBytes($name);
            if ($php > 0) {
                $limit = min($limit, $php);
            }
        }

        return $limit;
    }

    private function totalLimit(): int
    {
        $limit = $this->maxTotalMb * 1024 * 1024;
        $php = $this->iniBytes('post_max_size');

        return $php > 0 ? min($limit, $php) : $limit;
    }

    private function iniBytes(string $name): int
    {
        $value = trim((string) ($this->iniReader ? ($this->iniReader)($name) : \ini_get($name)));
        if ('' === $value || !is_numeric(substr($value, 0, -1) ?: $value)) {
            return 0;
        }

        return (int) match (strtolower(substr($value, -1))) {
            'g' => (float) $value * 1024 ** 3,
            'm' => (float) $value * 1024 ** 2,
            'k' => (float) $value * 1024,
            default => $value,
        };
    }

    /**
     * @param list<UploadedFile> $files
     *
     * @return list<PreparedAttachment>
     *
     * @throws AttachmentException
     */
    public function prepare(array $files, bool $allowImages, ?int $maxTextChars = null): array
    {
        if (\count($files) > $this->maxPerMessage) {
            throw new AttachmentException('attachment.error.too_many', 422, ['max' => $this->maxPerMessage]);
        }

        $prepared = [];
        $total = 0;
        foreach ($files as $file) {
            $item = $this->one($file, $allowImages, $maxTextChars ?? $this->maxTextChars);
            $total += $item->size;
            $prepared[] = $item;
        }
        if ($total > $this->maxTotalMb * 1024 * 1024) {
            throw new AttachmentException('attachment.error.total_too_large', 413, ['max' => $this->maxTotalMb]);
        }

        return $prepared;
    }

    private function one(UploadedFile $file, bool $allowImages, int $maxTextChars): PreparedAttachment
    {
        $name = $file->getClientOriginalName();
        if (\UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError()) {
            $effective = $this->fileLimit();
            if ($effective < $this->maxFileMb * 1024 * 1024) {
                $this->logger?->warning('PHP refused an upload below advanced.attachments.max_file_size_mb: raise upload_max_filesize and post_max_size.', [
                    'upload_max_filesize' => $this->iniBytes('upload_max_filesize'),
                    'post_max_size' => $this->iniBytes('post_max_size'),
                    'max_file_size_mb' => $this->maxFileMb,
                ]);
            }

            throw new AttachmentException('attachment.error.too_large', 413, ['name' => $name, 'max' => max(1, intdiv($effective, 1024 * 1024))]);
        }
        if (!$file->isValid()) {
            // the PHP upload error (partial upload, no tmp dir, disk full…) is the only clue to a server-side cause
            $this->logger?->warning('An uploaded file was rejected by PHP before validation.', ['upload_error' => $file->getError(), 'size' => $file->getSize()]);

            throw new AttachmentException('attachment.error.store_failed', 422, ['name' => $name]);
        }

        $path = $file->getPathname();
        $size = (int) $file->getSize();
        if (0 === $size) {
            throw new AttachmentException('attachment.error.empty', 422, ['name' => $name]);
        }
        if ($size > $this->maxFileMb * 1024 * 1024) {
            throw new AttachmentException('attachment.error.too_large', 413, ['name' => $name, 'max' => $this->maxFileMb]);
        }

        $filename = $this->names->clean($name, 'attachment');
        $mime = MediaKind::canonicalMime((string) (new \finfo(\FILEINFO_MIME_TYPE))->file($path));

        if (isset(MediaKind::Image->extensions()[$mime])) {
            if (!$allowImages) {
                throw new AttachmentException('attachment.error.no_vision', 422, ['name' => $name]);
            }

            return new PreparedAttachment($file, $filename, $mime, AttachmentKind::Image, $size, null, false);
        }

        $office = OfficeFormat::detect($path);
        if (null !== $office) {
            $mime = $office->value;
        } elseif (self::PDF !== $mime) {
            if (!$this->isText($mime, $filename, $path)) {
                $this->logger?->info('An attachment was refused: unsupported type.', ['mime' => $mime, 'extension' => strtolower(pathinfo($filename, \PATHINFO_EXTENSION))]);

                throw new AttachmentException('attachment.error.unsupported', 415, ['name' => $name]);
            }
            $mime = 'text/plain';
        }

        [$text, $truncated] = $this->extractor->extract($path, $mime, $maxTextChars);

        return new PreparedAttachment($file, $filename, $mime, AttachmentKind::Document, $size, $text, $truncated);
    }

    // finfo mistakes some sources for something else (a .ts is video/mp2t), so the extension may vouch
    // for a file the type does not, but the bytes always have the last word: a NUL is never text
    private function isText(string $mime, string $filename, string $path): bool
    {
        $extension = strtolower(pathinfo($filename, \PATHINFO_EXTENSION));
        $declared = str_starts_with($mime, 'text/')
            || \in_array($mime, self::TEXT_MIMES, true)
            || \in_array($extension, GeneratedFileBuilder::TEXT_EXTENSIONS, true)
            || \in_array($extension, self::TABLE_EXTENSIONS, true);
        if (!$declared) {
            return false;
        }

        $handle = fopen($path, 'r');
        if (false === $handle) {
            return false;
        }
        $head = (string) fread($handle, 8192);
        fclose($handle);

        return !str_contains($head, "\0");
    }
}

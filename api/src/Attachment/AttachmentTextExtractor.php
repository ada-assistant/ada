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

use App\Attachment\Extractor\TextExtractorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class AttachmentTextExtractor
{
    /**
     * @param iterable<TextExtractorInterface> $extractors
     */
    public function __construct(
        #[AutowireIterator('app.attachment_text_extractor')]
        private iterable $extractors,
        private LoggerInterface $logger,
    ) {
    }

    public function supports(string $mime): bool
    {
        return null !== $this->find($mime);
    }

    /**
     * A parser that chokes on a file never blocks the upload: the file is attached, the model just gets no text.
     *
     * @return array{0: string|null, 1: bool} the text (null when there is none) and whether it was cut
     */
    public function extract(string $path, string $mime, int $maxChars): array
    {
        $extractor = $this->find($mime);
        if (null === $extractor) {
            return [null, false];
        }

        try {
            [$text, $truncated] = $extractor->extract($path, $maxChars);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not extract the text of an attachment.', ['mime' => $mime, 'exception' => $e]);

            return [null, false];
        }

        return '' === $text ? [null, false] : [$text, $truncated];
    }

    private function find(string $mime): ?TextExtractorInterface
    {
        foreach ($this->extractors as $extractor) {
            if ($extractor->supports($mime)) {
                return $extractor;
            }
        }

        return null;
    }
}

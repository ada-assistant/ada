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

use App\Ai\Tier\Tier;
use App\Api\Problem\ApiProblemException;
use App\Api\ViolationFactory;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a message endpoint does with the files of a request, shared by the web and CLI APIs.
 */
final readonly class AttachmentRequestHandler
{
    public function __construct(
        private UploadValidator $uploadValidator,
        private ViolationFactory $violations,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<UploadedFile> $files
     */
    public function content(string $message, array $files): string
    {
        // a multipart body (a message with files) carries CRLF line breaks, a JSON one keeps LF
        $content = trim(str_replace(["\r\n", "\r"], "\n", $message));
        if ('' === $content && [] === $files) {
            throw $this->violations->unprocessable('message', 'This value should not be blank.');
        }

        return $content;
    }

    /**
     * @param list<UploadedFile> $files
     *
     * @return list<PreparedAttachment>
     */
    public function prepare(array $files, Tier $tier): array
    {
        try {
            return $this->uploadValidator->prepare($files, $tier->vision);
        } catch (AttachmentException $e) {
            throw $this->problem($e);
        }
    }

    // a refused file is a 422 on the field; a file that could not be written is the server's problem
    public function problem(AttachmentException $e): \Throwable
    {
        if ($e->status >= 500) {
            return new ApiProblemException($e->status, 'attachment_store_failed', $this->translator->trans($e->messageKey, $e->parameters, 'messages'), $e);
        }

        return $this->violations->unprocessable('attachments', $e->messageKey, null, $e->parameters, 'messages');
    }
}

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

namespace App\Controller\Api\Web;

use App\Attachment\AttachmentStorage;
use App\Entity\MessageAttachment;
use App\Enum\AttachmentKind;
use App\Media\InertFile;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[Route('/api/web/attachments', name: 'api_web_attachments_')]
final class AttachmentController extends AbstractController
{
    #[Route('/{uuid}', name: 'show', requirements: ['uuid' => Requirement::UUID], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The bytes of a file the user attached to a message', content: new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function show(#[MapEntity(mapping: ['uuid' => 'uuid'])] MessageAttachment $attachment, AttachmentStorage $storage): BinaryFileResponse
    {
        $this->denyAccessUnlessGranted('OWNER', $attachment);

        $path = $storage->path($attachment);
        if (!is_file($path)) {
            throw new NotFoundHttpException('The attachment file is gone.');
        }

        $response = new BinaryFileResponse($path, autoEtag: true);
        $mime = $attachment->getMimeType();
        $response->headers->set('Content-Type', str_starts_with($mime, 'text/') ? $mime.'; charset=utf-8' : $mime);
        if (AttachmentKind::Image === $attachment->getKind()) {
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE);
        } else {
            // never rendered by the browser, whatever the file says it is
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $attachment->getFilename());
        }

        return InertFile::harden($response);
    }
}

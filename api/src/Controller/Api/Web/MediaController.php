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

use App\Entity\GeneratedMedia;
use App\Enum\MediaKind;
use App\Media\GeneratedMediaStorage;
use App\Media\InertFile;
use Doctrine\ORM\EntityManagerInterface;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[Route('/api/web/media', name: 'api_web_media_')]
final class MediaController extends AbstractController
{
    #[Route('/{uuid}', name: 'show', requirements: ['uuid' => Requirement::UUID], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The bytes of an image, a sound, a video or a file the assistant generated', content: new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function show(#[MapEntity(mapping: ['uuid' => 'uuid'])] GeneratedMedia $media, GeneratedMediaStorage $storage): BinaryFileResponse
    {
        $this->denyAccessUnlessGranted('OWNER', $media);

        $path = $storage->path($media);
        if (!is_file($path)) {
            throw new NotFoundHttpException('The media file is gone.');
        }

        $response = new BinaryFileResponse($path, autoEtag: true);
        if (MediaKind::File === $media->getKind()) {
            // never rendered by the browser, whatever the language of the file
            $mime = $media->getMimeType();
            $response->headers->set('Content-Type', str_starts_with($mime, 'text/') ? $mime.'; charset=utf-8' : $mime);
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $media->getFilename() ?? 'file.txt');
        } else {
            $response->headers->set('Content-Type', $media->getMimeType());
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE);
        }

        return InertFile::harden($response);
    }

    #[Route('/{uuid}', name: 'delete', requirements: ['uuid' => Requirement::UUID], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The generated file is deleted, from the library and from the conversation that made it')]
    public function delete(#[MapEntity(mapping: ['uuid' => 'uuid'])] GeneratedMedia $media, EntityManagerInterface $em): void
    {
        $this->denyAccessUnlessGranted('OWNER', $media);

        // through the ORM: the postRemove is what deletes the file
        $em->remove($media);
        $em->flush();
    }
}

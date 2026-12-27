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

use App\Api\Presenter\ArtifactPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ArtifactResource;
use App\Api\Resource\ArtifactVersionListResource;
use App\Artifact\ArtifactFrame;
use App\Artifact\ArtifactRefused;
use App\Artifact\ArtifactWriter;
use App\Artifact\UploadedFileStorage;
use App\Dto\Web\ArtifactRequest;
use App\Dto\Web\ArtifactRestoreRequest;
use App\Entity\Artifact;
use App\Entity\ArtifactVersion;
use App\Enum\ArtifactAuthor;
use App\Enum\ArtifactType;
use App\Enum\PrivacyLevel;
use App\File\FilenameCleaner;
use App\File\GeneratedFileBuilder;
use App\File\OfficeFileBuilder;
use App\File\PresentationFileBuilder;
use App\File\SlideDeck;
use App\Media\InertFile;
use App\Repository\ArtifactVersionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\String\UnicodeString;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/api/web/artifacts/{uuid}', name: 'api_web_artifacts_', requirements: ['uuid' => Requirement::UUID])]
#[IsGranted('OWNER', 'artifact')]
final class ArtifactController extends AbstractController
{
    private const array EXPORTS = ['document' => ['pdf', 'docx'], 'slides' => ['pdf', 'pptx']];

    public function __construct(
        private readonly ArtifactPresenter $presenter,
        private readonly ArtifactVersionRepository $versions,
        private readonly ArtifactWriter $writer,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly RateLimitGuard $rateLimit,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[OA\Response(response: 200, description: 'The artifact with the source of its current version, or of the one asked', content: new OA\JsonContent(ref: new Model(type: ArtifactResource::class)))]
    public function show(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, #[MapQueryParameter] ?int $version = null): JsonResponse
    {
        return $this->json($this->presenter->present($artifact, $this->version($artifact, $version)));
    }

    #[Route('/versions', name: 'versions', methods: ['GET'], defaults: ['_format' => 'json'])]
    #[OA\Response(response: 200, description: 'The versions kept, newest first, without their source', content: new OA\JsonContent(ref: new Model(type: ArtifactVersionListResource::class)))]
    public function versions(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact): JsonResponse
    {
        return $this->json($this->presenter->versions($artifact));
    }

    #[Route('', name: 'update', methods: ['PATCH'], defaults: ['_format' => 'json'])]
    #[OA\Response(response: 200, description: 'The artifact once renamed, reclassified or edited by hand (a new version)', content: new OA\JsonContent(ref: new Model(type: ArtifactResource::class)))]
    #[OA\Response(response: 409, description: 'The artifact has a newer version than the base_version the content was edited from')]
    public function update(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, #[MapRequestPayload] ArtifactRequest $payload): JsonResponse
    {
        // the content first: the writer reads the artifact again, which would undo a title set before it
        if (null !== $payload->content) {
            $this->write(fn (): ArtifactVersion => $this->writer->revise($artifact, $payload->content, ArtifactAuthor::USER, $payload->baseVersion));
        }
        if (null !== $payload->title) {
            $artifact->setTitle($payload->title);
        }
        if (null !== $payload->privacy) {
            $artifact->setPrivacy(PrivacyLevel::from($payload->privacy));
        }
        $this->em->flush();

        return $this->json($this->presenter->present($artifact, $this->version($artifact, null)));
    }

    #[Route('/restore', name: 'restore', methods: ['POST'], defaults: ['_format' => 'json'])]
    #[OA\Response(response: 200, description: 'The artifact, whose new current version holds the restored source', content: new OA\JsonContent(ref: new Model(type: ArtifactResource::class)))]
    public function restore(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, #[MapRequestPayload] ArtifactRestoreRequest $payload): JsonResponse
    {
        $version = $this->write(fn (): ArtifactVersion => $this->writer->restore($artifact, $payload->version));

        return $this->json($this->presenter->present($artifact, $version));
    }

    #[Route('', name: 'delete', methods: ['DELETE'], defaults: ['_format' => 'json'])]
    #[OA\Response(response: 204, description: 'The artifact and every version of it are deleted')]
    public function delete(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact): void
    {
        $this->em->remove($artifact);
        $this->em->flush();
    }

    /**
     * The page an html or diagram artifact runs in. Only ever a frame of the app: opened on its own it
     * would lose the frame-src of the page around it, which is what keeps it from navigating away.
     */
    #[Route('/frame', name: 'frame', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The isolated document of an html or diagram artifact, for a sandboxed frame only', content: new OA\MediaType(mediaType: 'text/html', schema: new OA\Schema(type: 'string')))]
    public function frame(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, Request $request, #[MapQueryParameter] ?int $version = null, #[MapQueryParameter] string $theme = 'light'): Response
    {
        $destination = $request->headers->get('Sec-Fetch-Dest');
        if (!$artifact->getType()->isFramed() || (null !== $destination && 'iframe' !== $destination)) {
            throw new NotFoundHttpException('This artifact has no frame.');
        }

        return ArtifactFrame::respond(ArtifactFrame::document($this->version($artifact, $version), 'dark' === $theme), $request->getSchemeAndHttpHost());
    }

    /**
     * The source as a file: what an <img> shows for an svg, and what the download link saves for every type.
     */
    #[Route('/source', name: 'source', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The source of a version, inert: an image for an svg, a download otherwise', content: new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function source(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, #[MapQueryParameter] ?int $version = null, #[MapQueryParameter] bool $download = false): Response
    {
        $type = $artifact->getType();
        $image = ArtifactType::SVG === $type && !$download;
        $response = new Response($this->version($artifact, $version)->getContent());
        $response->headers->set('Content-Type', $image ? 'image/svg+xml' : 'text/plain; charset=utf-8');

        $name = ArtifactType::CODE === $type ? self::codeFilename($artifact) : $this->filename($artifact).'.'.$type->extension();
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $image ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $name,
            // the header needs an ascii name beside the real one
            (string) preg_replace('/[^\x20-\x7e]/', '_', new UnicodeString($name)->ascii()->toString()),
        ));
        InertFile::neutralize($response);
        if ($image) {
            // an svg shown by <img> runs no script and loads nothing; its own inline styles still have to apply
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; sandbox");
        }
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    #[Route('/file', name: 'file', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The file of an imported document, as it was sent, as a download', content: new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string', format: 'binary')))]
    #[OA\Response(response: 404, description: 'The artifact is not an imported document, or its file is gone')]
    public function original(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, UploadedFileStorage $storage): BinaryFileResponse
    {
        $path = null === $artifact->getFileMime() ? null : $storage->path($artifact);
        if (null === $path || !is_file($path)) {
            throw new NotFoundHttpException('This artifact has no file.');
        }

        $name = new FilenameCleaner()->clean($artifact->getTitle(), 'document');
        $extension = UploadedFileStorage::extension((string) $artifact->getFileMime());
        // a title cut at its length, or renamed by hand, may have lost what tells the system how to open it
        if ('txt' !== $extension && strtolower(pathinfo($name, \PATHINFO_EXTENSION)) !== $extension) {
            $name .= '.'.$extension;
        }

        $response = new BinaryFileResponse($path, autoEtag: true);
        $response->headers->set('Content-Type', 'txt' === $extension ? 'text/plain; charset=utf-8' : (string) $artifact->getFileMime());
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $name,
            (string) preg_replace('/[^\x20-\x7e]|[%\/\\\\]/', '_', new UnicodeString($name)->ascii()->toString()),
        );

        return InertFile::harden($response);
    }

    /**
     * A file made from the source on request: nothing is stored, the artifact stays the one copy.
     */
    #[Route('/export', name: 'export', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'A version exported as a file: pdf or docx for a document, pdf or pptx for slides', content: new OA\MediaType(mediaType: '*/*', schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function export(#[MapEntity(mapping: ['uuid' => 'uuid'])] Artifact $artifact, OfficeFileBuilder $office, PresentationFileBuilder $presentations, #[Autowire(service: 'limiter.artifact_export')] RateLimiterFactory $exportLimiter, #[MapQueryParameter] string $format = 'pdf', #[MapQueryParameter] ?int $version = null): Response
    {
        $type = $artifact->getType();
        if (!\in_array($format, self::EXPORTS[$type->value] ?? [], true)) {
            throw new NotFoundHttpException('This artifact does not export to this format.');
        }
        $this->rateLimit->consume($exportLimiter, (string) $artifact->getOwner()->getId());

        $content = $this->version($artifact, $version)->getContent();
        $name = $this->filename($artifact);
        try {
            $file = match (true) {
                'docx' === $format => $office->docx($name, $content),
                'pptx' === $format => $presentations->pptx($name, SlideDeck::parse($content)),
                ArtifactType::SLIDES === $type => $office->slidesPdf($name, SlideDeck::parse($content)),
                default => $office->pdf($name, $content),
            };
        } catch (\Throwable $e) {
            // a renderer choking on a source is the source's limit to its author, and a defect to us
            if (!$e instanceof \InvalidArgumentException) {
                $this->logger->error('Exporting an artifact failed inside the renderer.', ['exception' => $e, 'owner_id' => $artifact->getOwner()->getId(), 'format' => $format]);
            }

            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'artifact_export_failed', $this->translator->trans('artifact.export_failed'), $e);
        }

        $response = new Response($file['bytes']);
        $response->headers->set('Content-Type', $file['mime']);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file['filename']));
        InertFile::neutralize($response);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    // the title is the file name the assistant chose; a rename by hand may have lost its extension
    private static function codeFilename(Artifact $artifact): string
    {
        $name = new FilenameCleaner()->clean($artifact->getTitle(), 'artifact');

        return GeneratedFileBuilder::isTextName($name) ? $name : $name.'.'.$artifact->getType()->extension();
    }

    private function filename(Artifact $artifact): string
    {
        $name = new AsciiSlugger()->slug($artifact->getTitle())->lower()->toString();

        return '' === $name ? 'artifact' : $name;
    }

    private function version(Artifact $artifact, ?int $number): ArtifactVersion
    {
        return $this->versions->findVersion($artifact, $number) ?? throw new NotFoundHttpException('This version is not kept.');
    }

    /**
     * @param \Closure(): ArtifactVersion $write
     */
    private function write(\Closure $write): ArtifactVersion
    {
        try {
            return $write();
        } catch (ArtifactRefused $e) {
            $status = match ($e->reason) {
                ArtifactRefused::UNKNOWN_VERSION => Response::HTTP_NOT_FOUND,
                ArtifactRefused::CONFLICT => Response::HTTP_CONFLICT,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            throw new ApiProblemException($status, $e->reason, $this->translator->trans('artifact.refused.'.$e->reason), $e);
        }
    }
}

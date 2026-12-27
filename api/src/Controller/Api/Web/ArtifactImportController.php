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

use App\Api\Presenter\LibraryPresenter;
use App\Api\RateLimitGuard;
use App\Api\Resource\ArtifactImportResource;
use App\Artifact\ArtifactImporter;
use App\Attachment\AttachmentException;
use App\Attachment\AttachmentRequestHandler;
use App\Entity\User;
use App\Repository\ProjectRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class ArtifactImportController extends AbstractController
{
    /**
     * @param list<UploadedFile> $attachments
     */
    #[Route('/api/web/artifacts', name: 'api_web_artifacts_import', methods: ['POST'], defaults: ['_format' => 'json'])]
    #[OA\RequestBody(content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(properties: [
        new OA\Property(property: 'project_id', description: 'The project the documents go into', type: 'integer', nullable: true),
    ])))]
    #[OA\Response(response: 201, description: 'The documents imported into the library, each an artifact whose source is the text of its file', content: new OA\JsonContent(ref: new Model(type: ArtifactImportResource::class)))]
    #[OA\Response(response: 422, description: 'A file was refused (type, size, no text to read, no room left): nothing of the batch was imported')]
    public function __invoke(
        Request $request,
        ArtifactImporter $importer,
        AttachmentRequestHandler $attachmentRequests,
        ProjectRepository $projects,
        RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_artifact_import')] RateLimiterFactory $importLimiter,
        #[CurrentUser] User $user,
        #[MapUploadedFile] array $attachments = [],
    ): JsonResponse {
        $rateLimit->consume($importLimiter, (string) $user->getId());

        $project = null;
        $projectId = $request->request->getString('project_id');
        if ('' !== $projectId) {
            $project = ctype_digit($projectId) ? $projects->find((int) $projectId) : null;
            if (null === $project) {
                throw new NotFoundHttpException('This project does not exist.');
            }
            $this->denyAccessUnlessGranted('OWNER', $project);
        }

        try {
            $artifacts = $importer->import($user, $attachments, $project);
        } catch (AttachmentException $e) {
            throw $attachmentRequests->problem($e);
        }

        return $this->json(new ArtifactImportResource(array_map(LibraryPresenter::artifact(...), $artifacts)), Response::HTTP_CREATED);
    }
}

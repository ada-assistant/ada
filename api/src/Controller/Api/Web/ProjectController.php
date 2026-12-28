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

use App\Api\Presenter\ConversationPresenter;
use App\Api\Presenter\LibraryPresenter;
use App\Api\Presenter\ProjectPresenter;
use App\Api\Resource\ProjectDetailResource;
use App\Api\Resource\ProjectListResource;
use App\Api\Resource\ProjectResource;
use App\Api\Resource\ProjectSummaryResource;
use App\Dto\Web\ProjectRequest;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ArtifactRepository;
use App\Repository\ConversationRepository;
use App\Repository\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/web/projects', name: 'api_web_projects_', defaults: ['_format' => 'json'])]
final class ProjectController extends AbstractController
{
    private const array SORTS = ['recent', 'name'];

    public function __construct(
        private readonly ProjectPresenter $presenter,
        private readonly ConversationPresenter $conversationPresenter,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s projects with their activity', content: new OA\JsonContent(ref: new Model(type: ProjectListResource::class)))]
    public function list(ProjectRepository $projectRepository, #[CurrentUser] User $user, #[MapQueryParameter] string $sort = 'recent'): JsonResponse
    {
        $rows = $projectRepository->findByOwnerWithActivity($user, \in_array($sort, self::SORTS, true) ? $sort : 'recent');

        return $this->json(new ProjectListResource(array_map(
            fn (array $row): ProjectSummaryResource => $this->presenter->summary($row['project'], $row['conversationCount'], $row['lastActivityAt']),
            $rows,
        )));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new project', content: new OA\JsonContent(ref: new Model(type: ProjectResource::class)))]
    public function create(#[MapRequestPayload] ProjectRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $project = (new Project())->setOwner($user);
        $this->apply($project, $payload);

        $this->em->persist($project);
        $this->em->flush();

        return $this->json($this->presenter->present($project), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('OWNER', 'project')]
    #[OA\Response(response: 200, description: 'The project, its conversations and the documents imported into it', content: new OA\JsonContent(ref: new Model(type: ProjectDetailResource::class)))]
    public function show(Project $project, ConversationRepository $conversationRepository, ArtifactRepository $artifacts): JsonResponse
    {
        return $this->json(new ProjectDetailResource(
            $this->presenter->present($project),
            $this->conversationPresenter->summaries($conversationRepository->findByProject($project)),
            $conversationRepository->findLastActivityAt($project)?->format(\DATE_ATOM),
            array_map(LibraryPresenter::artifact(...), $artifacts->findUploads($project)),
        ));
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('OWNER', 'project')]
    #[OA\Response(response: 200, description: 'The updated project', content: new OA\JsonContent(ref: new Model(type: ProjectResource::class)))]
    public function update(Project $project, #[MapRequestPayload] ProjectRequest $payload): JsonResponse
    {
        $this->apply($project, $payload);
        $this->em->flush();

        return $this->json($this->presenter->present($project));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'project')]
    #[OA\Response(response: 204, description: 'The project is deleted; its conversations are kept, detached')]
    public function delete(Project $project): void
    {
        $this->em->remove($project);
        $this->em->flush();
    }

    // an empty optional field is stored as null
    private function apply(Project $project, ProjectRequest $payload): void
    {
        $project
            ->setName(trim($payload->name))
            ->setDescription('' === trim((string) $payload->description) ? null : $payload->description)
            ->setContext('' === trim((string) $payload->context) ? null : $payload->context)
            ->setInstructions('' === trim((string) $payload->instructions) ? null : $payload->instructions);
    }
}

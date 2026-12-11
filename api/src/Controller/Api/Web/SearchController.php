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
use App\Api\Resource\PaletteProjectResource;
use App\Api\Resource\PaletteResource;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ConversationRepository;
use App\Repository\ProjectRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/web/search', name: 'api_web_search_', defaults: ['_format' => 'json'])]
final class SearchController extends AbstractController
{
    private const int MAX_RESULTS = 10;

    public function __construct(private readonly ConversationPresenter $presenter)
    {
    }

    /**
     * Feeds the command palette. It queries the server rather than filtering the sidebar's list
     * because the sidebar only holds a few pages — a client-side filter would miss everything past
     * them without saying so.
     *
     * An empty query is the palette's resting state: the most recent conversations, chat and
     * scheduled mixed, and no projects (what a user searches for, not what they land on). Archived
     * conversations stay out of it and are only found by searching.
     */
    #[Route('/palette', name: 'palette', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Matching conversations and projects', content: new OA\JsonContent(ref: new Model(type: PaletteResource::class)))]
    public function palette(
        ConversationRepository $conversations,
        ProjectRepository $projects,
        #[CurrentUser] User $user,
        #[MapQueryParameter] string $q = '',
    ): JsonResponse {
        $query = trim($q);

        return $this->json(new PaletteResource(
            $this->presenter->summaries($conversations->searchByOwner($user, $query, limit: self::MAX_RESULTS, type: null, archived: '' === $query ? false : null)),
            '' === $query ? [] : array_map(
                static fn (Project $project): PaletteProjectResource => new PaletteProjectResource($project->getId(), (string) $project->getName()),
                $projects->searchByOwner($user, $query, limit: self::MAX_RESULTS),
            ),
        ));
    }
}

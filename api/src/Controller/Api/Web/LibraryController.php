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
use App\Api\Resource\LibraryResource;
use App\Entity\User;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/web/library', name: 'api_web_library_', defaults: ['_format' => 'json'])]
final class LibraryController extends AbstractController
{
    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'Everything the assistant made for the user, artifacts and generated files, with the storage space they take', content: new OA\JsonContent(ref: new Model(type: LibraryResource::class)))]
    public function list(LibraryPresenter $presenter, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($presenter->present($user));
    }
}

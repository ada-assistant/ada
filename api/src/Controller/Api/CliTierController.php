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

namespace App\Controller\Api;

use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Api\Presenter\TierPresenter;
use App\Api\Resource\ProblemResource;
use App\Api\Resource\TierListResource;
use App\Api\Resource\TierResource;
use App\Entity\User;
use App\Enum\TierSurface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Feeds the TUI's model/reasoning picker — the same data the web composer gets, in the configuration's declaration order (= UI order).
 */
#[Route('/api/cli/tiers', name: 'api_cli_tiers', methods: ['GET'])]
final class CliTierController extends AbstractController
{
    public function __construct(
        private readonly ConfiguredTiers $configuredTiers,
        private readonly TierPresenter $tierPresenter,
    ) {
    }

    #[OA\Response(response: 426, description: '`upgrade_required`: the CLI is older than ADA_CLI_MIN_VERSION', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 200, description: 'The configured tiers, in declaration order', content: new OA\JsonContent(ref: new Model(type: TierListResource::class)))]
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        $tiers = $this->configuredTiers->all(TierSurface::CLI);
        // an instance not configured yet has none: the list is empty, and that is what the client shows
        $default = [] === $tiers ? null : $this->configuredTiers->default(TierSurface::CLI);

        return $this->json(new TierListResource(array_map(fn (Tier $tier): TierResource => $this->tierPresenter->present($tier, $user, $tier === $default), $tiers)));
    }
}

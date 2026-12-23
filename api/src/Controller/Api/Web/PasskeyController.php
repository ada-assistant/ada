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

use App\Api\Presenter\SecurityPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\Resource\PasskeyListResource;
use App\Api\Resource\PasskeyResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Dto\Web\PasskeyRenameRequest;
use App\Entity\Passkey;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Repository\PasskeyRepository;
use App\Repository\UserIdentityRepository;
use App\Security\FreshAuthentication;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Registering a passkey goes through the webauthn routes under `/api/web/profile/passkeys/register`
 * (gated by App\EventListener\PasskeyRegistrationListener).
 */
#[Route('/api/web/passkeys', name: 'api_web_passkeys_', defaults: ['_format' => 'json'])]
final class PasskeyController extends AbstractController
{
    public function __construct(
        private readonly SecurityPresenter $presenter,
        private readonly EntityManagerInterface $em,
        private readonly FreshAuthentication $freshAuthentication,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s passkeys, oldest first', content: new OA\JsonContent(ref: new Model(type: PasskeyListResource::class)))]
    public function list(PasskeyRepository $repository, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new PasskeyListResource(array_map($this->presenter->passkey(...), $repository->findAllForUser($user))));
    }

    #[Route('/{id}', name: 'rename', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The renamed passkey', content: new OA\JsonContent(ref: new Model(type: PasskeyResource::class)))]
    public function rename(Passkey $passkey, #[MapRequestPayload] PasskeyRenameRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $this->assertOwned($passkey, $user);

        $label = trim((string) $payload->label);
        $passkey->setLabel('' !== $label ? $label : null);
        $this->em->flush();

        return $this->json($this->presenter->passkey($passkey));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The passkey is deleted')]
    #[OA\Response(response: 403, description: '`reauth_required`: removing a way to sign in needs a recent sign-in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`last_login_method`: it is the only way left to sign in', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function delete(Passkey $passkey, PasskeyRepository $passkeys, UserIdentityRepository $identities, AuditLogger $audit, #[CurrentUser] User $user): void
    {
        $this->assertOwned($passkey, $user);
        $this->freshAuthentication->require();

        if (!$user->hasPassword() && 0 === $identities->count(['user' => $user]) && $passkeys->count(['user' => $user]) < 2) {
            throw new ApiProblemException(409, 'last_login_method', 'This is your only way to sign in: set a password first.');
        }

        $target = new AuditTarget('passkey', $passkey->getId(), $passkey->getLabel());
        $this->em->remove($passkey);
        $this->em->flush();
        $audit->record(AuditAction::PASSKEY_REMOVED, $user, target: $target);
    }

    // Passkey carries no owner accessor for OwnerVoter: it is checked by hand
    private function assertOwned(Passkey $passkey, User $user): void
    {
        if ($passkey->getUser() !== $user) {
            throw $this->createAccessDeniedException();
        }
    }
}

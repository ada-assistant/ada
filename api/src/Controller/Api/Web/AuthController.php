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

use App\Api\Presenter\UserPresenter;
use App\Api\Resource\LoginResultResource;
use App\Api\Resource\MercureResource;
use App\Api\Resource\SessionResource;
use App\Api\Resource\SignInMethodsResource;
use App\Api\Resource\SsoProviderResource;
use App\Api\Resource\VoiceFeaturesResource;
use App\Attachment\UploadValidator;
use App\Entity\User;
use App\Media\VoiceSettings;
use App\Repository\NotificationRepository;
use App\Repository\PasskeyRepository;
use App\Repository\UserIdentityRepository;
use App\Security\Sso\SsoProviderRegistry;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/web', name: 'api_web_', defaults: ['_format' => 'json'])]
final class AuthController extends AbstractController
{
    private const string MERCURE_LIFETIME = '+12 hours';

    public function __construct(
        private readonly Authorization $mercureAuthorization,
        private readonly HubInterface $hub,
        private readonly PasskeyRepository $passkeyRepository,
        private readonly UserPresenter $userPresenter,
        private readonly Security $security,
        private readonly UploadValidator $uploadValidator,
        private readonly VoiceSettings $voice,
        private readonly NotificationRepository $notificationRepository,
        private readonly UserIdentityRepository $identities,
        private readonly SsoProviderRegistry $ssoProviders,
        #[Autowire('%env(default::VAPID_PUBLIC_KEY)%')]
        private readonly ?string $vapidPublicKey = null,
    ) {
    }

    // never reached: the json_login authenticator answers through JsonLoginSuccessHandler
    #[Route('/login', name: 'login', methods: ['POST'])]
    #[OA\RequestBody(content: new OA\JsonContent(required: ['username', 'password'], properties: [
        new OA\Property(property: 'username', type: 'string'),
        new OA\Property(property: 'password', type: 'string'),
        new OA\Property(property: '_remember_me', type: 'boolean'),
    ]))]
    #[OA\Response(response: 200, description: 'The signed-in user, or `two_factor` when a code of the authenticator app is still owed', content: new OA\JsonContent(ref: new Model(type: LoginResultResource::class)))]
    #[OA\Response(response: 401, description: 'Bad credentials or too many attempts')]
    public function login(): never
    {
        throw new \LogicException('The json_login authenticator should have handled this request.');
    }

    // never reached: TotpLoginAuthenticator answers
    #[Route('/login/totp', name: 'login_totp', methods: ['POST'])]
    #[OA\RequestBody(content: new OA\JsonContent(required: ['code'], properties: [
        new OA\Property(property: 'code', description: 'six digits of the app, or a recovery code', type: 'string'),
        new OA\Property(property: '_remember_me', type: 'boolean'),
    ]))]
    #[OA\Response(response: 200, description: 'The signed-in user', content: new OA\JsonContent(ref: new Model(type: LoginResultResource::class)))]
    #[OA\Response(response: 401, description: 'Wrong code, no password step waiting in this session, or too many attempts')]
    public function loginTotp(): never
    {
        throw new \LogicException('TotpLoginAuthenticator should have handled this request.');
    }

    // CSRF is covered by ApiCsrfListener, so the firewall's own logout token check is skipped
    #[Route('/logout', name: 'logout', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'Signed out')]
    public function logout(): Response
    {
        return $this->security->logout(false) ?? new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/me', name: 'me', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The session, and the Mercure cookie it mints', content: new OA\JsonContent(ref: new Model(type: SessionResource::class)))]
    public function me(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $userId = $user->getId();
        \assert(null !== $userId);

        // one cookie for the whole session
        $topics = [\sprintf('user/%d', $userId)];
        $patterns = [\sprintf('user/%d/conversation/:id/events', $userId)];
        $this->mercureAuthorization->setCookie($request, [
            new Grant([Grant::ACTION_SUBSCRIBE], ['exact' => $topics, 'urlpattern' => $patterns]),
        ], additionalClaims: ['exp' => new \DateTimeImmutable(self::MERCURE_LIFETIME)]);

        $passkeys = $this->passkeyRepository->findAllForUser($user);
        $sso = [];
        foreach ($this->identities->findAllForUser($user) as $identity) {
            $provider = $this->ssoProviders->get((string) $identity->getProvider());
            if (null !== $provider) {
                $sso[] = new SsoProviderResource($provider->id(), $provider->label(), $provider->icon());
            }
        }

        return $this->json(new SessionResource(
            $this->userPresenter->present($user),
            [] === $passkeys,
            new MercureResource($this->hub->getPublicUrl(), $topics, $patterns),
            $this->uploadValidator->limits(),
            $this->notificationRepository->countUnreadByOwner($user),
            $this->notificationRepository->countAttentionByOwner($user),
            new SignInMethodsResource($user->hasPassword(), [] !== $passkeys, $sso),
            new VoiceFeaturesResource($this->voice->dictation(), $this->voice->maxSeconds(), $this->voice->dictationExternal(), $this->voice->readAloud(), $this->voice->readAloudExternal()),
            '' === $this->vapidPublicKey ? null : $this->vapidPublicKey,
        ));
    }
}

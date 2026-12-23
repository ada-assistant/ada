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
use App\Api\Resource\DeviceListResource;
use App\Api\Resource\DeviceResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Dto\Web\DeviceRenameRequest;
use App\Dto\Web\DeviceSettingsRequest;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Enum\AuditAction;
use App\Enum\McpTrustLevel;
use App\Repository\UserDeviceRepository;
use App\Security\FreshAuthentication;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The CLI devices linked to the account. Linking one is `devices/verify` (see DeviceVerificationController).
 */
#[Route('/api/web/devices', name: 'api_web_devices_', defaults: ['_format' => 'json'])]
final class DeviceController extends AbstractController
{
    public function __construct(
        private readonly SecurityPresenter $presenter,
        private readonly EntityManagerInterface $em,
        private readonly FreshAuthentication $freshAuthentication,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s devices, most recently seen first (revoked ones included)', content: new OA\JsonContent(ref: new Model(type: DeviceListResource::class)))]
    public function list(UserDeviceRepository $repository, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new DeviceListResource(array_map($this->presenter->device(...), $repository->findByOwner($user))));
    }

    #[Route('/{id}', name: 'rename', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsGranted('OWNER', 'device')]
    #[OA\Response(response: 200, description: 'The renamed device', content: new OA\JsonContent(ref: new Model(type: DeviceResource::class)))]
    public function rename(UserDevice $device, #[MapRequestPayload] DeviceRenameRequest $payload): JsonResponse
    {
        $device->setName(trim($payload->name));
        $this->em->flush();

        return $this->json($this->presenter->device($device));
    }

    #[Route('/{id}/settings', name: 'settings', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[IsGranted('OWNER', 'device')]
    #[OA\Response(response: 200, description: 'The device with its new settings', content: new OA\JsonContent(ref: new Model(type: DeviceResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: widening what a device may do needs a login less than 15 minutes old', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function settings(UserDevice $device, #[MapRequestPayload] DeviceSettingsRequest $payload, AuditLogger $audit, #[CurrentUser] User $user): JsonResponse
    {
        $trust = null === $payload->trust ? $device->getTrust() : McpTrustLevel::from($payload->trust);
        $allowPublicTiers = $payload->allowPublicTiers ?? $device->isAllowPublicTiers();

        // sending code to a third-party model, or asking less often, is worth a fresh login
        $widens = ($allowPublicTiers && !$device->isAllowPublicTiers())
            || (McpTrustLevel::READ_ONLY === $trust && McpTrustLevel::ALWAYS_ASK === $device->getTrust());
        if ($widens) {
            $this->freshAuthentication->require();
        }

        $changed = $trust !== $device->getTrust() || $allowPublicTiers !== $device->isAllowPublicTiers();
        $device->setTrust($trust)->setAllowPublicTiers($allowPublicTiers);
        $this->em->flush();
        if ($changed) {
            $audit->record(AuditAction::DEVICE_TRUST_CHANGED, $user, target: new AuditTarget('device', $device->getId(), $device->getName()), context: ['trust' => $trust->value, 'allow_public_tiers' => $allowPublicTiers]);
        }

        return $this->json($this->presenter->device($device));
    }

    #[Route('/{id}/revoke', name: 'revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'device')]
    #[OA\Response(response: 200, description: 'The device, revoked: its token stops working', content: new OA\JsonContent(ref: new Model(type: DeviceResource::class)))]
    public function revoke(UserDevice $device, AuditLogger $audit, #[CurrentUser] User $user): JsonResponse
    {
        if (!$device->isRevoked()) {
            $device->setRevokedAt(new \DateTimeImmutable());
            $this->em->flush();
            $audit->record(AuditAction::DEVICE_REVOKED, $user, target: new AuditTarget('device', $device->getId(), $device->getName()));
        }

        return $this->json($this->presenter->device($device));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'device')]
    #[OA\Response(response: 204, description: 'The device is deleted')]
    public function delete(UserDevice $device, AuditLogger $audit, #[CurrentUser] User $user): void
    {
        $target = new AuditTarget('device', $device->getId(), $device->getName());
        $this->em->remove($device);
        $this->em->flush();
        $audit->record(AuditAction::DEVICE_DELETED, $user, target: $target);
    }
}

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

use App\Ai\MessageSubmitter;
use App\Api\Presenter\MemoryPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ConversationRefResource;
use App\Api\Resource\MemoryArchiveListResource;
use App\Api\Resource\MemoryFactResource;
use App\Api\Resource\MemoryImportResource;
use App\Api\Resource\MemoryResource;
use App\Api\Resource\MemoryThemeResource;
use App\Api\Resource\ProblemResource;
use App\Api\ViolationFactory;
use App\Audit\AuditLogger;
use App\Dto\Web\FactPrivacyRequest;
use App\Dto\Web\MemoryFactCreateRequest;
use App\Dto\Web\MemoryFactRequest;
use App\Dto\Web\MemoryThemePatchRequest;
use App\Dto\Web\MemoryThemeRequest;
use App\Entity\MemoryFact;
use App\Entity\MemoryFactArchive;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\PrivacyLevel;
use App\Media\InertFile;
use App\Memory\ArchiveRestorer;
use App\Memory\BulletList;
use App\Memory\FactMatcher;
use App\Memory\FactSync;
use App\Memory\MatchVerdict;
use App\Memory\MemoryPortability;
use App\Message\RefreshMemoryTheme;
use App\Privacy\PrivacyPolicy;
use App\Repository\MemoryFactArchiveRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The user edits themes, not raw souvenirs (the inbox the nightly consolidation drains): the
 * inbox is only counted.
 */
#[Route('/api/web/memory', name: 'api_web_memory_', defaults: ['_format' => 'json'])]
final class MemoryController extends AbstractController
{
    private const int MAX_IMPORT_BYTES = 1_000_000;

    // a burst of edits writes the note once, a minute after the first of them
    private const int REFRESH_DELAY_MS = 60_000;

    public function __construct(
        private readonly MemoryPresenter $presenter,
        private readonly MemoryThemeRepository $themeRepository,
        private readonly MemoryFactArchiveRepository $archiveRepository,
        private readonly FactSync $factSync,
        private readonly ViolationFactory $violations,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The consolidated themes, the inbox headcount and the model disclosure', content: new OA\JsonContent(ref: new Model(type: MemoryResource::class)))]
    public function show(MemoryRepository $memoryRepository, PrivacyPolicy $privacyPolicy, #[CurrentUser] User $user): JsonResponse
    {
        $archived = $this->archiveRepository->countByTheme($user);

        return $this->json(new MemoryResource(
            array_map(fn (MemoryTheme $theme): MemoryThemeResource => $this->presenter->theme($theme, $archived[$theme->getName()] ?? 0), $this->themeRepository->findByOwner($user)),
            $memoryRepository->countByOwner($user, PrivacyLevel::cases()),
            $privacyPolicy->memoryLevel()->value,
        ));
    }

    #[Route('/themes', name: 'theme_create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new theme; every line is a new PRIVATE fact', content: new OA\JsonContent(ref: new Model(type: MemoryThemeResource::class)))]
    public function createTheme(#[MapRequestPayload] MemoryThemeRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $name = trim($payload->name);
        $this->assertNameIsFree($user, $name, null);

        $theme = (new MemoryTheme())->setOwner($user)->setName($name);
        $this->em->persist($theme);
        // fresh theme, no existing facts to preserve: the fail-closed default for every line
        $this->factSync->apply($theme, BulletList::split(trim($payload->content)), PrivacyLevel::PRIVATE, PrivacyLevel::cases());
        $theme->factsChanged();
        $this->em->flush();
        $this->refreshLater($theme);

        return $this->json($this->presenter->theme($theme), Response::HTTP_CREATED);
    }

    #[Route('/themes/{id}', name: 'theme_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The theme and its facts are deleted')]
    #[OA\Response(response: 409, description: 'The catch-all theme cannot be deleted (`catch_all_theme`)', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function deleteTheme(int $id): void
    {
        $theme = $this->ownedTheme($id);
        $this->assertNotCatchAll($theme);
        $this->em->remove($theme);
        $this->em->flush();
    }

    #[Route('/themes/{id}', name: 'theme_patch', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The theme, renamed when a name is given; its facts are untouched', content: new OA\JsonContent(ref: new Model(type: MemoryThemeResource::class)))]
    #[OA\Response(response: 409, description: 'The catch-all theme cannot be renamed (`catch_all_theme`)', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function patchTheme(int $id, #[MapRequestPayload] MemoryThemePatchRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $theme = $this->ownedTheme($id);

        if (null !== $payload->name) {
            $this->assertNotCatchAll($theme);
            $name = trim($payload->name);
            $this->assertNameIsFree($user, $name, $theme);
            $theme->setName($name);
            $this->em->flush();
        }

        return $this->json($this->themeResource($theme, $user));
    }

    #[Route('/themes/{id}/privacy', name: 'theme_privacy', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The theme with every fact set to the given level', content: new OA\JsonContent(ref: new Model(type: MemoryThemeResource::class)))]
    public function themePrivacy(int $id, #[MapRequestPayload] FactPrivacyRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $theme = $this->ownedTheme($id);

        foreach ($theme->getFacts() as $fact) {
            $fact->setPrivacy($payload->privacy);
        }
        $theme->factsChanged(false);
        $this->em->flush();
        $this->refreshLater($theme);

        return $this->json($this->themeResource($theme, $user));
    }

    #[Route('/themes/{id}/facts', name: 'fact_create', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new fact; without a level it is private', content: new OA\JsonContent(ref: new Model(type: MemoryFactResource::class)))]
    public function createFact(int $id, #[MapRequestPayload] MemoryFactCreateRequest $payload): JsonResponse
    {
        $theme = $this->ownedTheme($id);
        $content = trim($payload->content);
        $this->assertContentIsFree($theme, $content, null);

        $fact = (new MemoryFact())->setContent($content)->setPrivacy($payload->privacy ?? PrivacyLevel::PRIVATE);
        $theme->addFact($fact);
        $theme->factsChanged();
        $this->em->flush();
        $this->refreshLater($theme);

        return $this->json($this->presenter->fact($fact), Response::HTTP_CREATED);
    }

    #[Route('/facts/{id}', name: 'fact_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[OA\Response(response: 200, description: 'The fact with its new content; its level is kept', content: new OA\JsonContent(ref: new Model(type: MemoryFactResource::class)))]
    public function updateFact(int $id, #[MapRequestPayload] MemoryFactRequest $payload): JsonResponse
    {
        $fact = $this->ownedFact($id);
        $content = trim($payload->content);
        $this->assertContentIsFree($fact->getTheme(), $content, $fact);

        if ($content !== $fact->getContent()) {
            // a reworded fact may be about something else: the nightly pass asks again
            $fact->setAbout(null, false);
        }

        $fact->setContent($content);
        $fact->getTheme()?->factsChanged();
        $this->em->flush();
        $this->refreshLater($fact->getTheme());

        return $this->json($this->presenter->fact($fact));
    }

    #[Route('/facts/{id}', name: 'fact_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[OA\Response(response: 204, description: 'The fact is deleted')]
    public function deleteFact(int $id): void
    {
        $fact = $this->ownedFact($id);
        $theme = $fact->getTheme();
        $theme?->removeFact($fact);
        $theme?->factsChanged();
        $this->em->remove($fact);
        $this->em->flush();
        $this->refreshLater($theme);
    }

    #[Route('/facts/{id}/privacy', name: 'fact_privacy', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    #[OA\Response(response: 200, description: 'The fact with its new level', content: new OA\JsonContent(ref: new Model(type: MemoryFactResource::class)))]
    public function factPrivacy(int $id, #[MapRequestPayload] FactPrivacyRequest $payload): JsonResponse
    {
        $fact = $this->ownedFact($id);

        $fact->setPrivacy($payload->privacy);
        $fact->getTheme()?->factsChanged(false);
        $this->em->flush();
        $this->refreshLater($fact->getTheme());

        return $this->json($this->presenter->fact($fact));
    }

    #[Route('/themes/{id}/archive', name: 'theme_archive', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The facts the machine merged away from this theme, newest first; they can be restored', content: new OA\JsonContent(ref: new Model(type: MemoryArchiveListResource::class)))]
    public function archive(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $theme = $this->ownedTheme($id);

        return $this->json(new MemoryArchiveListResource(array_map(
            $this->presenter->archived(...),
            $this->archiveRepository->findByTheme($user, (string) $theme->getName()),
        )));
    }

    #[Route('/archive/{id}/restore', name: 'archive_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The theme the fact went back to: its own, or "Other" (private) when that theme is gone', content: new OA\JsonContent(ref: new Model(type: MemoryThemeResource::class)))]
    public function restore(int $id, ArchiveRestorer $restorer, #[CurrentUser] User $user): JsonResponse
    {
        $archived = $this->em->find(MemoryFactArchive::class, $id) ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted('OWNER', $archived);

        $theme = $restorer->restore($archived);
        $this->em->flush();
        $this->refreshLater($theme);

        return $this->json($this->themeResource($theme, $user));
    }

    #[Route('/interview', name: 'interview', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'A conversation in which the assistant interviews the user, guided by what its memory lacks', content: new OA\JsonContent(ref: new Model(type: ConversationRefResource::class)))]
    public function interview(MessageSubmitter $messageSubmitter, TranslatorInterface $translator, #[CurrentUser] User $user): JsonResponse
    {
        if (!$user->isMemoryGenerationEnabled()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'memory_generation_disabled', $translator->trans('memory.interview.disabled', [], null, $user->getLocale()));
        }

        // the opening line is the owner's, in their language: the playbook itself is in the system prompt
        $conversation = $messageSubmitter->startConversation($translator->trans('memory.interview.opening', [], null, $user->getLocale()), $user, interview: true);

        return $this->json(new ConversationRefResource($conversation->getUuid()->toRfc4122()), Response::HTTP_CREATED);
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The whole memory as a JSON file: themes with their facts, and the inbox', content: new OA\JsonContent(type: 'object'))]
    public function export(MemoryPortability $portability, AuditLogger $audit, #[CurrentUser] User $user): Response
    {
        $response = new JsonResponse($portability->export($user), headers: [
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('ada-memory-%s.json', date('Y-m-d'))),
            'Cache-Control' => 'private, no-store',
        ]);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $audit->record(AuditAction::DATA_EXPORTED, $user, context: ['kind' => 'memory']);

        return InertFile::neutralize($response);
    }

    #[Route('/import', name: 'import', methods: ['POST'])]
    #[OA\RequestBody(description: 'A file made by the export', content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 200, description: 'Every new fact entered the inbox as private; the next maintenance pass files them', content: new OA\JsonContent(ref: new Model(type: MemoryImportResource::class)))]
    #[OA\Response(response: 413, description: '`file_too_large`: more than 1 MB', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 422, description: '`invalid_memory_file`: not a memory export, or more facts than an import takes', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many imports', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function import(
        Request $request,
        MemoryPortability $portability,
        RateLimitGuard $rateLimit,
        TranslatorInterface $translator,
        #[Autowire(service: 'limiter.web_memory_import')] RateLimiterFactory $importLimiter,
        #[CurrentUser] User $user,
    ): JsonResponse {
        $rateLimit->consume($importLimiter, (string) $user->getId());

        $body = $request->getContent();
        if (\strlen($body) > self::MAX_IMPORT_BYTES) {
            throw new ApiProblemException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'file_too_large', $translator->trans('memory.import.too_large'));
        }

        try {
            $file = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);

            return $this->json(new MemoryImportResource(...$portability->import($user, \is_array($file) ? $file : [])));
        } catch (\JsonException|\InvalidArgumentException) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_memory_file', $translator->trans('memory.import.invalid'));
        }
    }

    private function refreshLater(?MemoryTheme $theme): void
    {
        if (null !== $theme?->getId() && !$theme->isCatchAll()) {
            $this->bus->dispatch(new Envelope(new RefreshMemoryTheme($theme->getId()), [new DelayStamp(self::REFRESH_DELAY_MS)]));
        }
    }

    private function themeResource(MemoryTheme $theme, User $user): MemoryThemeResource
    {
        return $this->presenter->theme($theme, $this->archiveRepository->countByTheme($user)[$theme->getName()] ?? 0);
    }

    private function ownedTheme(int $id): MemoryTheme
    {
        $theme = $this->themeRepository->find($id) ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted('OWNER', $theme);

        return $theme;
    }

    private function assertNotCatchAll(MemoryTheme $theme): void
    {
        if ($theme->isCatchAll()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'catch_all_theme', 'The catch-all theme cannot be renamed or deleted.');
        }
    }

    private function ownedFact(int $id): MemoryFact
    {
        $fact = $this->em->find(MemoryFact::class, $id) ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted('OWNER', $fact);

        return $fact;
    }

    // the same fact worded differently would be merged away at the next pass: refuse it now
    private function assertContentIsFree(MemoryTheme $theme, string $content, ?MemoryFact $except): void
    {
        $new = FactMatcher::profile($content);
        foreach ($theme->getFacts() as $fact) {
            if ($fact !== $except && MatchVerdict::SAME === FactMatcher::compare($new, FactMatcher::profile((string) $fact->getContent()))) {
                throw $this->violations->unprocessable('content', 'validator.memory.duplicate_fact', $content);
            }
        }
    }

    private function assertNameIsFree(User $user, string $name, ?MemoryTheme $except): void
    {
        $clash = $this->themeRepository->findOneByOwnerAndName($user, $name);
        if (null !== $clash && $clash->getId() !== $except?->getId()) {
            throw $this->violations->unprocessable('name', 'validator.memory.duplicate_theme', $name);
        }
    }
}

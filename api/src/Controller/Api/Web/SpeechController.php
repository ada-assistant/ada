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

use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Api\Resource\ProblemResource;
use App\Api\Resource\SpeechResource;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Media\AudioGenerator;
use App\Media\InertFile;
use App\Media\SpeechCache;
use App\Media\SpeechText;
use App\Media\VoiceSettings;
use App\Quota\TokenQuotaManager;
use App\Repository\ChatMessageRepository;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Reads an answer of the assistant aloud. The POST is the only thing that calls the audio model, and only
 * when the answer was not read in the last hour; the GET serves what the POST made and never generates.
 */
#[Route('/api/web/conversations/{uuid}/messages/{id}/speech', name: 'api_web_speech_', requirements: ['uuid' => Requirement::UUID, 'id' => Requirement::DIGITS], defaults: ['_format' => 'json'])]
final class SpeechController extends AbstractController
{
    public function __construct(
        private readonly ChatMessageRepository $messages,
        private readonly SpeechCache $cache,
    ) {
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'Where the spoken answer is served', content: new OA\JsonContent(ref: new Model(type: SpeechResource::class)))]
    #[OA\Response(response: 422, description: '`nothing_to_read`: the answer holds nothing a voice can say', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many readings, or `quota_exceeded`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 502, description: '`speech_failed`: the audio model did not answer', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 503, description: '`read_aloud_unavailable`: the instance has no voice', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function create(
        #[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation,
        int $id,
        #[CurrentUser] User $user,
        VoiceSettings $voice,
        AudioGenerator $generator,
        TokenQuotaManager $quota,
        RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_speech')]
        RateLimiterFactory $limiter,
        LoggerInterface $logger,
    ): JsonResponse {
        $message = $this->answer($conversation, $id);
        if (!$voice->readAloud() || !$generator->isConfigured()) {
            throw new ApiProblemException(Response::HTTP_SERVICE_UNAVAILABLE, 'read_aloud_unavailable');
        }

        ['text' => $text, 'truncated' => $truncated] = SpeechText::of((string) $message->getContent(), $voice->maxChars());
        if ('' === $text) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'nothing_to_read');
        }

        $key = $this->cache->key($text, $generator->model());
        if (null === $this->cache->find($conversation, $id, $key)) {
            $rateLimit->consume($limiter, (string) $user->getId());
            if ($quota->isExhausted($user)) {
                throw new ApiProblemException(Response::HTTP_TOO_MANY_REQUESTS, 'quota_exceeded');
            }

            try {
                $result = $generator->generate($text);
            } catch (\RuntimeException $e) {
                $logger->warning('An answer could not be read aloud.', ['owner_id' => $user->getId(), 'conversation_id' => $conversation->getId(), 'reason' => $e->getMessage()]);

                throw new ApiProblemException(Response::HTTP_BAD_GATEWAY, 'speech_failed');
            }

            $this->cache->write($conversation, $id, $key, $result['bytes'], $result['mime']);
            $quota->recordMedia($user, $result['cost']);
        }

        return $this->json(new SpeechResource($this->generateUrl('api_web_speech_show', ['uuid' => $conversation->getUuid()->toRfc4122(), 'id' => $id, 'key' => $key]), $truncated));
    }

    #[Route('/{key}', name: 'show', requirements: ['key' => '[a-f0-9]{32}'], methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The spoken answer', content: new OA\MediaType(mediaType: 'audio/*', schema: new OA\Schema(type: 'string', format: 'binary')))]
    public function show(#[MapEntity(mapping: ['uuid' => 'uuid'])] Conversation $conversation, int $id, string $key): BinaryFileResponse
    {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        $path = $this->cache->find($conversation, $id, $key) ?? throw $this->createNotFoundException('This reading is gone.');

        // a BinaryFileResponse answers the Range requests Safari plays a sound with
        $response = new BinaryFileResponse($path, autoEtag: true);
        $response->headers->set('Content-Type', SpeechCache::mimeOf($path));
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE);
        $response->setPrivate();
        $response->setMaxAge(SpeechCache::LIFETIME);
        InertFile::neutralize($response);

        return $response;
    }

    // an answer of this conversation, of its owner: anything else is the same 404
    private function answer(Conversation $conversation, int $id): ChatMessage
    {
        $this->denyAccessUnlessGranted('OWNER', $conversation);

        $message = $this->messages->find($id);
        if (null === $message || $message->getConversation() !== $conversation || Role::Assistant->value !== $message->getRole() || $message->isError()) {
            throw $this->createNotFoundException();
        }

        return $message;
    }
}

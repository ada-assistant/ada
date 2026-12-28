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
use App\Api\Resource\TranscriptionResource;
use App\Entity\User;
use App\Media\Transcriber;
use App\Quota\TokenQuotaManager;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Dictation: the composer records, this turns the recording into text the user reads before sending.
 * The recording is relayed to the transcription model and never stored; neither it nor the text is logged.
 */
#[Route('/api/web/transcriptions', name: 'api_web_transcriptions', defaults: ['_format' => 'json'], methods: ['POST'])]
final class TranscriptionController extends AbstractController
{
    private const int MAX_BYTES = 10 * 1024 * 1024;

    #[OA\RequestBody(content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['audio'], properties: [
        new OA\Property(property: 'audio', description: 'a recording: WebM, MP4, Ogg, MP3 or WAV, 10 MB at most', type: 'string', format: 'binary'),
    ])))]
    #[OA\Response(response: 200, description: 'What was said', content: new OA\JsonContent(ref: new Model(type: TranscriptionResource::class)))]
    #[OA\Response(response: 413, description: '`audio_too_large`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 415, description: '`audio_unsupported`: not a recording', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 429, description: 'Too many dictations, or `quota_exceeded`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 502, description: '`transcription_failed`: the transcription model did not answer', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 503, description: '`transcription_unavailable`: the instance has no transcription model', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function __invoke(
        Request $request,
        #[CurrentUser] User $user,
        Transcriber $transcriber,
        TokenQuotaManager $quota,
        RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_transcription')]
        RateLimiterFactory $limiter,
        LoggerInterface $logger,
    ): JsonResponse {
        if (!$transcriber->isConfigured()) {
            throw new ApiProblemException(Response::HTTP_SERVICE_UNAVAILABLE, 'transcription_unavailable');
        }
        $rateLimit->consume($limiter, (string) $user->getId());
        if ($quota->isExhausted($user)) {
            throw new ApiProblemException(Response::HTTP_TOO_MANY_REQUESTS, 'quota_exceeded');
        }

        $audio = $request->files->get('audio');
        if (!$audio instanceof UploadedFile) {
            throw new ApiProblemException(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'audio_unsupported');
        }
        // a file PHP itself refused for its size never reaches the disk
        if (\in_array($audio->getError(), [\UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true) || ($audio->isValid() && $audio->getSize() > self::MAX_BYTES)) {
            throw new ApiProblemException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'audio_too_large');
        }
        $extension = $audio->isValid() && $audio->getSize() > 0 ? $transcriber->extensionOf($audio->getPathname()) : null;
        if (null === $extension) {
            throw new ApiProblemException(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'audio_unsupported');
        }

        try {
            $result = $transcriber->transcribe($audio->getPathname(), $extension, $user->getLocale());
        } catch (\RuntimeException $e) {
            $logger->warning('A dictation could not be transcribed.', ['owner_id' => $user->getId(), 'bytes' => $audio->getSize(), 'reason' => $e->getMessage()]);

            throw new ApiProblemException(Response::HTTP_BAD_GATEWAY, 'transcription_failed');
        }

        $quota->recordMedia($user, $result['cost']);

        return $this->json(new TranscriptionResource($result['text']));
    }
}

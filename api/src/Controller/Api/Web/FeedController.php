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

use App\Api\Presenter\IntegrationPresenter;
use App\Api\RateLimitGuard;
use App\Api\Resource\DiscoveredFeedResource;
use App\Api\Resource\FeedDetailResource;
use App\Api\Resource\FeedDiscoveryResource;
use App\Api\Resource\FeedEntryResource;
use App\Api\Resource\FeedListResource;
use App\Api\Resource\FeedResource;
use App\Api\ViolationFactory;
use App\Dto\Web\FeedRequest;
use App\Entity\Feed;
use App\Entity\User;
use App\Feed\FeedReader;
use App\Http\SourceFetchException;
use App\Repository\FeedRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/web/feeds', name: 'api_web_feeds_', defaults: ['_format' => 'json'])]
final class FeedController extends AbstractController
{
    private const int DETAIL_ENTRIES = 5;

    private const int MAX_ENTRIES_READ = 50;

    public function __construct(
        private readonly IntegrationPresenter $presenter,
        private readonly FeedReader $reader,
        private readonly ViolationFactory $violations,
        private readonly EntityManagerInterface $em,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_source_check')]
        private readonly RateLimiterFactory $sourceCheckLimiter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s RSS/Atom feeds', content: new OA\JsonContent(ref: new Model(type: FeedListResource::class)))]
    public function list(FeedRepository $repository, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new FeedListResource(array_map($this->presenter->feed(...), $repository->findByOwner($user))));
    }

    #[Route('/discover', name: 'discover', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The feeds advertised by a page; empty when none, or when the page cannot be read', content: new OA\JsonContent(ref: new Model(type: FeedDiscoveryResource::class)))]
    public function discover(#[CurrentUser] User $user, #[MapQueryParameter] string $url = ''): JsonResponse
    {
        $url = trim($url);
        if ('' === $url) {
            return $this->json(new FeedDiscoveryResource([]));
        }

        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        try {
            $feeds = $this->reader->discover($url);
        } catch (\Throwable) {
            $feeds = [];
        }

        return $this->json(new FeedDiscoveryResource(array_map(
            static fn (array $feed): DiscoveredFeedResource => new DiscoveredFeedResource($feed['url'], $feed['title']),
            $feeds,
        )));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new feed, once it has been read', content: new OA\JsonContent(ref: new Model(type: FeedResource::class)))]
    public function create(#[MapRequestPayload] FeedRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $feed = (new Feed())->setOwner($user);
        $this->apply($feed, $payload);
        $this->violations->probe(fn () => $this->reader->validate($feed), 'url', 'feed.flash.invalid_feed');

        $this->em->persist($feed);
        $this->em->flush();

        return $this->json($this->presenter->feed($feed), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('OWNER', 'feed')]
    #[OA\Response(response: 200, description: 'The feed with its five most recent entries, read live; a failed read answers 200 with no entries and `sync.status = error`', content: new OA\JsonContent(ref: new Model(type: FeedDetailResource::class)))]
    public function show(Feed $feed, #[CurrentUser] User $user): JsonResponse
    {
        return $this->detail($feed, $user);
    }

    #[Route('/{id}/refresh', name: 'refresh', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'feed')]
    #[OA\Response(response: 200, description: 'The feed detail after a fresh read', content: new OA\JsonContent(ref: new Model(type: FeedDetailResource::class)))]
    public function refresh(Feed $feed, #[CurrentUser] User $user): JsonResponse
    {
        return $this->detail($feed, $user);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('OWNER', 'feed')]
    #[OA\Response(response: 200, description: 'The updated feed', content: new OA\JsonContent(ref: new Model(type: FeedResource::class)))]
    public function update(Feed $feed, #[MapRequestPayload] FeedRequest $payload): JsonResponse
    {
        $this->apply($feed, $payload);
        // the read is stamped on a throwaway copy: a rejected URL must not mark the stored one as failing
        $probe = (new Feed())->setUrl((string) $feed->getUrl());
        $this->violations->probe(fn () => $this->reader->validate($probe), 'url', 'feed.flash.invalid_feed');
        $feed->recordSync($probe->getLastCheckedAt() ?? new \DateTimeImmutable(), $probe->getLastError(), $probe->getItemCount());
        $this->em->flush();

        return $this->json($this->presenter->feed($feed));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'feed')]
    #[OA\Response(response: 204, description: 'The feed is deleted')]
    public function delete(Feed $feed): void
    {
        $this->em->remove($feed);
        $this->em->flush();
    }

    private function detail(Feed $feed, User $user): JsonResponse
    {
        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        try {
            $entries = $this->reader->read($feed, null, self::MAX_ENTRIES_READ);
        } catch (SourceFetchException) {
            $entries = [];
        }
        // the reader stamps its outcome with a targeted UPDATE: pick it up
        $this->em->refresh($feed);

        // feeds are not all newest-first; undated entries sink
        usort($entries, static fn (array $a, array $b): int => strcmp((string) $b['published'], (string) $a['published']));

        return $this->json(new FeedDetailResource(
            $this->presenter->feed($feed),
            array_map(
                static fn (array $entry): FeedEntryResource => new FeedEntryResource((string) $entry['title'], (string) $entry['link'], $entry['published']),
                \array_slice($entries, 0, self::DETAIL_ENTRIES),
            ),
            $this->presenter->usedBy($user, 'feed', (int) $feed->getId()),
        ));
    }

    private function apply(Feed $feed, FeedRequest $payload): void
    {
        $feed->setLabel(trim($payload->label))->setUrl(trim($payload->url));
    }
}

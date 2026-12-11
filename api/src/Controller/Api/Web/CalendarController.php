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
use App\Api\Resource\CalendarDetailResource;
use App\Api\Resource\CalendarEventResource;
use App\Api\Resource\CalendarListResource;
use App\Api\Resource\CalendarResource;
use App\Api\Resource\CalendarValidationResource;
use App\Api\ViolationFactory;
use App\Calendar\CalendarFeedReader;
use App\Dto\Web\CalendarRequest;
use App\Dto\Web\CalendarValidationRequest;
use App\Entity\Calendar;
use App\Entity\User;
use App\Http\SourceFetchException;
use App\Repository\CalendarRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/web/calendars', name: 'api_web_calendars_', defaults: ['_format' => 'json'])]
final class CalendarController extends AbstractController
{
    private const int UPCOMING_DAYS = 90;

    private const int MAX_WEEK_EVENTS = 50;

    public function __construct(
        private readonly IntegrationPresenter $presenter,
        private readonly CalendarFeedReader $reader,
        private readonly ViolationFactory $violations,
        private readonly EntityManagerInterface $em,
        private readonly RateLimitGuard $rateLimit,
        #[Autowire(service: 'limiter.web_source_check')]
        private readonly RateLimiterFactory $sourceCheckLimiter,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s iCal feeds (host only, the URL is a secret)', content: new OA\JsonContent(ref: new Model(type: CalendarListResource::class)))]
    public function list(CalendarRepository $repository, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json(new CalendarListResource(array_map($this->presenter->calendar(...), $repository->findByOwner($user))));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new calendar, once its feed has been read', content: new OA\JsonContent(ref: new Model(type: CalendarResource::class)))]
    public function create(#[MapRequestPayload] CalendarRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        if ('' === trim((string) $payload->url)) {
            throw $this->violations->unprocessable('url', 'This value should not be blank.');
        }

        $calendar = (new Calendar())->setOwner($user);
        $this->apply($calendar, $payload);
        // nothing is flushed when it throws: the managed entity may hold the rejected URL, but never
        // reaches the database
        $this->violations->probe(fn () => $this->reader->validate($calendar), 'url', 'calendar.flash.invalid_feed');

        $this->em->persist($calendar);
        $this->em->flush();

        return $this->json($this->presenter->calendar($calendar), Response::HTTP_CREATED);
    }

    #[Route('/validate', name: 'validate', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'Whether the link can be read as iCal, and how many events start in the next 90 days; nothing is saved', content: new OA\JsonContent(ref: new Model(type: CalendarValidationResource::class)))]
    public function validate(#[MapRequestPayload] CalendarValidationRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        $now = new \DateTimeImmutable();
        try {
            $events = $this->reader->read((new Calendar())->setUrl(trim($payload->url)), $now, $now->modify('+'.self::UPCOMING_DAYS.' days'));
        } catch (SourceFetchException $e) {
            return $this->json(new CalendarValidationResource(false, 0, $e->getReason()));
        }

        return $this->json(new CalendarValidationResource(true, \count($this->upcoming($events, $now)), null));
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('OWNER', 'calendar')]
    #[OA\Response(response: 200, description: 'The calendar with this week\'s events, read live; a failed read answers 200 with no events and `sync.status = error`', content: new OA\JsonContent(ref: new Model(type: CalendarDetailResource::class)))]
    public function show(Calendar $calendar, #[CurrentUser] User $user): JsonResponse
    {
        return $this->detail($calendar, $user);
    }

    #[Route('/{id}/refresh', name: 'refresh', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'calendar')]
    #[OA\Response(response: 200, description: 'The calendar detail after a fresh read', content: new OA\JsonContent(ref: new Model(type: CalendarDetailResource::class)))]
    public function refresh(Calendar $calendar, #[CurrentUser] User $user): JsonResponse
    {
        return $this->detail($calendar, $user);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('OWNER', 'calendar')]
    #[OA\Response(response: 200, description: 'The updated calendar; a missing `url` keeps the stored one', content: new OA\JsonContent(ref: new Model(type: CalendarResource::class)))]
    public function update(Calendar $calendar, #[MapRequestPayload] CalendarRequest $payload): JsonResponse
    {
        $this->apply($calendar, $payload);
        // the read is stamped on a throwaway copy: a rejected URL must not mark the stored one as failing
        $probe = (new Calendar())->setUrl((string) $calendar->getUrl());
        $this->violations->probe(fn () => $this->reader->validate($probe), 'url', 'calendar.flash.invalid_feed');
        $calendar->recordSync($probe->getLastCheckedAt() ?? new \DateTimeImmutable(), $probe->getLastError(), $probe->getItemCount());
        $this->em->flush();

        return $this->json($this->presenter->calendar($calendar));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'calendar')]
    #[OA\Response(response: 204, description: 'The calendar is deleted')]
    public function delete(Calendar $calendar): void
    {
        $this->em->remove($calendar);
        $this->em->flush();
    }

    private function detail(Calendar $calendar, User $user): JsonResponse
    {
        $this->rateLimit->consume($this->sourceCheckLimiter, 'user-'.$user->getId());

        $now = new \DateTimeImmutable();
        $weekStart = $now->modify('monday this week')->setTime(0, 0);
        $weekEnd = $weekStart->modify('+7 days');

        // one fetch serves both the week and the 90-day count
        try {
            $events = $this->reader->read($calendar, $weekStart, $now->modify('+'.self::UPCOMING_DAYS.' days'));
        } catch (SourceFetchException) {
            $events = [];
        }
        // the reader stamps its outcome with a targeted UPDATE: pick it up
        $this->em->refresh($calendar);

        $week = [];
        foreach ($events as $event) {
            $start = $this->parse($event['start']);
            if (null !== $start && $start < $weekEnd) {
                $week[] = [$start, $event];
            }
        }
        usort($week, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $this->json(new CalendarDetailResource(
            $this->presenter->calendar($calendar),
            array_map(
                static fn (array $item): CalendarEventResource => new CalendarEventResource((string) $item[1]['summary'], $item[1]['start'], $item[1]['end'], (bool) $item[1]['all_day']),
                \array_slice($week, 0, self::MAX_WEEK_EVENTS),
            ),
            \count($this->upcoming($events, $now)),
            $calendar->getUrlTail(),
            $this->presenter->usedBy($user, 'calendar', (int) $calendar->getId()),
        ));
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return list<array<string, mixed>>
     */
    private function upcoming(array $events, \DateTimeImmutable $now): array
    {
        return array_values(array_filter($events, function (array $event) use ($now): bool {
            $start = $this->parse($event['start']);

            // an all-day event of today is still ahead of us
            return null !== $start && $start >= (true === $event['all_day'] ? $now->setTime(0, 0) : $now);
        }));
    }

    private function parse(mixed $date): ?\DateTimeImmutable
    {
        try {
            return \is_string($date) ? new \DateTimeImmutable($date) : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function apply(Calendar $calendar, CalendarRequest $payload): void
    {
        $calendar->setLabel(trim($payload->label));
        if ('' !== trim((string) $payload->url)) {
            $calendar->setUrl(trim((string) $payload->url));
        }
    }
}

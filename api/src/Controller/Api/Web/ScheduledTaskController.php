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

use App\Api\Presenter\ScheduledTaskDetailPresenter;
use App\Api\Presenter\ScheduledTaskPresenter;
use App\Api\Problem\ApiProblemException;
use App\Api\Resource\ProblemResource;
use App\Api\Resource\ScheduledTaskDetailResource;
use App\Api\Resource\ScheduledTaskListResource;
use App\Api\Resource\ScheduledTaskResource;
use App\Api\Resource\SchedulePreviewResource;
use App\Api\Resource\WebhookUrlResource;
use App\Api\ViolationFactory;
use App\Dto\Web\ScheduledTaskRequest;
use App\Dto\Web\SchedulePreviewRequest;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\ScheduleFrequency;
use App\Enum\TaskTrigger;
use App\Http\AppUrl;
use App\Message\RunScheduledTask;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\ScheduledTaskFormMapper;
use App\Schedule\ScheduleLabelFormatter;
use App\Schedule\SchedulePresetRegistry;
use App\Schedule\Trigger\InvalidTriggerConfigException;
use App\Schedule\Trigger\WebhookToken;
use App\Security\FreshAuthentication;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/web/scheduled-tasks', name: 'api_web_scheduled_tasks_', defaults: ['_format' => 'json'])]
final class ScheduledTaskController extends AbstractController
{
    public function __construct(
        private readonly ScheduledTaskPresenter $presenter,
        private readonly ScheduledTaskFormMapper $mapper,
        private readonly ScheduledTaskRunRepository $runRepository,
        private readonly EntityManagerInterface $em,
        private readonly ViolationFactory $violations,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The user\'s tasks with their latest run, and the preset catalog', content: new OA\JsonContent(ref: new Model(type: ScheduledTaskListResource::class)))]
    public function list(ScheduledTaskRepository $taskRepository, SchedulePresetRegistry $presets, #[CurrentUser] User $user): JsonResponse
    {
        $tasks = $taskRepository->findByOwner($user);
        $latestRuns = $this->runRepository->findLatestByTasks($tasks);

        return $this->json(new ScheduledTaskListResource(
            array_map(fn (ScheduledTask $task): ScheduledTaskResource => $this->presenter->present($task, $latestRuns[$task->getId()] ?? null), $tasks),
            array_map($this->presenter->preset(...), $presets->available()),
        ));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Response(response: 201, description: 'The new task', content: new OA\JsonContent(ref: new Model(type: ScheduledTaskResource::class)))]
    public function create(#[MapRequestPayload] ScheduledTaskRequest $payload, #[CurrentUser] User $user): JsonResponse
    {
        $task = (new ScheduledTask())->setOwner($user);
        $this->apply($payload, $task);

        $this->em->persist($task);
        $this->em->flush();

        return $this->json($this->presenter->present($task), Response::HTTP_CREATED);
    }

    #[Route('/preview', name: 'preview', methods: ['POST'])]
    #[OA\Response(response: 200, description: 'The schedule as it would be saved: its sentence and its next runs', content: new OA\JsonContent(ref: new Model(type: SchedulePreviewResource::class)))]
    public function preview(#[MapRequestPayload] SchedulePreviewRequest $payload, ScheduledTaskDetailPresenter $detail, ScheduleLabelFormatter $labels, #[CurrentUser] User $user): JsonResponse
    {
        if (ScheduleFrequency::CUSTOM === $payload->frequency) {
            throw $this->violations->unprocessable('frequency', 'form.scheduled_task.frequency.invalid');
        }

        // a throwaway task, filled by the mapper the save goes through
        $task = (new ScheduledTask())->setOwner($user);
        try {
            $this->mapper->applySchedule($payload->toModel(), $task);
        } catch (\InvalidArgumentException) {
            throw $this->violations->unprocessable('frequency', 'form.scheduled_task.frequency.invalid');
        }

        return $this->json(new SchedulePreviewResource(
            $labels->format($task, $user->getLocale()),
            array_map(static fn (\DateTimeImmutable $at): string => $at->format(\DATE_ATOM), $detail->upcoming($task)),
        ));
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('OWNER', 'task')]
    #[OA\Response(response: 200, description: 'The task and its recent runs', content: new OA\JsonContent(ref: new Model(type: ScheduledTaskDetailResource::class)))]
    public function show(ScheduledTask $task, ScheduledTaskDetailPresenter $detail, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($detail->detail($task, $user));
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['PUT'])]
    #[IsGranted('OWNER', 'task')]
    #[OA\Response(response: 200, description: 'The updated task (re-activated)', content: new OA\JsonContent(ref: new Model(type: ScheduledTaskResource::class)))]
    public function update(ScheduledTask $task, #[MapRequestPayload] ScheduledTaskRequest $payload): JsonResponse
    {
        $this->apply($payload, $task);
        $this->em->flush();

        return $this->json($this->presenter->present($task));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'task')]
    #[OA\Response(response: 204, description: 'The task is deleted, with its conversation')]
    public function delete(ScheduledTask $task): void
    {
        $this->em->remove($task);
        $this->em->flush();
    }

    #[Route('/{id}/toggle', name: 'toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'task')]
    #[OA\Response(response: 200, description: 'The task, activated or paused', content: new OA\JsonContent(ref: new Model(type: ScheduledTaskResource::class)))]
    public function toggle(ScheduledTask $task): JsonResponse
    {
        $activate = !$task->isActive();

        if ($activate && null !== $task->getEndsAt() && $task->getEndsAt() <= new \DateTimeImmutable()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'task_ended');
        }

        $task->setActive($activate);

        // re-activating a recurring task that lost its nextRunAt: recompute it (a custom cron is kept as it is)
        if ($activate && $task->isRecurring() && null === $task->getNextRunAt()) {
            $this->mapper->applySchedule($this->mapper->applyToModel($task), $task);
        }

        // back from a pause, a polled trigger starts from what is there now, not from what piled up
        if ($activate && $task->getTriggerType()->isPolled()) {
            $task->setTriggerCursor(null);
        }

        $this->em->flush();

        return $this->json($this->presenter->present($task));
    }

    #[Route('/{id}/webhook-token', name: 'webhook_token', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'task')]
    #[OA\Response(response: 200, description: 'The webhook URL of the task, answered this once: only its hash is kept. Any earlier URL stops working.', content: new OA\JsonContent(ref: new Model(type: WebhookUrlResource::class)))]
    #[OA\Response(response: 403, description: '`reauth_required`: replacing an existing URL needs a recent authentication', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    #[OA\Response(response: 409, description: '`not_a_webhook_task`: the task has another trigger', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
    public function webhookToken(ScheduledTask $task, FreshAuthentication $freshAuthentication, AppUrl $appUrl): JsonResponse
    {
        if (TaskTrigger::WEBHOOK !== $task->getTriggerType()) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, 'not_a_webhook_task');
        }

        // the first URL is part of setting the task up; replacing one cuts off whoever calls it
        if (null !== $task->getWebhookTokenHash()) {
            $freshAuthentication->require();
        }

        $token = WebhookToken::generate();
        $task->setWebhookTokenHash(WebhookToken::hash($token));
        $this->em->flush();

        return $this->json(new WebhookUrlResource($appUrl->absolute(WebhookToken::PATH.$token)));
    }

    #[Route('/{id}/run', name: 'run', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'task')]
    #[OA\Response(response: 202, description: 'A run is queued for the worker')]
    public function run(ScheduledTask $task, MessageBusInterface $messageBus): Response
    {
        $messageBus->dispatch(new RunScheduledTask($task->getId() ?? throw new \LogicException('Task has no ID.')));

        return new Response(status: Response::HTTP_ACCEPTED);
    }

    private function apply(ScheduledTaskRequest $payload, ScheduledTask $task): void
    {
        try {
            $this->mapper->applyToTask($payload->toModel(), $task);
        } catch (InvalidTriggerConfigException $e) {
            throw $this->violations->unprocessable($e->field, $e->messageKey);
        } catch (\InvalidArgumentException) {
            throw $this->violations->unprocessable('frequency', 'form.scheduled_task.frequency.invalid');
        }
    }
}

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

namespace App\Api\Presenter;

use App\Api\Resource\AdminFailedMessageListResource;
use App\Api\Resource\AdminFailedMessageResource;
use App\Api\Resource\AdminStatusCheckResource;
use App\Api\Resource\AdminStatusJobResource;
use App\Api\Resource\AdminStatusProcessResource;
use App\Api\Resource\AdminStatusQueueResource;
use App\Api\Resource\AdminStatusResource;
use App\Health\InstanceStatus;
use App\Messenger\FailedMessage;
use App\Messenger\FailedMessages;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class StatusPresenter
{
    public function __construct(
        private InstanceStatus $status,
        private FailedMessages $messages,
        private TranslatorInterface $translator,
    ) {
    }

    public function status(): AdminStatusResource
    {
        $state = $this->status->collect();

        $queues = [];
        foreach ($state['queues'] as $name => $count) {
            $queues[] = new AdminStatusQueueResource($name, $count);
        }

        return new AdminStatusResource(
            $state['ok'],
            $state['version'],
            array_map(fn (array $c): AdminStatusCheckResource => new AdminStatusCheckResource($c['name'], $this->label($c['name']), $c['ok'], $c['detail']), $state['checks']),
            array_map(static fn (array $p): AdminStatusProcessResource => new AdminStatusProcessResource($p['kind'], $p['host'], $p['detail'], $p['alive'], $p['beat_seconds_ago'], $p['busy_for_seconds']), $state['processes']),
            $queues,
            array_map(static fn (array $j): AdminStatusJobResource => new AdminStatusJobResource($j['name'], $j['last_run_seconds_ago'], $j['last_failure']), $state['jobs']),
            $state['late_tasks'],
        );
    }

    public function failedMessages(): AdminFailedMessageListResource
    {
        return new AdminFailedMessageListResource(
            array_map(static fn (FailedMessage $m): AdminFailedMessageResource => new AdminFailedMessageResource(
                $m->id,
                $m->class,
                $m->transport,
                $m->failedAt?->format(\DATE_ATOM),
                $m->attempts,
                $m->errorClass,
                $m->replayable,
                $m->conversationId,
                $m->taskId,
                $m->ownerId,
            ), $this->messages->list()),
            $this->messages->count(),
        );
    }

    // a check is named `kind` or `kind.subject` (`worker.chat`, `gateway.slack`)
    private function label(string $check): string
    {
        [$kind, $subject] = explode('.', $check, 2) + [1 => ''];

        return match ($kind) {
            'database' => $this->translator->trans('admin.status.check.database'),
            'migrations' => $this->translator->trans('admin.status.check.migrations'),
            'queue_table' => $this->translator->trans('admin.status.check.queue_table'),
            'queue' => $this->translator->trans('admin.status.check.queue', ['name' => $subject]),
            'worker' => $this->translator->trans('admin.status.check.worker', ['name' => $subject]),
            'gateway' => $this->translator->trans('admin.status.check.gateway', ['name' => $subject]),
            'job' => $this->translator->trans('admin.status.check.job', ['name' => $subject]),
            default => $check,
        };
    }
}

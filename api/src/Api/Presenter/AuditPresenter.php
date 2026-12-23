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

use App\Api\Resource\AuditDetailResource;
use App\Api\Resource\AuditEventPageResource;
use App\Api\Resource\AuditEventResource;
use App\Audit\AdminAuditView;
use App\Entity\AuditEvent;
use App\Entity\User;
use App\Http\UserAgentSummary;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class AuditPresenter
{
    public const int PAGE_SIZE = 50;
    public const int OWN_PAGE_SIZE = 20;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The whole journal, as an administrator reads it.
     *
     * @param list<AuditEvent> $rows one more than the page when there is a next one
     */
    public function page(array $rows): AuditEventPageResource
    {
        return $this->paged($rows, self::PAGE_SIZE, fn (AuditEvent $event): AuditEventResource => $this->present($event, admin: true));
    }

    /**
     * One account's own activity. Who else acted on it, and from where, is none of its business.
     *
     * @param list<AuditEvent> $rows
     */
    public function ownPage(array $rows, User $viewer): AuditEventPageResource
    {
        return $this->paged($rows, self::OWN_PAGE_SIZE, function (AuditEvent $event) use ($viewer): AuditEventResource {
            $signed = null !== $event->getActor() || null !== $event->getActorLabel();
            $byOther = $signed && $event->getActor()?->getId() !== $viewer->getId();

            return $this->present($event, $byOther);
        });
    }

    /**
     * @param list<AuditEvent>                         $rows
     * @param \Closure(AuditEvent): AuditEventResource $present
     */
    private function paged(array $rows, int $size, \Closure $present): AuditEventPageResource
    {
        return new AuditEventPageResource(array_map($present, \array_slice($rows, 0, $size)), \count($rows) > $size);
    }

    private function present(AuditEvent $event, bool $byOther = false, bool $admin = false): AuditEventResource
    {
        $client = null;
        if (!$byOther && null !== $event->getUserAgent()) {
            $summary = UserAgentSummary::of($event->getUserAgent());
            $client = implode(' · ', array_filter([$summary->browser, $summary->os])) ?: null;
        }

        return new AuditEventResource(
            (int) $event->getId(),
            $event->getOccurredAt()->format(\DATE_ATOM),
            $event->getAction()->value,
            $this->translator->trans($event->getAction()->translationKey()),
            'success' === $event->getOutcome()->value,
            $byOther ? $this->translator->trans('audit.administrator') : $event->getActorLabel(),
            $event->getSubject()?->getEmail(),
            $admin ? AdminAuditView::targetLabel($event) : $event->getTargetLabel(),
            $event->getOrigin()->value,
            $byOther ? null : $event->getIp(),
            $client,
            $this->details($admin ? AdminAuditView::context($event) : $event->getContext()),
        );
    }

    /**
     * @param array<string, scalar|null> $context
     *
     * @return list<AuditDetailResource>
     */
    private function details(array $context): array
    {
        $details = [];
        foreach ($context as $key => $value) {
            $details[] = new AuditDetailResource($key, $this->translator->trans('audit.context.'.$key), match (true) {
                \is_bool($value) => $this->translator->trans($value ? 'audit.yes' : 'audit.no'),
                'reason' === $key => $this->translator->trans('audit.reason.'.$value),
                'method' === $key => $this->translator->trans('audit.method.'.$value),
                default => (string) $value,
            });
        }

        return $details;
    }
}

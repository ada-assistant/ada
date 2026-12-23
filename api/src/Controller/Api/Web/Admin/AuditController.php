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

namespace App\Controller\Api\Web\Admin;

use App\Api\Presenter\AuditPresenter;
use App\Api\Resource\AuditEventPageResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditCsv;
use App\Audit\AuditLogger;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\AuditOutcome;
use App\Media\InertFile;
use App\Repository\AuditEventRepository;
use App\Repository\AuditFilter;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The audit journal: read and exported, never changed. ROLE_ADMIN comes from `access_control`.
 */
#[Route('/api/web/admin/audit', name: 'api_web_admin_audit_', defaults: ['_format' => 'json'])]
#[OA\Response(response: 403, description: '`forbidden`: not an administrator', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
#[OA\Parameter(name: 'action', in: 'query', schema: new OA\Schema(type: 'string'))]
#[OA\Parameter(name: 'family', in: 'query', description: 'the prefix of the actions, e.g. `login` or `admin`', schema: new OA\Schema(type: 'string'))]
#[OA\Parameter(name: 'outcome', in: 'query', schema: new OA\Schema(type: 'string', enum: ['success', 'failure']))]
#[OA\Parameter(name: 'user', in: 'query', description: 'a part of the e-mail of who acted or was acted on', schema: new OA\Schema(type: 'string'))]
#[OA\Parameter(name: 'from', in: 'query', description: 'first day, in the reader\'s timezone', schema: new OA\Schema(type: 'string', format: 'date'))]
#[OA\Parameter(name: 'to', in: 'query', description: 'last day, included', schema: new OA\Schema(type: 'string', format: 'date'))]
final class AuditController extends AbstractController
{
    public function __construct(
        private readonly AuditEventRepository $events,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Parameter(name: 'before', in: 'query', description: 'the id of the last line already shown', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'A page of the journal, newest first', content: new OA\JsonContent(ref: new Model(type: AuditEventPageResource::class)))]
    public function list(Request $request, AuditPresenter $presenter, #[CurrentUser] User $user): JsonResponse
    {
        $before = $request->query->getInt('before');

        // one row over the page: cheaper than a second COUNT
        return $this->json($presenter->page($this->events->findPage($this->filter($request, $user), $before > 0 ? $before : null, AuditPresenter::PAGE_SIZE + 1)));
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The filtered journal as CSV, 100 000 lines at most', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string')))]
    public function export(Request $request, AuditCsv $csv, AuditLogger $audit, #[CurrentUser] User $user): Response
    {
        $filter = $this->filter($request, $user);
        $audit->record(AuditAction::ADMIN_AUDIT_EXPORTED, $user, context: [
            'action' => $filter->action?->value,
            'family' => $filter->family,
            'outcome' => $filter->outcome?->value,
            'from' => $filter->from?->format(\DATE_ATOM),
            'to' => $filter->until?->format(\DATE_ATOM),
        ]);

        $response = new StreamedResponse(static function () use ($csv, $filter): void {
            $output = fopen('php://output', 'w');
            \assert(false !== $output);
            $csv->write($output, $filter);
            fclose($output);
        }, headers: [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('ada-audit-%s.csv', date('Y-m-d'))),
            'Cache-Control' => 'private, no-store',
        ]);

        return InertFile::neutralize($response);
    }

    // a filter that means nothing is refused: an export must never be wider than what was asked
    private function filter(Request $request, User $reader): AuditFilter
    {
        $query = $request->query;
        $action = $query->getString('action');
        $family = $query->getString('family');
        $outcome = $query->getString('outcome');
        $timezone = new \DateTimeZone($reader->getTimezone() ?? 'UTC');

        return new AuditFilter(
            '' === $action ? null : (AuditAction::tryFrom($action) ?? throw $this->createNotFoundException()),
            '' === $family ? null : (\in_array($family, AuditAction::families(), true) ? $family : throw $this->createNotFoundException()),
            '' === $outcome ? null : (AuditOutcome::tryFrom($outcome) ?? throw $this->createNotFoundException()),
            trim($query->getString('user')) ?: null,
            $this->day($query->getString('from'), $timezone),
            $this->day($query->getString('to'), $timezone)?->modify('+1 day'),
        );
    }

    // midnight of that day for the reader, in the timezone the dates are stored in
    private function day(string $day, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        if ('' === $day) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $timezone);
        if (false === $date || $date->format('Y-m-d') !== $day) {
            throw $this->createNotFoundException();
        }

        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}

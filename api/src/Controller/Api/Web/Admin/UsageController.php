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

use App\Api\Problem\ApiProblemException;
use App\Api\Resource\AdminUsageResource;
use App\Api\Resource\ProblemResource;
use App\Audit\AuditLogger;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Media\InertFile;
use App\Quota\UsageCsv;
use App\Quota\UsageReport;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What the instance consumes. ROLE_ADMIN comes from `access_control`.
 */
#[Route('/api/web/admin/usage', name: 'api_web_admin_usage_', defaults: ['_format' => 'json'])]
#[OA\Response(response: 403, description: '`forbidden`: not an administrator', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
#[OA\Response(response: 422, description: '`invalid_period` or `invalid_group`', content: new OA\JsonContent(ref: new Model(type: ProblemResource::class)))]
#[OA\Parameter(name: 'from', in: 'query', description: 'first day (UTC), the first of the month by default', schema: new OA\Schema(type: 'string', format: 'date'))]
#[OA\Parameter(name: 'to', in: 'query', description: 'last day (UTC), included, today by default', schema: new OA\Schema(type: 'string', format: 'date'))]
final class UsageController extends AbstractController
{
    private const array GROUPS = ['user', 'model', 'tier', 'source', 'day', 'month'];

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'show', methods: ['GET'])]
    #[OA\Parameter(name: 'group_by', in: 'query', schema: new OA\Schema(type: 'string', enum: self::GROUPS))]
    #[OA\Parameter(name: 'user', in: 'query', description: 'the lines of this account only', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'The usage of the period, added up', content: new OA\JsonContent(ref: new Model(type: AdminUsageResource::class)))]
    public function show(Request $request, UsageReport $report): JsonResponse
    {
        [$from, $to] = $this->period($request);
        $group = $request->query->getString('group_by', 'user');
        if (!\in_array($group, self::GROUPS, true)) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_group', 'This grouping does not exist.');
        }
        $userId = $request->query->getInt('user');

        return $this->json($report->instance($from, $to, $group, $userId > 0 ? $userId : null));
    }

    #[Route('/export', name: 'export', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'The lines of the period as CSV', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string')))]
    public function export(Request $request, UsageCsv $csv, AuditLogger $audit, #[CurrentUser] User $user): Response
    {
        [$from, $to] = $this->period($request);
        $audit->record(AuditAction::ADMIN_USAGE_EXPORTED, $user, context: ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);

        $response = new StreamedResponse(static function () use ($csv, $from, $to): void {
            $output = fopen('php://output', 'w');
            \assert(false !== $output);
            $csv->write($output, $from, $to);
            fclose($output);
        }, headers: [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('ada-usage-%s_%s.csv', $from->format('Y-m-d'), $to->format('Y-m-d'))),
            'Cache-Control' => 'private, no-store',
        ]);

        return InertFile::neutralize($response);
    }

    /**
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private function period(Request $request): array
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $from = self::day($request->query->getString('from'), $today->modify('first day of this month'));
        $to = self::day($request->query->getString('to'), $today);

        if ($from > $to || $from < $to->modify('-24 months')) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_period', 'A period starts before it ends and covers 24 months at most.');
        }

        return [$from, $to];
    }

    private static function day(string $day, \DateTimeImmutable $default): \DateTimeImmutable
    {
        if ('' === $day) {
            return $default;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $day) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_period', 'A day is written YYYY-MM-DD.');
        }

        return $date;
    }
}

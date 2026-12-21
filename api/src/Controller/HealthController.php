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

namespace App\Controller;

use App\Api\Problem\ApiProblemException;
use App\Health\HealthChecker;
use App\Health\HealthReport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public, for a container healthcheck or an operator's monitor. Anonymous callers get the verdict only: no version,
 * no name of a check, no error message. The detail is in `ada:status`.
 */
final class HealthController extends AbstractController
{
    public function __construct(private readonly HealthChecker $checker)
    {
    }

    #[Route('/api/health/live', name: 'health_live', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return $this->verdict(null);
    }

    #[Route('/api/health/ready', name: 'health_ready', methods: ['GET'])]
    public function ready(): JsonResponse
    {
        return $this->verdict($this->checker->ready());
    }

    #[Route('/api/health', name: 'health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return $this->verdict($this->checker->full());
    }

    private function verdict(?HealthReport $report): JsonResponse
    {
        if (null !== $report && !$report->ok()) {
            throw new ApiProblemException(503, 'not_ready', 'The instance is not ready.', null, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['status' => 'ok'], headers: ['Cache-Control' => 'no-store']);
    }
}

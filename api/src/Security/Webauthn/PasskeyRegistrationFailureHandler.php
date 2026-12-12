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

namespace App\Security\Webauthn;

use App\Api\Problem\ApiProblemResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\Bundle\Security\Handler\FailureHandler;

/**
 * The bundle catches whatever breaks a registration and answers with the exception's own message:
 * nothing reaches the log, and the browser is told about the internals. A credential only gets
 * here once the browser and the authenticator agreed to create it, so a refusal is a fault of the
 * installation (relying party, origin, storage) and is reported as one.
 */
final readonly class PasskeyRegistrationFailureHandler implements FailureHandler
{
    public const string PROBLEM_CODE = 'passkey_registration_failed';

    public function __construct(private LoggerInterface $logger)
    {
    }

    public function onFailure(Request $request, ?\Throwable $exception = null): Response
    {
        // the bundle wraps the cause in an AuthenticationException
        $cause = $exception?->getPrevious() ?? $exception;
        $this->logger->error('A passkey registration was refused.', ['exception' => $cause, 'reason' => $cause?->getMessage()]);

        return ApiProblemResponse::create(Response::HTTP_BAD_REQUEST, self::PROBLEM_CODE);
    }
}

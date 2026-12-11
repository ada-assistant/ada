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

namespace App\Security;

use App\Api\Problem\ApiProblemException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Gates what a hijacked session must not be able to do (approving a device, widening its trust):
 * the user typed their credentials or used a passkey a moment ago (`security.yaml` sets the
 * window). A remember-me cookie never counts.
 */
final readonly class FreshAuthentication
{
    public function __construct(private AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    public function isFresh(): bool
    {
        return $this->authorizationChecker->isGranted('IS_AUTHENTICATED_VERY_RECENTLY');
    }

    /**
     * @throws ApiProblemException
     */
    public function require(): void
    {
        if (!$this->isFresh()) {
            throw new ApiProblemException(Response::HTTP_FORBIDDEN, 'reauth_required');
        }
    }
}

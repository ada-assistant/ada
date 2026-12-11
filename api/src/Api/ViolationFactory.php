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

namespace App\Api;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the same 422 as `#[MapRequestPayload]` for a rule only the controller can check
 * (uniqueness, current password, configured locales).
 */
final readonly class ViolationFactory
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @param array<string, string|int> $parameters
     */
    public function unprocessable(string $propertyPath, string $messageKey, mixed $value = null, array $parameters = [], string $domain = 'validators'): HttpException
    {
        $message = $this->translator->trans($messageKey, $parameters, $domain);
        $violations = new ConstraintViolationList([
            new ConstraintViolation($message, $messageKey, $parameters, $value, $propertyPath, $value),
        ]);

        return $this->fromList($value, $violations);
    }

    /**
     * Runs a remote check (feed fetch, MCP handshake) and turns its failure into a 422
     * carrying the reason; the caller flushes only after it returned, so a rejected value is never saved.
     */
    public function probe(callable $check, string $propertyPath, string $messageKey): void
    {
        try {
            $check();
        } catch (\Throwable $e) {
            throw $this->unprocessable($propertyPath, $messageKey, null, ['reason' => $e->getMessage()], 'messages');
        }
    }

    public function fromList(mixed $value, ConstraintViolationListInterface $violations): HttpException
    {
        $message = $violations->count() > 0 ? (string) $violations->get(0)->getMessage() : '';

        return HttpException::fromStatusCode(422, $message, new ValidationFailedException($value, $violations));
    }
}

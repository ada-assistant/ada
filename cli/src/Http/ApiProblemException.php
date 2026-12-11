<?php

declare(strict_types=1);

namespace Ada\Cli\Http;

/** A 4xx/5xx the server described as application/problem+json: `code` is the stable, machine-readable part. */
final class ApiProblemException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        string $detail,
    ) {
        parent::__construct('' !== $detail ? $detail : \sprintf('Ada server returned HTTP %d (%s).', $status, $problemCode));
    }
}

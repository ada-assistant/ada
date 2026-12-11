<?php

declare(strict_types=1);

namespace Ada\Cli\Http;

/** 401 — the device token is missing, revoked, or past its 90-day sliding expiration. */
final class SessionRevokedException extends \RuntimeException
{
}

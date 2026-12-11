<?php

declare(strict_types=1);

namespace Ada\Cli\Http;

/** 426, or an X-Ada-Cli-Min-Version header above the running CLI's own version. */
final class UpgradeRequiredException extends \RuntimeException
{
}

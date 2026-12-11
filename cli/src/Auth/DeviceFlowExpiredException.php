<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

/** The 10-minute RFC 8628 window elapsed before the code was approved. */
final class DeviceFlowExpiredException extends DeviceFlowException
{
}

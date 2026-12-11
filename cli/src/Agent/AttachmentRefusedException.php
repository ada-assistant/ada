<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

/**
 * A file that must not leave this machine, or that the server would refuse: the message is meant for the user.
 */
final class AttachmentRefusedException extends \RuntimeException
{
}

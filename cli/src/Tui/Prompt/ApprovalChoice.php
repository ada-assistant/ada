<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

enum ApprovalChoice: string
{
    case Once = 'once';
    case Session = 'session';
    case Always = 'always';
    case Deny = 'deny';

    public function isApproved(): bool
    {
        return self::Deny !== $this;
    }
}

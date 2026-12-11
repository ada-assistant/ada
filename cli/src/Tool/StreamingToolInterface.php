<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * A tool whose call takes long enough to be worth showing while it runs: it reports the last lines
 * it printed to `$onOutput` as they come, and `call()` stays the same thing without a listener.
 */
interface StreamingToolInterface extends LocalToolInterface
{
    /**
     * @param array<string, mixed>         $arguments
     * @param \Closure(list<string>): void $onOutput
     */
    public function callStreaming(array $arguments, \Closure $onOutput): string;
}

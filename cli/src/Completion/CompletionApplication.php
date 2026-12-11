<?php

declare(strict_types=1);

namespace Ada\Cli\Completion;

use Ada\Cli\Command\AdaCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;

/**
 * What answers the `ada _complete …` a completion script runs on every Tab. `ada` is a single-command
 * application, where Symfony's own `_complete` is out of reach (the first word is the prompt), so
 * this second application holds it and completes every line as the one command — whatever its first
 * word is. Nothing here opens a connection, reads the token or writes a file.
 */
final class CompletionApplication extends Application
{
    public function __construct(private readonly AdaCommand $command)
    {
        parent::__construct('ada');

        $this->addCommand($command);
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        // the application's definition reads the first word as a command name: here it is the prompt
        $this->command->mergeApplicationDefinition(false);
        $input->bind($this->command->getDefinition());

        if (CompletionInput::TYPE_OPTION_NAME === $input->getCompletionType()) {
            $suggestions->suggestOptions($this->command->getDefinition()->getOptions());

            return;
        }

        $this->command->complete($input, $suggestions);
    }
}

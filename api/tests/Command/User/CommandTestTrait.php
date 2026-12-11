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

namespace App\Tests\Command\User;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

trait CommandTestTrait
{
    private BufferedOutput $output;

    /**
     * @param list<string> $answers lines typed at an interactive prompt, if any
     */
    private function io(array $answers = []): SymfonyStyle
    {
        $input = new ArrayInput([]);
        $input->setInteractive([] !== $answers);
        if ([] !== $answers) {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, implode("\n", $answers)."\n");
            rewind($stream);
            $input->setStream($stream);
        }

        $this->output = new BufferedOutput();

        return new SymfonyStyle($input, $this->output);
    }

    private function printed(): string
    {
        return $this->output->fetch();
    }
}

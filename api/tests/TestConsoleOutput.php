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

namespace App\Tests;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A test-only ConsoleOutput that records output in memory and supports sections.
 * Needed because CommandTester provides StreamOutput which does not implement ConsoleOutputInterface.
 */
final class TestConsoleOutput extends BufferedOutput implements ConsoleOutputInterface
{
    /** @var ConsoleSectionOutput[] */
    private array $sections = [];

    private BufferedOutput $errorOutput;

    public function __construct()
    {
        parent::__construct();
        $this->errorOutput = new BufferedOutput();
    }

    public function section(): ConsoleSectionOutput
    {
        /** @var resource $stream */
        $stream = fopen('php://memory', 'rw+');

        return new ConsoleSectionOutput(
            $stream,
            $this->sections,
            $this->getVerbosity(),
            $this->isDecorated(),
            new OutputFormatter(),
        );
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->errorOutput;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        $this->errorOutput = $error instanceof BufferedOutput ? $error : $this->errorOutput;
    }
}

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

namespace App\Command;

use App\Http\AppUrl;
use App\Security\SetupWindow;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Run by the container's entrypoint: the address it prints is how the first administrator is
 * created from the browser. It writes to the output and nowhere else, never to the logger.
 */
#[AsCommand(name: 'ada:setup:token', description: 'Print the address that creates the first administrator, when the instance has no account')]
final readonly class SetupTokenCommand
{
    public function __construct(
        private SetupWindow $window,
        private AppUrl $appUrl,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->window->isOpen()) {
            $io->writeln('This instance already has an account: nothing to set up.');

            return Command::SUCCESS;
        }

        // the token is the fragment: a browser never sends it to a server, so no access log sees it
        $url = $this->appUrl->absolute('/setup').'#token='.$this->window->issueToken();

        $io->writeln([
            '',
            'Ada has no account yet. Create the first administrator at this address (valid 24 hours):',
            '',
            '    '.$url,
            '',
        ]);

        return Command::SUCCESS;
    }
}

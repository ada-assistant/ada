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

use App\Audit\AuditLogger;
use App\Audit\AuditTarget;
use App\Config\AdaConfig;
use App\Config\ConfigConflictException;
use App\Config\ConfigReport;
use App\Config\InstanceConfigStore;
use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The way from 0.5 to 0.6: the config.json the instance ran on becomes its first configuration.
 * Removed in 0.7, an instance is configured in the administration from then on.
 */
#[AsCommand(name: 'ada:config:import', description: 'Import the config.json of Ada 0.5 as the first configuration of the instance (read on the standard input)')]
final readonly class ConfigImportCommand
{
    private const string USAGE = 'docker compose exec -T php php bin/console ada:config:import < config.json';

    public function __construct(
        private InstanceConfigStore $store,
        private ConfigReport $report,
        private AuditLogger $audit,
    ) {
    }

    public function __invoke(SymfonyStyle $io, InputInterface $input): int
    {
        if ($this->store->revision() > 0) {
            return $this->alreadyConfigured($io);
        }

        $stream = ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? \STDIN;
        $json = stream_isatty($stream) ? '' : trim((string) stream_get_contents($stream));
        if ('' === $json) {
            $io->error(['Nothing to import: give the file on the standard input.', self::USAGE]);

            return Command::FAILURE;
        }

        try {
            $document = AdaConfig::fromJson($json)->toArray();
            if ([] === $document) {
                $io->error('Nothing to import: the file holds no configuration.');

                return Command::FAILURE;
            }

            $this->store->save($document, 0);
        } catch (ConfigConflictException) {
            return $this->alreadyConfigured($io);
        } catch (\RuntimeException $e) {
            // AdaConfig's own message: it names the key and never quotes a secret
            $io->error([$e->getMessage(), 'Nothing was imported. Fix the file and run the command again.']);

            return Command::FAILURE;
        }

        $sections = implode(', ', array_keys($document));
        $this->audit->record(AuditAction::ADMIN_CONFIG_CHANGED, target: new AuditTarget('config', label: 'import'), context: [
            'sections' => $sections,
            'revision' => $this->store->revision(),
        ], origin: AuditOrigin::CONSOLE);

        $io->success(\sprintf('The configuration was imported (%s).', $sections));
        foreach ($this->report->build()['warnings'] as $warning) {
            $io->warning($warning);
        }
        $io->note([
            'Check what the instance runs on with "ada:config:show".',
            'config.json is no longer read and holds your keys in clear: delete it.',
        ]);

        return Command::SUCCESS;
    }

    private function alreadyConfigured(SymfonyStyle $io): int
    {
        $io->error('This instance is already configured: nothing was imported. Its configuration is edited in Administration.');

        return Command::FAILURE;
    }
}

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

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:generate-vapid-keys',
    description: 'Generate a VAPID EC P-256 key pair for Web Push notifications.',
)]
final class GenerateVapidKeysCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => \OPENSSL_KEYTYPE_EC,
        ]);

        if (false === $key) {
            $io->error('Failed to generate EC P-256 key pair. Make sure the openssl extension is enabled.');

            return Command::FAILURE;
        }

        $details = openssl_pkey_get_details($key);

        if (false === $details || !isset($details['ec']['x'], $details['ec']['y'], $details['ec']['d'])) {
            $io->error('Failed to extract key details from the generated key pair.');

            return Command::FAILURE;
        }

        // ec coordinates may be shorter than 32 bytes when leading bytes are 0x00
        $x = str_pad($details['ec']['x'], 32, "\x00", \STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", \STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\x00", \STR_PAD_LEFT);

        $publicKeyBin = "\x04".$x.$y;
        $privateKeyBin = $d;

        $publicKey = $this->base64UrlEncode($publicKeyBin);
        $privateKey = $this->base64UrlEncode($privateKeyBin);

        $io->success('VAPID key pair generated. Copy the lines below into your .env.local file:');
        $io->writeln([
            "VAPID_PUBLIC_KEY={$publicKey}",
            "VAPID_PRIVATE_KEY={$privateKey}",
        ]);

        return Command::SUCCESS;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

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

namespace App\Tests\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One catalogue, two consumers: keys only the SPA reads (pwa.*, form.user.password.mismatch) are legitimate here,
 * so there is deliberately no check for keys the API never asks for.
 */
final class CatalogueParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function catalogues(): iterable
    {
        $root = \dirname(__DIR__, 3);
        $dirs = ['translations' => $root.'/translations'];

        foreach ($dirs as $label => $dir) {
            foreach (['messages+intl-icu', 'validators'] as $domain) {
                $files = glob(\sprintf('%s/%s.*.xlf', $dir, $domain)) ?: [];
                if ([] !== $files) {
                    yield $label.' '.$domain => [$dir.'/'.$domain, $files];
                }
            }
        }
    }

    /**
     * @param list<string> $files
     */
    #[DataProvider('catalogues')]
    public function testEveryLocaleDeclaresTheKeysOfTheEnglishCatalogue(string $prefix, array $files): void
    {
        $english = self::messages($prefix.'.en.xlf');
        self::assertNotSame([], $english);

        foreach ($files as $file) {
            $locale = basename($file, '.xlf');
            $messages = self::messages($file);

            self::assertSame([], array_keys(array_diff_key($english, $messages)), $locale.' lacks keys');
            self::assertSame([], array_keys(array_diff_key($messages, $english)), $locale.' has keys unknown to English');
        }
    }

    /**
     * @param list<string> $files
     */
    #[DataProvider('catalogues')]
    public function testEveryLocaleKeepsTheIcuArgumentsOfTheEnglishMessage(string $prefix, array $files): void
    {
        $english = self::messages($prefix.'.en.xlf');

        foreach ($files as $file) {
            foreach (self::messages($file) as $key => $message) {
                if (!isset($english[$key])) {
                    continue;
                }
                self::assertSame(self::arguments($english[$key]), self::arguments($message), basename($file).' '.$key);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function messages(string $file): array
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->load($file), $file);

        $messages = [];
        foreach ($dom->getElementsByTagName('trans-unit') as $unit) {
            $target = $unit->getElementsByTagName('target')->item(0);
            if (null !== $target) {
                $messages[$unit->getAttribute('id')] = $target->textContent;
            }
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private static function arguments(string $message): array
    {
        $names = array_values(array_unique(self::scan($message)));
        sort($names);

        return $names;
    }

    /**
     * Collects argument names, descending into plural/select branches (whose `{…}` bodies are
     * messages, not arguments).
     *
     * @return list<string>
     */
    private static function scan(string $message): array
    {
        $names = [];
        for ($i = 0, $length = \strlen($message); $i < $length; ++$i) {
            if ('{' !== $message[$i]) {
                continue;
            }
            $end = self::closingBrace($message, $i);
            $parts = preg_split('/\s*,\s*/', substr($message, $i + 1, $end - $i - 1), 3) ?: [];
            $names[] = trim($parts[0]);
            if (isset($parts[2]) && \in_array(trim($parts[1]), ['plural', 'select', 'selectordinal'], true)) {
                for ($j = 0, $rest = \strlen($parts[2]); $j < $rest; ++$j) {
                    if ('{' === $parts[2][$j]) {
                        $close = self::closingBrace($parts[2], $j);
                        array_push($names, ...self::scan(substr($parts[2], $j + 1, $close - $j - 1)));
                        $j = $close;
                    }
                }
            }
            $i = $end;
        }

        return $names;
    }

    private static function closingBrace(string $message, int $open): int
    {
        for ($depth = 0, $i = $open, $length = \strlen($message); $i < $length; ++$i) {
            $depth += match ($message[$i]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            if (0 === $depth) {
                return $i;
            }
        }

        self::fail('unbalanced braces in: '.$message);
    }
}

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

namespace App\Tests\Audit;

use App\Enum\AuditAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

final class AuditArchitectureTest extends TestCase
{
    public function testEveryActionIsEmittedSomewhere(): void
    {
        $source = '';
        foreach ((new Finder())->files()->in(__DIR__.'/../../src')->name('*.php')->notName('AuditAction.php') as $file) {
            $source .= $file->getContents();
        }

        foreach (AuditAction::cases() as $action) {
            self::assertMatchesRegularExpression('/AuditAction::'.$action->name.'\b/', $source, $action->value.' is emitted nowhere');
        }
    }

    public function testEveryActionAndContextKeyHasALabelInBothCatalogues(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $catalogue = (string) file_get_contents(__DIR__.'/../../../translations/messages+intl-icu.'.$locale.'.xlf');
            foreach (AuditAction::cases() as $action) {
                self::assertStringContainsString('id="'.$action->translationKey().'"', $catalogue, $locale);
                foreach ($action->contextKeys() as $key) {
                    self::assertStringContainsString('id="audit.context.'.$key.'"', $catalogue, $locale);
                }
            }
        }
    }
}

<?php

$fileHeaderComment = <<<'EOF'
    This file is part of the Ada application.

    (c) Loïc Sapone <loic@sapone.fr>

    For the full copyright and license information, please view the LICENSE
    file that was distributed with this source code.
    EOF;

$finder = new PhpCsFixer\Finder()
    ->in([
        'src',
        'tests',
    ])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        'header_comment' => ['header' => $fileHeaderComment],
    ])
    ->setUnsupportedPhpVersionAllowed(true)
    ->setFinder($finder)
;

<?php

// No header_comment rule: unlike src/, the cli/ files carry no license header (see existing
// Command/LoginCommand.php etc. — this is a deliberate, already-established convention here).
$finder = new PhpCsFixer\Finder()
    ->in(['src', 'tests'])
;

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
    ])
    ->setUnsupportedPhpVersionAllowed(true)
    ->setFinder($finder)
;

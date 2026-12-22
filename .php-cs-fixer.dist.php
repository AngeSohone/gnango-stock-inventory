<?php

$finder = (new PhpCsFixer\Finder())->in([__DIR__ . '/libs', __DIR__ . '/services', __DIR__ . '/tests'])->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules(['@PER-CS' => true, '@Symfony' => true, 'declare_strict_types' => true, 'yoda_style' => false, 'phpdoc_summary' => false])
    ->setRiskyAllowed(true)
    ->setFinder($finder);

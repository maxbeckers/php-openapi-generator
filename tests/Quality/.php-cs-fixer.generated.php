<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()->files()->name('*.php');
$generatedDirectory = __DIR__ . '/../../var/generated-quality';
if (is_dir($generatedDirectory)) {
    $finder->in($generatedDirectory);
}

$config = new PhpCsFixer\Config();
$config->setUsingCache(false);
$config->setRiskyAllowed(true);
$config->setRules(array_merge([
    '@PER-CS2.0' => true,
    'blank_line_before_statement' => ['statements' => ['return', 'throw']],
    'declare_strict_types' => true,
    'no_extra_blank_lines' => true,
    'no_trailing_whitespace' => true,
    'no_unused_imports' => true,
    'nullable_type_declaration_for_default_null_value' => true,
    'ordered_imports' => ['imports_order' => ['class', 'function', 'const']],
    'phpdoc_align' => true,
    'phpdoc_order' => true,
    'single_quote' => true,
    'strict_comparison' => true,
    'trailing_comma_in_multiline' => ['elements' => ['arrays', 'arguments', 'parameters']],
], require __DIR__ . '/../../.php-cs-fixer.class-style.php'));
$config->setFinder($finder);

return $config;

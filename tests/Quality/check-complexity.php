<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity\ComplexityBudget;
use MaxBeckers\OpenApiGenerator\Tests\Quality\Complexity\ComplexityScanner;

require_once __DIR__ . '/../../vendor/autoload.php';

const SOURCE_DIRECTORY = __DIR__ . '/../../src';
const ALLOW_LIST_FILE = __DIR__ . '/complexity-allow-list.json';

$metrics = (new ComplexityScanner())->scanDirectory(SOURCE_DIRECTORY);

if (in_array('--update-allow-list', $argv, true)) {
    $allowList = (new ComplexityBudget([]))->allowListFor($metrics);
    file_put_contents(ALLOW_LIST_FILE, json_encode($allowList, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    fwrite(STDOUT, sprintf("Allow-list updated with %d entries.\n", count($allowList)));
    exit(0);
}

$allowList = is_file(ALLOW_LIST_FILE) ? json_decode((string) file_get_contents(ALLOW_LIST_FILE), true, flags: JSON_THROW_ON_ERROR) : [];
$budget = new ComplexityBudget($allowList);

foreach ($budget->staleAllowListEntries($metrics) as $entry) {
    fwrite(STDOUT, 'Improved, tighten allow-list: ' . $entry . "\n");
}

$violations = $budget->violations($metrics);
foreach ($violations as $violation) {
    fwrite(STDERR, 'Complexity limit exceeded: ' . $violation . "\n");
}

if ($violations !== []) {
    exit(1);
}

fwrite(STDOUT, sprintf("Complexity OK (%d allow-listed offenders).\n", count($allowList)));

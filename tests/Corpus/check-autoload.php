<?php

declare(strict_types=1);

if ($argc !== 5) {
    throw new RuntimeException('Expected project root, output directory, and namespace mappings.');
}

[$script, $projectRoot, $outputDirectory, $mappingJson, $context] = $argv;
$mappings = json_decode($mappingJson, true, 512, JSON_THROW_ON_ERROR);
if (!is_array($mappings) || $mappings === []) {
    throw new RuntimeException('No generated namespace mappings provided for ' . $context);
}

require $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

uksort($mappings, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
spl_autoload_register(static function (string $class) use ($mappings): void {
    foreach ($mappings as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $file = $directory . DIRECTORY_SEPARATOR
            . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }

        return;
    }
}, true, true);

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($outputDirectory, FilesystemIterator::SKIP_DOTS),
);
$count = 0;
$active = new class () {
    public ?string $class = null;
    public ?string $path = null;
};
register_shutdown_function(static function () use ($active, $context): void {
    $error = error_get_last();
    if ($active->class !== null && $error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "{$context}: fatal error autoloading {$active->class} from {$active->path}: {$error['message']}\n");
    }
});
foreach ($files as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    $class = null;
    foreach ($mappings as $prefix => $directory) {
        $directoryPrefix = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR;
        if (str_starts_with($path, $directoryPrefix)) {
            $relative = substr($path, strlen($directoryPrefix), -4);
            $class = $prefix . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
            break;
        }
    }
    if ($class === null) {
        throw new RuntimeException("{$context}: generated PHP file is outside the configured namespace mappings: {$path}");
    }
    $active->class = $class;
    $active->path = $path;
    try {
        $loaded = class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
        $reflection = $loaded ? new ReflectionClass($class) : null;
        $actualFile = $reflection?->getFileName();
        if ($reflection === null || $reflection->getName() !== $class || $actualFile === false
            || realpath($actualFile) !== realpath($path)
        ) {
            throw new RuntimeException('Expected declaration was not loaded from its generated file.');
        }
    } catch (Throwable $exception) {
        throw new RuntimeException("{$context}: failed to autoload {$class} from {$path}: {$exception->getMessage()}", 0, $exception);
    }
    $active->class = null;
    $active->path = null;
    $count++;
}
if ($count === 0) {
    throw new RuntimeException($context . ': no generated PHP declarations found.');
}
fwrite(STDOUT, "Autoloaded {$count} generated declaration(s).\n");

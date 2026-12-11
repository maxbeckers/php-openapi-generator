<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\FileWriter;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Writes generated files and records their ownership.
 */
class FileWriter
{
    public const MANIFEST = '.openapi-generator-files.json';

    /**
     * @param array<string, string> $files Map of relative file path to content
     */
    public function writeAll(string $outputDir, array $files, bool $adopt = false): void
    {
        $owned = $this->readManifest($outputDir);
        $normalized = [];
        $keys = [];
        $ownedKeys = [];
        foreach (array_keys($owned) as $ownedPath) {
            $ownedKeys[strtolower($ownedPath)] = $ownedPath;
        }
        foreach ($files as $path => $content) {
            $path = $this->normalizePath($path);
            $key = strtolower($path);
            if (isset($keys[$key])) {
                throw new InvalidArgumentException('Duplicate generated file path: ' . $path);
            }
            $keys[$key] = true;
            if (isset($ownedKeys[$key]) && $ownedKeys[$key] !== $path) {
                throw new RuntimeException('Generated path conflicts with differently cased owned path: ' . $path);
            }
            $absolute = $this->safePath($outputDir, $path);
            if (file_exists($absolute)) {
                if (!is_file($absolute)) {
                    throw new RuntimeException('Generated path is not a file: ' . $absolute);
                }
                $this->rejectHardLinks($absolute);
                if (!isset($owned[$path]) && !$adopt) {
                    throw new RuntimeException('Refusing to overwrite unowned file: ' . $absolute . ' (use --adopt to adopt generated paths)');
                }
                if (isset($owned[$path]) && hash_file('sha256', $absolute) !== $owned[$path]) {
                    throw new RuntimeException('Refusing to overwrite modified generated file: ' . $absolute);
                }
            }
            $normalized[$path] = $content;
        }

        foreach ($normalized as $path => $content) {
            $this->write($this->safePath($outputDir, $path), $content);
            $owned[$path] = hash('sha256', $content);
        }
        if ($normalized !== []) {
            $this->writeManifest($outputDir, $owned);
        }
    }

    /**
     * Compare generated paths without modifying the filesystem.
     *
     * @param array<string, string> $files
     *
     * @return list<string>
     */
    public function check(string $outputDir, array $files): array
    {
        $owned = $this->readManifest($outputDir);
        $expected = [];
        $differences = [];
        $keys = [];
        foreach ($files as $path => $content) {
            $path = $this->normalizePath($path);
            $key = strtolower($path);
            if (isset($keys[$key])) {
                throw new InvalidArgumentException('Duplicate generated file path: ' . $path);
            }
            $keys[$key] = true;
            $expected[$path] = true;
            $absolute = $this->safePath($outputDir, $path);
            if (!file_exists($absolute)) {
                $differences[] = 'Missing: ' . $path;
            } elseif (!is_file($absolute)) {
                $differences[] = 'Not a file: ' . $path;
            } elseif (!isset($owned[$path])) {
                $differences[] = 'Unowned: ' . $path;
            } else {
                $actual = @file_get_contents($absolute);
                if ($actual === false) {
                    throw new RuntimeException('Unable to read generated file: ' . $absolute);
                }
                if ($this->withoutGenerationTimestamp($actual) !== $this->withoutGenerationTimestamp($content)) {
                    $differences[] = 'Changed: ' . $path;
                }
                if (hash('sha256', $actual) !== $owned[$path]) {
                    $differences[] = 'Modified since generation: ' . $path;
                }
            }
        }
        foreach ($owned as $path => $_hash) {
            if (!isset($expected[$path])) {
                $this->safePath($outputDir, $path);
                $differences[] = 'Stale owned path: ' . $path;
            }
        }
        sort($differences);

        return $differences;
    }

    public function write(string $absolutePath, string $content): void
    {
        $dir = dirname($absolutePath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create directory: %s', $dir));
        }
        if (@file_put_contents($absolutePath, $content) === false) {
            throw new RuntimeException(sprintf('Unable to write file: %s', $absolutePath));
        }
    }

    /**
     * Remove unmodified files recorded in the ownership manifest.
     */
    public function clean(string $directory): void
    {
        $owned = $this->readManifest($directory);
        foreach ($owned as $path => $hash) {
            $absolute = $this->safePath($directory, $path);
            if (is_file($absolute)) {
                $this->rejectHardLinks($absolute);
            }
            if (file_exists($absolute) && (!is_file($absolute) || hash_file('sha256', $absolute) !== $hash)) {
                throw new RuntimeException('Refusing to remove modified generated file: ' . $absolute);
            }
        }
        foreach ($owned as $path => $_hash) {
            $absolute = $this->safePath($directory, $path);
            if (file_exists($absolute) && !@unlink($absolute)) {
                throw new RuntimeException('Unable to remove file: ' . $absolute);
            }
        }
        $manifest = $this->safePath($directory, self::MANIFEST, true);
        if (file_exists($manifest) && !@unlink($manifest)) {
            throw new RuntimeException('Unable to remove ownership manifest: ' . $manifest);
        }
    }

    private function withoutGenerationTimestamp(string $content): string
    {
        return preg_replace(
            '/^(\\s*\\* @generated by maxbeckers\\/php-openapi-generator(?: [^(\r\n]+)? )\\([0-9T:+-]+\\)$/m',
            '$1(<timestamp>)',
            $content,
        ) ?? $content;
    }

    /** @return array<string, string> */
    private function readManifest(string $directory): array
    {
        $path = $this->safePath($directory, self::MANIFEST, true);
        if (!file_exists($path)) {
            return [];
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Unable to read ownership manifest: ' . $path);
        }
        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid ownership manifest: ' . $path, 0, $e);
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !isset($data['files']) || !is_array($data['files'])) {
            throw new RuntimeException('Invalid ownership manifest: ' . $path);
        }
        $owned = [];
        $keys = [];
        foreach ($data['files'] as $name => $hash) {
            if (!is_string($name) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1 || $this->normalizePath($name) !== $name) {
                throw new RuntimeException('Invalid ownership manifest entry: ' . $path);
            }
            if (isset($keys[strtolower($name)])) {
                throw new RuntimeException('Duplicate ownership manifest entry: ' . $name);
            }
            $keys[strtolower($name)] = true;
            $owned[$name] = $hash;
        }

        return $owned;
    }

    /** @param array<string, string> $owned */
    private function writeManifest(string $directory, array $owned): void
    {
        ksort($owned);
        $content = json_encode(['version' => 1, 'files' => (object) $owned], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $path = $this->safePath($directory, self::MANIFEST, true);
        $temporary = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '.openapi-manifest-' . bin2hex(random_bytes(16));
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Unable to create temporary ownership manifest in: ' . $directory);
        }
        fclose($handle);
        try {
            $this->write($temporary, $content);
            if (!@rename($temporary, $path)) {
                throw new RuntimeException('Unable to replace ownership manifest: ' . $path);
            }
        } catch (Throwable $e) {
            if (file_exists($temporary) && !@unlink($temporary)) {
                throw new RuntimeException('Unable to remove temporary ownership manifest: ' . $temporary, 0, $e);
            }
            throw $e;
        }
    }

    private function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $parts = explode('/', $path);
        if ($path === '' || $path[0] === '/' || str_contains($path, ':')
            || in_array('..', $parts, true) || in_array('.', $parts, true) || in_array('', $parts, true)
            || preg_match('/[\\x00-\\x1f<>:"|?*]/', $path) === 1
            || strcasecmp($parts[0], self::MANIFEST) === 0) {
            throw new InvalidArgumentException('Generated file path must stay within the output directory and not name the ownership manifest: ' . $path);
        }
        foreach ($parts as $part) {
            if (str_ends_with($part, '.') || str_ends_with($part, ' ')
                || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\\.|$)/i', $part) === 1) {
                throw new InvalidArgumentException('Invalid generated file path: ' . $path);
            }
        }

        return $path;
    }

    private function rejectHardLinks(string $path): void
    {
        $stat = @stat($path);
        if ($stat === false) {
            throw new RuntimeException('Unable to inspect generated file: ' . $path);
        }
        if ($stat['nlink'] > 1) {
            throw new RuntimeException('Hard-linked generated files are not allowed: ' . $path);
        }
    }

    private function safePath(string $directory, string $relative, bool $manifest = false): string
    {
        if (!$manifest) {
            $relative = $this->normalizePath($relative);
        }
        $root = rtrim($directory, '/\\');
        if ($root === '' || preg_match('/^[a-zA-Z]:$/', $root) === 1) {
            throw new InvalidArgumentException('Output directory must not be empty or a filesystem root');
        }
        $current = $root;
        if (is_link($current)) {
            throw new RuntimeException('Symlinks are not allowed in generated paths: ' . $current);
        }
        $parts = explode('/', $relative);
        foreach ($parts as $index => $part) {
            $current .= DIRECTORY_SEPARATOR . $part;
            if (is_link($current)) {
                throw new RuntimeException('Symlinks are not allowed in generated paths: ' . $current);
            }
            if ($index < count($parts) - 1 && file_exists($current) && !is_dir($current)) {
                throw new RuntimeException('Generated path parent is not a directory: ' . $current);
            }
        }

        return $current;
    }
}

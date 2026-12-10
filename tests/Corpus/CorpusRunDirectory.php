<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Corpus;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class CorpusRunDirectory
{
    private ?string $directory = null;
    /** @var array<string, int>|null */
    private ?array $identity = null;

    public function __construct(private readonly string $runsDirectory, private readonly bool $retain)
    {
    }

    public function newCasePath(string $label): string
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $label)) {
            throw new InvalidArgumentException('Invalid corpus run label: ' . $label);
        }
        if ($this->directory === null) {
            CorpusSupport::makeDirectory($this->runsDirectory);
            $parent = realpath($this->runsDirectory);
            if ($parent === false) {
                throw new RuntimeException('Unable to resolve corpus runs directory: ' . $this->runsDirectory);
            }
            $directory = $parent . DIRECTORY_SEPARATOR . 'run-' . bin2hex(random_bytes(12));
            if (!mkdir($directory, 0700)) {
                throw new RuntimeException('Unable to create exclusive corpus run directory: ' . $directory);
            }
            $identity = lstat($directory);
            if ($identity === false) {
                throw new RuntimeException('Unable to inspect created corpus run directory: ' . $directory);
            }
            $this->directory = $directory;
            $this->identity = ['dev' => $identity['dev'], 'ino' => $identity['ino']];
            if ($this->retain) {
                fwrite(STDOUT, "Retained corpus output: {$directory}\n");
            }
        }

        return $this->directory . DIRECTORY_SEPARATOR . $label . '-' . bin2hex(random_bytes(6));
    }

    public function cleanup(): void
    {
        if ($this->directory === null || $this->retain) {
            return;
        }
        clearstatcache(true, $this->directory);
        $identity = lstat($this->directory);
        if ($identity === false || is_link($this->directory) || !is_dir($this->directory)
            || $identity['dev'] !== $this->identity['dev'] || $identity['ino'] !== $this->identity['ino']
        ) {
            throw new RuntimeException('Refusing to clean a missing or replaced corpus run directory: ' . $this->directory);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                if (!unlink($path)) {
                    throw new RuntimeException('Unable to remove corpus run file: ' . $path);
                }
            } elseif (!rmdir($path)) {
                throw new RuntimeException('Unable to remove corpus run directory: ' . $path);
            }
        }
        if (!rmdir($this->directory)) {
            throw new RuntimeException('Unable to remove corpus run directory: ' . $this->directory);
        }
        $this->directory = null;
        $this->identity = null;
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class SourceLocationRegistry
{
    /** @var array<string, array{string, string}> */
    private array $sources = [];

    /** @var array<string, string> Virtual path => bundled source name */
    private array $bundledNames = [];

    private string $rootPath = '';

    public function reset(string $rootPath): void
    {
        $this->sources = [];
        $this->bundledNames = [];
        $this->rootPath = $rootPath;
        $this->record('', $rootPath, '');
    }

    public function registerBundleDocument(string $virtualPath, string $sourceName): void
    {
        $this->bundledNames[$virtualPath] = $sourceName;
    }

    public function record(string $outputPointer, string $document, string $originalPointer): void
    {
        $this->sources[$outputPointer] = [$document, $originalPointer];
    }

    public function moveSubtree(string $sourcePointer, string $targetPointer): void
    {
        $movedSources = [];
        foreach ($this->sources as $pointer => $source) {
            if ($pointer === $sourcePointer || str_starts_with($pointer, $sourcePointer . '/')) {
                $movedSources[$targetPointer . substr($pointer, strlen($sourcePointer))] = $source;
                unset($this->sources[$pointer]);
            }
        }

        $this->sources = array_replace($this->sources, $movedSources);
    }

    /** @return array{?string, string} */
    public function locate(string $pointer): array
    {
        $prefix = $pointer;
        while (true) {
            if (isset($this->sources[$prefix])) {
                [$document, $original] = $this->sources[$prefix];

                if (isset($this->bundledNames[$document])) {
                    $original = '/x-openapi-generator-bundle/documents/'
                        . JsonPointer::encodeToken($this->bundledNames[$document]) . $original;
                    $document = $this->rootPath;
                }

                return [$document, $original . substr($pointer, strlen($prefix))];
            }
            if ($prefix === '') {
                return [null, $pointer];
            }
            $prefix = substr($prefix, 0, (int) strrpos($prefix, '/'));
        }
    }
}

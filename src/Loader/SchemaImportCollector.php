<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use Closure;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiTools\Document\ReferenceContext;

final readonly class SchemaImportCollector
{
    /**
     * @param Closure(string, string, list<string>): array{string, string} $splitReference
     * @param Closure(string, ?string): string $canonicalPath
     * @param Closure(string): array<string, mixed> $loadDocument
     * @param Closure(list<string>): string $referenceContext
     * @param Closure(string, string): string $discriminatorReference
     */
    public function __construct(
        private Closure $splitReference,
        private Closure $canonicalPath,
        private Closure $loadDocument,
        private Closure $referenceContext,
        private Closure $discriminatorReference,
    ) {
    }

    /**
     * @param array<string, mixed> $rootDocument
     * @param array<string, string> $bundledNames
     *
     * @return array{
     *     componentSources: array<string, string>,
     *     schemaTargets: array<string, string>,
     *     bundledSchemaAliases: array<string, string>
     * }
     */
    public function collect(
        array $rootDocument,
        string $rootPath,
        string $rootDirectory,
        array $bundledNames,
        bool $isBundle,
        bool $collectDiagnostics,
    ): array {
        $componentSources = [];
        $schemaTargets = [];
        $bundledSchemaAliases = [];
        $components = $rootDocument[OpenApi::COMPONENTS] ?? [];
        if (is_array($components)) {
            $this->registerRootComponentSources(
                $components,
                $rootPath,
                $rootDirectory,
                $bundledNames,
                $isBundle,
                $collectDiagnostics,
                $componentSources,
                $schemaTargets,
                $bundledSchemaAliases,
            );
        }

        $targets = [];
        $visited = [];
        $this->collectSchemaImports(
            $rootDocument,
            $rootPath,
            [],
            $rootPath,
            $collectDiagnostics,
            $targets,
            $visited,
        );
        $reserved = array_map('strval', array_keys($rootDocument[OpenApi::COMPONENTS][OpenApi::SCHEMAS] ?? []));
        $allocator = new SchemaImportNameAllocator($rootDirectory, $bundledNames);
        $schemaTargets = array_replace(
            $schemaTargets,
            $allocator->allocate($targets, $schemaTargets, $reserved),
        );

        return [
            'componentSources' => $componentSources,
            'schemaTargets' => $schemaTargets,
            'bundledSchemaAliases' => $bundledSchemaAliases,
        ];
    }

    /**
     * Reserve root component names before resolving nested references.
     *
     * @param array<string, mixed> $components
     * @param array<string, string> $bundledNames
     * @param array<string, string> $componentSources
     * @param array<string, string> $schemaTargets
     * @param array<string, string> $bundledSchemaAliases
     */
    private function registerRootComponentSources(
        array $components,
        string $rootPath,
        string $rootDirectory,
        array $bundledNames,
        bool $isBundle,
        bool $collectDiagnostics,
        array &$componentSources,
        array &$schemaTargets,
        array &$bundledSchemaAliases,
    ): void {
        foreach ($components as $category => $items) {
            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $name => $item) {
                if (!is_array($item) || count($item) !== 1 || !isset($item[OpenApi::REF]) || !is_string($item[OpenApi::REF])) {
                    continue;
                }

                $location = [OpenApi::COMPONENTS, (string) $category, (string) $name];
                try {
                    [$filePart, $fragment] = ($this->splitReference)($item[OpenApi::REF], $rootPath, $location);
                    $targetPath = $filePart !== ''
                        ? ($this->canonicalPath)(rawurldecode($filePart), $rootDirectory)
                        : $rootPath;
                } catch (ReferenceResolutionException $exception) {
                    if (!$collectDiagnostics) {
                        throw $exception;
                    }
                    continue;
                }
                $targetComponent = JsonPointer::componentFromFragment($fragment);

                if ($category === OpenApi::SCHEMAS && $targetComponent === null
                    && (isset($bundledNames[$targetPath]) || ($isBundle && $targetPath === $rootPath && $fragment !== ''))
                ) {
                    $targetId = $targetPath . '#' . $fragment;
                    $existing = $bundledSchemaAliases[$targetId] ?? (string) $name;
                    $bundledSchemaAliases[$targetId] = strcmp($existing, (string) $name) <= 0 ? $existing : (string) $name;
                }

                if ($filePart === '' || $targetComponent === null || $targetComponent[0] !== (string) $category
                    || ($category !== OpenApi::SCHEMAS && $targetComponent[1] !== (string) $name)
                ) {
                    continue;
                }

                $componentSources[(string) $category . '/' . (string) $name] = $targetPath . '#' . $fragment;
                if ($category === OpenApi::SCHEMAS) {
                    $targetId = $targetPath . '#' . $fragment;
                    $existing = $schemaTargets[$targetId] ?? (string) $name;
                    $schemaTargets[$targetId] = strcmp($existing, (string) $name) <= 0 ? $existing : (string) $name;
                }
            }
        }
    }

    /**
     * @param list<string> $location
     * @param array<string, array{string, string}> $targets
     * @param array<string, true> $visited
     */
    private function collectSchemaImports(
        mixed $node,
        string $documentPath,
        array $location,
        string $rootPath,
        bool $collectDiagnostics,
        array &$targets,
        array &$visited,
    ): void {
        if (!is_array($node) || ($this->referenceContext)($location) === 'data') {
            return;
        }
        $context = ($this->referenceContext)($location);
        if (!ReferenceContext::isContainer($context) && isset($node[OpenApi::REF]) && is_string($node[OpenApi::REF])) {
            try {
                [$filePart, $fragment] = ($this->splitReference)($node[OpenApi::REF], $documentPath, $location);
                $path = $filePart === ''
                    ? $documentPath
                    : ($this->canonicalPath)(rawurldecode($filePart), dirname($documentPath));
                $target = JsonPointer::evaluate(($this->loadDocument)($path), $fragment, $path, $node[OpenApi::REF]);
                $targetId = $path . '#' . $fragment;
                $component = JsonPointer::componentFromFragment($fragment);
                if ($path !== $rootPath && $component !== null && $component[0] === OpenApi::SCHEMAS) {
                    $targets[$targetId] = [$path, $component[1]];
                } elseif ($context === OpenApi::SCHEMA && $fragment !== '') {
                    $tokens = explode('/', substr($fragment, 1));
                    $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode((string) end($tokens)));
                    if ($name === '' || ctype_digit($name)) {
                        $name = 'Schema' . ($name !== '' ? $name : pathinfo($path, PATHINFO_FILENAME));
                    }
                    $targets[$targetId] = [$path, $name];
                }
                if (!isset($visited[$targetId]) && ($path !== $rootPath || $component === null)) {
                    $visited[$targetId] = true;
                    $this->collectSchemaImports(
                        $target,
                        $path,
                        $location,
                        $rootPath,
                        $collectDiagnostics,
                        $targets,
                        $visited,
                    );
                }
            } catch (ReferenceResolutionException $exception) {
                if (!$collectDiagnostics) {
                    throw $exception;
                }
            }
        }
        if ($context === OpenApi::SCHEMA && isset($node[OpenApi::DISCRIMINATOR]['mapping']) && is_array($node[OpenApi::DISCRIMINATOR]['mapping'])) {
            foreach ($node[OpenApi::DISCRIMINATOR]['mapping'] as $reference) {
                if (is_string($reference)) {
                    $reference = ($this->discriminatorReference)($reference, $documentPath);
                    $this->collectSchemaImports(
                        [OpenApi::REF => $reference],
                        $documentPath,
                        $location,
                        $rootPath,
                        $collectDiagnostics,
                        $targets,
                        $visited,
                    );
                }
            }
        }
        foreach ($node as $key => $value) {
            $this->collectSchemaImports(
                $value,
                $documentPath,
                [...$location, (string) $key],
                $rootPath,
                $collectDiagnostics,
                $targets,
                $visited,
            );
        }
    }
}

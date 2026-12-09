<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;

final readonly class SchemaImportNameAllocator
{
    /**
     * @param array<string, string> $bundledNames
     */
    public function __construct(
        private string $rootDirectory,
        private array $bundledNames,
    ) {
    }

    /**
     * @param array<string, array{string, string}> $targets
     * @param array<string, string> $existingTargets
     * @param list<string> $reservedNames
     *
     * @return array<string, string> Canonical target => allocated component name
     */
    public function allocate(array $targets, array $existingTargets, array $reservedNames): array
    {
        $candidates = [];
        $alternatives = [];
        $identities = [];
        $naming = new NamingStrategy(new GeneratorConfig());
        foreach ($targets as $targetId => [$path, $name]) {
            if (isset($existingTargets[$targetId])) {
                continue;
            }
            $relative = $this->relativeDocumentPath($path);
            $identity = $relative . substr($targetId, strlen($path));
            $identities[$identity] = $targetId;
            $candidates[$identity] = $name;
            $segments = explode('/', $relative);
            $segments[count($segments) - 1] = pathinfo($relative, PATHINFO_FILENAME);
            $prefix = '';
            foreach (array_reverse($segments) as $segment) {
                if ($segment === '..' || $segment === '') {
                    continue;
                }
                $prefix = $naming->className($segment) . $prefix;
                $alternatives[$identity][] = $prefix . $naming->className($name);
            }
        }

        $names = $naming->makeUniqueNames($candidates, false, $alternatives, [], $reservedNames);
        $allocated = [];
        foreach ($names as $identity => $name) {
            $allocated[$identities[$identity]] = $name;
        }

        return $allocated;
    }

    private function relativeDocumentPath(string $path): string
    {
        if (isset($this->bundledNames[$path])) {
            return $this->bundledNames[$path];
        }
        $root = explode('/', str_replace('\\', '/', $this->rootDirectory));
        $parts = explode('/', str_replace('\\', '/', $path));
        while ($root !== [] && $parts !== [] && $root[0] === $parts[0]) {
            array_shift($root);
            array_shift($parts);
        }

        return implode('/', [...array_fill(0, count($root), '..'), ...$parts]);
    }
}

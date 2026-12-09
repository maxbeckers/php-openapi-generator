<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class DiscriminatorResolver
{
    public function __construct(
        private NamingStrategy $naming,
        private SchemaResolver $resolver,
    ) {
    }
    public function resolveParentRefName(Schema $schema): ?string
    {
        if (empty($schema->allOf)) {
            return null;
        }

        $refs = array_filter($schema->allOf, fn ($s) => $s->ref !== null);
        if (count($refs) !== 1 || reset($refs)->ref === null) {
            return null;
        }

        return SchemaReference::lastSegment(reset($refs)->ref);
    }

    /**
     * @return array<string, string> map discriminator value => generated class short name
     */
    public function buildDiscriminatorCases(
        string $schemaName,
        Schema $schema,
        Components $components,
        ImportManager $imports,
    ): array {
        if ($schema->discriminator === null || $schema->discriminator->propertyName === '') {
            return [];
        }

        $cases = [];

        // Prefer explicit discriminator mappings from the schema itself.
        foreach ($schema->discriminator->mapping as $discValue => $mapped) {
            $refName = $this->normalizeDiscriminatorTargetName($mapped);
            if ($refName === '' || !isset($components->schemas[$refName])) {
                continue;
            }
            $fqcn = $this->naming->modelNamespace() . '\\' . $this->generatedSchemaName($refName);
            $cases[(string) $discValue] = $imports->add($fqcn);
        }

        // If parent discriminator has no explicit mapping, infer from extending allOf schemas.
        if ($cases !== []) {
            return $cases;
        }

        $children = [];
        foreach ($components->schemas as $name => $candidate) {
            $candidateParent = $this->resolveParentRefName($candidate);
            if ($candidateParent === $schemaName) {
                $children[] = $name;
            }
        }

        foreach ($children as $childName) {
            $discValue = $this->inferDiscriminatorValue($schemaName, $childName);
            if ($discValue === '') {
                continue;
            }
            $fqcn = $this->naming->modelNamespace() . '\\' . $this->generatedSchemaName($childName);
            $cases[$discValue] = $imports->add($fqcn);
        }

        return $cases;
    }

    /**
     * @return string[]
     */
    public function getDiscriminatorChildSchemaNames(Schema $schema): array
    {
        $names = [];

        foreach ($schema->discriminator !== null ? $schema->discriminator->mapping : [] as $mapped) {
            $name = $this->normalizeDiscriminatorTargetName($mapped);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        if ($names !== []) {
            return array_values(array_unique($names));
        }

        foreach (array_merge($schema->oneOf, $schema->anyOf) as $sub) {
            if ($sub->ref !== null) {
                $name = SchemaReference::lastSegment($sub->ref);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array<string, string>
     */
    public function getSharedDiscriminatorParentNames(Components $components): array
    {
        $parents = [];
        foreach ($components->schemas as $rootName => $schema) {
            if ($schema->discriminator === null || $this->resolveParentRefName($schema) !== null) {
                continue;
            }
            $children = $this->getDiscriminatorChildSchemaNames($schema);
            if (count($children) < 2) {
                continue;
            }

            $sharedParent = null;
            foreach ($children as $childName) {
                $child = $components->schemas[$childName] ?? null;
                $parent = $child === null ? null : $this->resolveParentRefName($child);
                if ($parent === null || ($sharedParent !== null && $sharedParent !== $parent)) {
                    continue 2;
                }
                $sharedParent = $parent;
            }

            if ($sharedParent !== $rootName
                && !in_array($sharedParent, $children, true)
            ) {
                $parents[$rootName] = $sharedParent;
            }
        }

        return $parents;
    }

    public function requestDefaultDiscriminatorValue(Schema $schema, Components $components): ?string
    {
        $discriminator = $schema->discriminator;
        $value = $schema->extensions['x-oai-default-discriminator-value'] ?? null;
        if ($discriminator === null || !is_string($value)) {
            return null;
        }

        $target = $discriminator->mapping[$value] ?? null;
        if (!is_string($target)) {
            return null;
        }

        $targetName = $this->normalizeDiscriminatorTargetName($target);
        $branch = $components->schemas[$targetName] ?? null;
        $propertyName = $discriminator->propertyName;
        $property = $branch?->properties[$propertyName] ?? null;
        if ($branch === null
            || in_array($propertyName, $branch->required, true)
            || $property === null
            || !$property->hasDefault
            || $property->default !== $value
        ) {
            return null;
        }

        foreach (array_merge($schema->oneOf, $schema->anyOf) as $member) {
            if ($member->ref !== null && SchemaReference::lastSegment($member->ref) === $targetName) {
                return $value;
            }
        }

        return null;
    }

    private function normalizeDiscriminatorTargetName(string $target): string
    {
        if (str_contains($target, '/')) {
            return SchemaReference::lastSegment($target);
        }

        return $target;
    }

    private function inferDiscriminatorValue(string $parentName, string $childName): string
    {
        $suffix = $this->extractTrailingWord($parentName);
        $base = $childName;

        if ($suffix !== '' && str_ends_with($childName, $suffix)) {
            $base = substr($childName, 0, -strlen($suffix));
        }

        if ($base === '') {
            return '';
        }

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $base));
    }

    private function extractTrailingWord(string $name): string
    {
        if (preg_match('/([A-Z][a-z0-9]*)$/', $name, $m) === 1) {
            return $m[1];
        }

        return '';
    }


    private function generatedSchemaName(string $schemaName): string
    {
        return $this->naming->generatedSchemaName($schemaName, $this->resolver->getKind($schemaName));
    }
}

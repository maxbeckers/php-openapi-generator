<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;

/**
 * Walks the schema-bearing fields of a raw document node and reports schema features generated DTOs cannot honour.
 * Examples, defaults and extensions are data and are not walked.
 */
final class SchemaFeatureInspector
{
    private const SUPPORTED = 'supported';
    private const UNSUPPORTED = 'unsupported';
    private const UNSATISFIABLE = 'unsatisfiable';
    private const COMBINED_CONSTRAINTS_HINT = 'Use a supported named schema with the combined constraints.';
    private const INTERSECTION_KEYWORDS = [
        'enum', 'const', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'oneOf', 'anyOf',
    ];
    private const ADVANCED_VALIDATION_KEYWORDS = ['not', 'if', 'then', 'else', 'oneOf', 'anyOf'];
    private const UNSUPPORTED_KEYWORDS = ['patternProperties', 'unevaluatedProperties', 'prefixItems', 'contains', 'dependentSchemas', 'dependentRequired'];
    private const DATE_FORMATS = ['date', 'date-time', 'date-time-only'];
    private const SCHEMA_FIELDS = ['schema', 'items', 'additionalProperties', 'not', 'if', 'then', 'else'];
    private const SCHEMA_LIST_FIELDS = ['properties', 'allOf', 'oneOf', 'anyOf'];
    private const DOCUMENT_LIST_FIELDS = ['content', 'responses', 'parameters'];

    private readonly IntersectionAnalyzer $intersections;
    private readonly ParameterSchemaRules $parameterSchemas;

    /** @param array<string, mixed> $componentSchemas */
    public function __construct(
        private readonly bool $supportsOpenApi30Nullable,
        private readonly array $componentSchemas = [],
        private readonly bool $advancedValidationEnabled = false,
    ) {
        $this->intersections = new IntersectionAnalyzer($supportsOpenApi30Nullable);
        $this->parameterSchemas = new ParameterSchemaRules();
    }

    /** @param array<string, mixed> $node */
    public function checkFeatures(array $node, string $pointer, DiagnosticReporter $reporter, bool $isSchema = true): void
    {
        if ($isSchema) {
            $node = $this->distributeCompositionIntersection($node);
            $this->checkSchema($node, $pointer, $reporter);
        }
        $this->walkChildren($node, $pointer, $reporter, $isSchema);
    }

    /** @param array<string, mixed> $node */
    private function checkSchema(array $node, string $pointer, DiagnosticReporter $reporter): void
    {
        $supportedIntersection = $this->checkIntersection($node, $pointer, $reporter);
        $this->checkReferenceSiblings($node, $pointer, $reporter);
        if (!$supportedIntersection) {
            $this->checkAllOfMembers($node, $pointer, $reporter);
        }
        $this->checkUnsupportedKeywords($node, $pointer, $reporter);
        if (is_array($node['type'] ?? null)) {
            $this->checkTypeUnion($node, array_values(array_unique(array_diff($node['type'], ['null']))), $pointer, $reporter);
        }
    }

    /**
     * Reports unsatisfiable and unsupported intersections; returns whether the intersection is generated faithfully.
     *
     * @param array<string, mixed> $node
     */
    private function checkIntersection(array $node, string $pointer, DiagnosticReporter $reporter): bool
    {
        $scalarStatus = $this->intersections->hasConflictingIntersectionTypes($node, $this->componentSchemas)
            ? self::UNSATISFIABLE
            : $this->intersections->scalarIntersectionStatus($node, $this->componentSchemas);
        $objectStatus = $scalarStatus === self::UNSUPPORTED
            ? $this->intersections->objectIntersectionStatus($node, $this->componentSchemas)
            : self::UNSUPPORTED;
        if ($scalarStatus === self::UNSATISFIABLE || $objectStatus === self::UNSATISFIABLE) {
            $reporter->report(
                'schema.intersection-unsatisfiable',
                $pointer,
                'The schema intersection has no possible values.',
                'Make the intersected types, bounds, and enum values compatible.',
                true,
            );
        }
        if ($scalarStatus !== self::UNSATISFIABLE && $objectStatus === self::UNSUPPORTED
            && (isset($node['allOf']) || $this->hasReferenceAssertions($node))
            && $this->intersections->containsObjectComposition($node, $this->componentSchemas)
        ) {
            $reporter->report(
                'feature.intersection',
                $pointer,
                'Object property constraints inside allOf cannot be combined faithfully.',
                'Use a supported named schema with the combined property constraints.',
                true,
            );
        }

        return $scalarStatus === self::SUPPORTED || $objectStatus === self::SUPPORTED;
    }

    /** @param array<string, mixed> $node */
    private function hasReferenceAssertions(array $node): bool
    {
        return $this->assertingReferenceSiblings($node) !== [];
    }

    /**
     * Keywords next to `$ref` that constrain the value rather than annotate it.
     *
     * @param array<string, mixed> $node
     *
     * @return list<int|string>
     */
    private function assertingReferenceSiblings(array $node): array
    {
        if (!isset($node['$ref'])) {
            return [];
        }

        return array_values(array_filter(
            array_keys($node),
            fn (int|string $keyword): bool => !$this->isAnnotatingReferenceSibling($keyword),
        ));
    }

    private function isAnnotatingReferenceSibling(int|string $keyword): bool
    {
        return $keyword === '$ref'
            || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
            || str_starts_with((string) $keyword, 'x-')
            || ($keyword === 'nullable' && !$this->supportsOpenApi30Nullable);
    }

    /** @param array<string, mixed> $node */
    private function checkReferenceSiblings(array $node, string $pointer, DiagnosticReporter $reporter): void
    {
        foreach ($this->assertingReferenceSiblings($node) as $keyword) {
            $reporter->report(
                'feature.ref-sibling',
                Diagnostic::append($pointer, (string) $keyword),
                'Schema $ref sibling "' . $keyword . '" is preserved but its conjunction with the referenced schema cannot be generated faithfully.',
                self::COMBINED_CONSTRAINTS_HINT,
                true,
            );
        }
    }

    /** @param array<string, mixed> $node */
    private function checkAllOfMembers(array $node, string $pointer, DiagnosticReporter $reporter): void
    {
        foreach ($node['allOf'] ?? [] as $index => $member) {
            if (is_array($member)) {
                $isReferenceSibling = $index === 1 && isset($node['allOf'][0]['$ref']);
                $this->checkAllOfMember($member, $pointer . '/allOf/' . $index, $isReferenceSibling, $reporter);
            }
        }
    }

    /** @param array<string, mixed> $member */
    private function checkAllOfMember(array $member, string $memberPointer, bool $isReferenceSibling, DiagnosticReporter $reporter): void
    {
        if (isset($member['type']) && $member['type'] !== 'object') {
            $reporter->report(
                $isReferenceSibling ? 'feature.ref-sibling' : 'feature.intersection',
                $memberPointer . '/type',
                $isReferenceSibling
                    ? 'A schema $ref sibling type is preserved as an intersection but cannot be generated faithfully.'
                    : 'Non-object allOf intersections are not represented faithfully by generated DTOs.',
                self::COMBINED_CONSTRAINTS_HINT,
                true,
            );
        }
        foreach ($this->intersectionKeywords() as $keyword) {
            if (array_key_exists($keyword, $member)) {
                $reporter->report(
                    $isReferenceSibling ? 'feature.ref-sibling' : 'feature.intersection',
                    $memberPointer . '/' . $keyword,
                    $isReferenceSibling
                        ? 'Schema $ref sibling "' . $keyword . '" is preserved as an intersection but cannot be generated faithfully.'
                        : 'Constraints inside allOf are not combined faithfully by generated DTOs.',
                    self::COMBINED_CONSTRAINTS_HINT,
                    true,
                );
            }
        }
    }

    /** @return list<string> */
    private function intersectionKeywords(): array
    {
        return $this->supportsOpenApi30Nullable
            ? [...self::INTERSECTION_KEYWORDS, 'nullable']
            : self::INTERSECTION_KEYWORDS;
    }

    /** @param array<string, mixed> $node */
    private function checkUnsupportedKeywords(array $node, string $pointer, DiagnosticReporter $reporter): void
    {
        $keywords = $this->advancedValidationEnabled
            ? self::UNSUPPORTED_KEYWORDS
            : [...self::ADVANCED_VALIDATION_KEYWORDS, ...self::UNSUPPORTED_KEYWORDS];
        foreach ($keywords as $keyword) {
            if (array_key_exists($keyword, $node)) {
                $reporter->report('feature.unsupported', $pointer . '/' . $keyword, 'Schema keyword "' . $keyword . '" is not enforced by generated DTOs.', 'Enforce it outside generated DTOs or simplify the schema.');
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param list<mixed>          $types the non-null union members
     */
    private function checkTypeUnion(array $node, array $types, string $pointer, DiagnosticReporter $reporter): void
    {
        if (count($types) < 2) {
            return;
        }
        $hasObject = in_array('object', $types, true);
        $report = static fn (string $message, string $hint) => $reporter->report('feature.type-union', $pointer . '/type', $message, $hint, true);
        if ($hasObject && in_array('array', $types, true)) {
            $report(
                'The object and array schema types share PHP array representations and cannot be distinguished faithfully.',
                'Separate object and array values or choose one container type.',
            );
        }
        if (isset($node['enum']) || array_key_exists('const', $node)) {
            $report('Enums and const constraints on multiple schema types are not mapped faithfully.', 'Use a single schema type or remove the enum/const constraint.');
        }
        if ($hasObject && $this->hasObjectConstraints($node)) {
            $report(
                'Object-specific property constraints in a type union cannot be hydrated and validated faithfully.',
                'Use a standalone object schema or remove the object-specific constraints.',
            );
        }
        if (in_array($node['format'] ?? null, self::DATE_FORMATS, true)) {
            $report(
                'Date-formatted strings in a type union cannot be hydrated without coercing other union members.',
                'Remove the date format or split the schema into separate contracts.',
            );
        }
    }

    /** @param array<string, mixed> $node */
    private function hasObjectConstraints(array $node): bool
    {
        return ($node['properties'] ?? []) !== []
            || (is_array($node['additionalProperties'] ?? null) && !$this->parameterSchemas->supportsStringQueryMap($node));
    }

    /** @param array<string, mixed> $node */
    private function walkChildren(array $node, string $pointer, DiagnosticReporter $reporter, bool $isSchema): void
    {
        foreach ($node as $field => $value) {
            if (!is_array($value)) {
                continue;
            }
            $childPointer = Diagnostic::append($pointer, (string) $field);
            if (in_array($field, self::SCHEMA_FIELDS, true)) {
                $this->checkFeatures($value, $childPointer, $reporter);
            } elseif ($field === 'requestBody') {
                $this->checkFeatures($value, $childPointer, $reporter, false);
            } elseif (in_array($field, self::SCHEMA_LIST_FIELDS, true) || in_array($field, self::DOCUMENT_LIST_FIELDS, true)) {
                $this->walkList($value, $childPointer, $reporter, in_array($field, self::SCHEMA_LIST_FIELDS, true));
            } elseif (!$isSchema && $field === 'callbacks') {
                $reporter->report('feature.unsupported', $childPointer, 'Callbacks are not generated.', 'Implement callbacks separately.');
            }
        }
    }

    /** @param array<mixed> $children */
    private function walkList(array $children, string $pointer, DiagnosticReporter $reporter, bool $isSchema): void
    {
        foreach ($children as $key => $child) {
            if (is_array($child)) {
                $this->checkFeatures($child, Diagnostic::append($pointer, (string) $key), $reporter, $isSchema);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private function distributeCompositionIntersection(array $node): array
    {
        if (!isset($node['allOf']) || !is_array($node['allOf'])
            || array_key_exists('oneOf', $node) || array_key_exists('anyOf', $node)
        ) {
            return $node;
        }

        $composition = null;
        $compositionMember = null;
        $intersections = [];
        foreach ($node['allOf'] as $member) {
            if ($this->isCompositionOnlyWrapper($member)) {
                if ($composition !== null) {
                    return $node;
                }
                $composition = array_key_exists('oneOf', $member) ? 'oneOf' : 'anyOf';
                $compositionMember = $member;
            } else {
                $intersections[] = $member;
            }
        }
        if ($composition === null || $compositionMember === null) {
            return $node;
        }
        foreach ($intersections as $member) {
            if (!is_array($member)
                || (($member['type'] ?? null) !== 'object'
                    && (($member['type'] ?? null) !== null || ($member['properties'] ?? []) === []))
            ) {
                return $node;
            }
        }

        $branches = $compositionMember[$composition];
        if ($intersections !== []) {
            $branches = array_map(
                static fn (mixed $branch): array => ['allOf' => [$branch, ...$intersections]],
                $branches,
            );
        }

        unset($node['allOf']);
        $node[$composition] = $branches;

        return $node;
    }

    /**
     * @param mixed $member
     *
     * @phpstan-assert-if-true array<string, mixed> $member
     */
    private function isCompositionOnlyWrapper(mixed $member): bool
    {
        if (!is_array($member)) {
            return false;
        }

        $hasOneOf = isset($member['oneOf']) && is_array($member['oneOf']) && $member['oneOf'] !== [];
        $hasAnyOf = isset($member['anyOf']) && is_array($member['anyOf']) && $member['anyOf'] !== [];
        if ($hasOneOf === $hasAnyOf) {
            return false;
        }
        $composition = $hasOneOf ? 'oneOf' : 'anyOf';
        foreach (array_keys($member) as $keyword) {
            if ($keyword === $composition || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
                || in_array($keyword, ['examples', 'readOnly', 'writeOnly', '$comment'], true)
                || str_starts_with((string) $keyword, 'x-')
            ) {
                continue;
            }

            return false;
        }

        return true;
    }
}

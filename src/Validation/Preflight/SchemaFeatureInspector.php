<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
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
        OpenApi::ENUM, OpenApi::CONST, OpenApi::FORMAT, OpenApi::MINIMUM, OpenApi::MAXIMUM, OpenApi::EXCLUSIVE_MINIMUM, OpenApi::EXCLUSIVE_MAXIMUM, OpenApi::MULTIPLE_OF,
        OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::PATTERN, OpenApi::MIN_ITEMS, OpenApi::MAX_ITEMS, OpenApi::UNIQUE_ITEMS, OpenApi::ONE_OF, OpenApi::ANY_OF,
    ];
    private const ADVANCED_VALIDATION_KEYWORDS = [OpenApi::NOT, OpenApi::IF, OpenApi::THEN, OpenApi::ELSE, OpenApi::ONE_OF, OpenApi::ANY_OF];
    private const UNSUPPORTED_KEYWORDS = ['patternProperties', 'unevaluatedProperties', 'prefixItems', 'contains', 'dependentSchemas', 'dependentRequired'];
    private const DATE_FORMATS = ['date', 'date-time', 'date-time-only'];
    private const SCHEMA_FIELDS = [OpenApi::SCHEMA, OpenApi::ITEMS, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NOT, OpenApi::IF, OpenApi::THEN, OpenApi::ELSE];
    private const SCHEMA_LIST_FIELDS = [OpenApi::PROPERTIES, OpenApi::ALL_OF, OpenApi::ONE_OF, OpenApi::ANY_OF];
    private const DOCUMENT_LIST_FIELDS = [OpenApi::CONTENT, OpenApi::RESPONSES, OpenApi::PARAMETERS];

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
    public function checkFeatures(
        array $node,
        string $pointer,
        DiagnosticReporter $reporter,
        bool $isSchema = true,
        bool $allowUnsatisfiable = false,
    ): void {
        if ($isSchema) {
            if ($this->supportsOpenApi30Nullable && isset($node[OpenApi::REF])) {
                $node = [OpenApi::REF => $node[OpenApi::REF]];
            }
            $node = $this->distributeCompositionIntersection($node);
            $this->checkSchema($node, $pointer, $reporter, $allowUnsatisfiable);
        }
        $this->walkChildren($node, $pointer, $reporter, $isSchema);
    }

    /** @param array<string, mixed> $node */
    private function checkSchema(array $node, string $pointer, DiagnosticReporter $reporter, bool $allowUnsatisfiable): void
    {
        $supportedIntersection = $this->checkIntersection($node, $pointer, $reporter, $allowUnsatisfiable);
        $this->checkReferenceSiblings($node, $pointer, $reporter);
        if (!$supportedIntersection) {
            $this->checkAllOfMembers($node, $pointer, $reporter);
        }
        $this->checkUnsupportedKeywords($node, $pointer, $reporter);
        if (is_array($node[OpenApi::TYPE] ?? null)) {
            $this->checkTypeUnion($node, array_values(array_unique(array_diff($node[OpenApi::TYPE], ['null']))), $pointer, $reporter);
        }
    }

    /**
     * Reports unsatisfiable and unsupported intersections; returns whether the intersection is generated faithfully.
     *
     * @param array<string, mixed> $node
     */
    private function checkIntersection(array $node, string $pointer, DiagnosticReporter $reporter, bool $allowUnsatisfiable): bool
    {
        $scalarStatus = $this->intersections->hasConflictingIntersectionTypes($node, $this->componentSchemas)
            ? self::UNSATISFIABLE
            : $this->intersections->scalarIntersectionStatus($node, $this->componentSchemas);
        $objectStatus = $scalarStatus === self::UNSUPPORTED
            ? $this->intersections->objectIntersectionStatus($node, $this->componentSchemas)
            : self::UNSUPPORTED;
        if ($scalarStatus === self::UNSATISFIABLE || $objectStatus === self::UNSATISFIABLE) {
            if (!$allowUnsatisfiable) {
                $reporter->report(
                    'schema.intersection-unsatisfiable',
                    $pointer,
                    'The schema intersection has no possible values.',
                    'Make the intersected types, bounds, and enum values compatible.',
                    true,
                );
            }

            return $allowUnsatisfiable;
        }
        $advancedIntersectionValidated = $this->advancedValidationEnabled
            && ($this->containsAdvancedComposition($node)
                || (str_contains($pointer, '/responses/')
                    && $objectStatus === self::UNSUPPORTED
                    && $this->containsObjectArraySchema($node)));
        if ($objectStatus === self::UNSUPPORTED && !$advancedIntersectionValidated
            && (isset($node[OpenApi::ALL_OF]) || $this->hasReferenceAssertions($node))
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

        return $scalarStatus === self::SUPPORTED || $objectStatus === self::SUPPORTED || $advancedIntersectionValidated;
    }

    /** @param array<string, mixed> $node */
    private function containsAdvancedComposition(array $node): bool
    {
        if (isset($node[OpenApi::ONE_OF]) || isset($node[OpenApi::ANY_OF])) {
            return true;
        }
        foreach ($node[OpenApi::ALL_OF] ?? [] as $member) {
            if (is_array($member)
                && (isset($member[OpenApi::ONE_OF]) || isset($member[OpenApi::ANY_OF]))
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $node */
    private function containsObjectArraySchema(array $node): bool
    {
        if (($node[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY
            && is_array($node[OpenApi::ITEMS] ?? null)
            && (($node[OpenApi::ITEMS][OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
                || isset($node[OpenApi::ITEMS][OpenApi::PROPERTIES]))
        ) {
            return true;
        }
        foreach ([OpenApi::ALL_OF, OpenApi::PROPERTIES, OpenApi::ITEMS, OpenApi::ADDITIONAL_PROPERTIES] as $keyword) {
            $value = $node[$keyword] ?? null;
            if (is_array($value)) {
                foreach ($value as $child) {
                    if (is_array($child) && $this->containsObjectArraySchema($child)) {
                        return true;
                    }
                }
            }
        }

        return false;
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
        if (!isset($node[OpenApi::REF])) {
            return [];
        }

        return array_values(array_filter(
            array_keys($node),
            fn (int|string $keyword): bool => !$this->isAnnotatingReferenceSibling($keyword),
        ));
    }

    private function isAnnotatingReferenceSibling(int|string $keyword): bool
    {
        return $keyword === OpenApi::REF
            || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
            || str_starts_with((string) $keyword, 'x-')
            || ($keyword === OpenApi::NULLABLE && !$this->supportsOpenApi30Nullable);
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
        foreach ($node[OpenApi::ALL_OF] ?? [] as $index => $member) {
            if (is_array($member)) {
                $isReferenceSibling = $index === 1 && isset($node[OpenApi::ALL_OF][0][OpenApi::REF]);
                $this->checkAllOfMember($member, $pointer . '/allOf/' . $index, $isReferenceSibling, $reporter);
            }
        }
    }

    /** @param array<string, mixed> $member */
    private function checkAllOfMember(array $member, string $memberPointer, bool $isReferenceSibling, DiagnosticReporter $reporter): void
    {
        if (isset($member[OpenApi::TYPE]) && $member[OpenApi::TYPE] !== OpenApi::TYPE_OBJECT) {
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
            ? [...self::INTERSECTION_KEYWORDS, OpenApi::NULLABLE]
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
        $hasObject = in_array(OpenApi::TYPE_OBJECT, $types, true);
        $report = static fn (string $message, string $hint) => $reporter->report('feature.type-union', $pointer . '/type', $message, $hint, true);
        if ($hasObject && in_array(OpenApi::TYPE_ARRAY, $types, true)) {
            $report(
                'The object and array schema types share PHP array representations and cannot be distinguished faithfully.',
                'Separate object and array values or choose one container type.',
            );
        }
        if (isset($node[OpenApi::ENUM]) || array_key_exists(OpenApi::CONST, $node)) {
            $report('Enums and const constraints on multiple schema types are not mapped faithfully.', 'Use a single schema type or remove the enum/const constraint.');
        }
        if ($hasObject && $this->hasObjectConstraints($node)) {
            $report(
                'Object-specific property constraints in a type union cannot be hydrated and validated faithfully.',
                'Use a standalone object schema or remove the object-specific constraints.',
            );
        }
        if (in_array($node[OpenApi::FORMAT] ?? null, self::DATE_FORMATS, true)) {
            $report(
                'Date-formatted strings in a type union cannot be hydrated without coercing other union members.',
                'Remove the date format or split the schema into separate contracts.',
            );
        }
    }

    /** @param array<string, mixed> $node */
    private function hasObjectConstraints(array $node): bool
    {
        return ($node[OpenApi::PROPERTIES] ?? []) !== []
            || (is_array($node[OpenApi::ADDITIONAL_PROPERTIES] ?? null) && !$this->parameterSchemas->supportsStringQueryMap($node));
    }

    /** @param array<string, mixed> $node */
    private function walkChildren(array $node, string $pointer, DiagnosticReporter $reporter, bool $isSchema): void
    {
        foreach ($node as $field => $value) {
            if (!is_array($value)) {
                continue;
            }
            $childPointer = Diagnostic::append($pointer, (string) $field);
            if ($field === OpenApi::ITEMS) {
                $this->checkFeatures($value, $childPointer, $reporter, true, $this->arrayMayBeEmpty($node));
            } elseif (in_array($field, self::SCHEMA_FIELDS, true)) {
                $this->checkFeatures($value, $childPointer, $reporter);
            } elseif ($field === OpenApi::REQUEST_BODY) {
                $this->checkFeatures($value, $childPointer, $reporter, false);
            } elseif (in_array($field, self::SCHEMA_LIST_FIELDS, true) || in_array($field, self::DOCUMENT_LIST_FIELDS, true)) {
                $this->walkList($value, $childPointer, $reporter, in_array($field, self::SCHEMA_LIST_FIELDS, true));
            } elseif (!$isSchema && $field === OpenApi::CALLBACKS) {
                $reporter->report('feature.unsupported', $childPointer, 'Callbacks are not generated.', 'Implement callbacks separately.');
            }

        }
    }

    /** @param array<string, mixed> $node */
    private function arrayMayBeEmpty(array $node): bool
    {
        $types = is_array($node[OpenApi::TYPE] ?? null) ? $node[OpenApi::TYPE] : [$node[OpenApi::TYPE] ?? null];

        return in_array(OpenApi::TYPE_ARRAY, $types, true) && (!isset($node[OpenApi::MIN_ITEMS]) || $node[OpenApi::MIN_ITEMS] === 0);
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
        if (!isset($node[OpenApi::ALL_OF]) || !is_array($node[OpenApi::ALL_OF])
            || array_key_exists(OpenApi::ONE_OF, $node) || array_key_exists(OpenApi::ANY_OF, $node)
        ) {
            return $node;
        }

        $composition = null;
        $compositionMember = null;
        $intersections = [];
        foreach ($node[OpenApi::ALL_OF] as $member) {
            if ($this->isCompositionOnlyWrapper($member)) {
                if ($composition !== null) {
                    return $node;
                }
                $composition = array_key_exists(OpenApi::ONE_OF, $member) ? OpenApi::ONE_OF : OpenApi::ANY_OF;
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
                || (($member[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
                    && (($member[OpenApi::TYPE] ?? null) !== null || ($member[OpenApi::PROPERTIES] ?? []) === []))
            ) {
                return $node;
            }
        }

        $branches = $compositionMember[$composition];
        if ($intersections !== []) {
            $branches = array_map(
                static fn (mixed $branch): array => [OpenApi::ALL_OF => [$branch, ...$intersections]],
                $branches,
            );
        }

        unset($node[OpenApi::ALL_OF]);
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

        $hasOneOf = isset($member[OpenApi::ONE_OF]) && is_array($member[OpenApi::ONE_OF]) && $member[OpenApi::ONE_OF] !== [];
        $hasAnyOf = isset($member[OpenApi::ANY_OF]) && is_array($member[OpenApi::ANY_OF]) && $member[OpenApi::ANY_OF] !== [];
        if ($hasOneOf === $hasAnyOf) {
            return false;
        }
        $composition = $hasOneOf ? OpenApi::ONE_OF : OpenApi::ANY_OF;
        foreach (array_keys($member) as $keyword) {
            if ($keyword === $composition || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
                || in_array($keyword, [OpenApi::EXAMPLES, OpenApi::READ_ONLY, OpenApi::WRITE_ONLY, '$comment'], true)
                || str_starts_with((string) $keyword, 'x-')
            ) {
                continue;
            }

            return false;
        }

        return true;
    }
}

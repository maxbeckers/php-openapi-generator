<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

/**
 * Checks the shapes consumed by the typed loader, not the complete OpenAPI meta-schema.
 */
final class StructureValidator
{
    /**
     * @param array<string, mixed> $data
     * @param callable(string): array{?string, string}|null $source
     */
    public function validate(array $data, DiagnosticBag $diagnostics, ?string $document = null, ?callable $source = null): void
    {
        $version = $data[OpenApi::OPENAPI] ?? null;
        $context = StructureVisitContext::from(
            $diagnostics,
            $document,
            $source,
            is_string($version) && preg_match('/^3\.2\.\d+$/', $version) === 1,
        );
        $this->visit($data, 'document', '', $context);
    }

    private function visit(
        mixed $node,
        string $kind,
        string $pointer,
        StructureVisitContext $context,
    ): void {
        if ($kind === OpenApi::SCHEMA && is_bool($node)) {
            [$origin, $originalPointer] = $context->source !== null ? ($context->source)($pointer) : [$context->document, $pointer];
            $context->diagnostics->add(new Diagnostic(
                'feature.boolean-schema',
                Diagnostic::ERROR,
                $originalPointer,
                'Boolean JSON Schemas are valid in OpenAPI 3.1 but are not supported by this loader.',
                'Use a supported object-form schema.',
                $origin,
            ));

            return;
        }
        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            $this->error($context, $pointer, 'Expected an object.');

            return;
        }

        if (array_key_exists(OpenApi::REF, $node)) {
            if (!is_string($node[OpenApi::REF]) || $node[OpenApi::REF] === '') {
                $this->error($context, Diagnostic::append($pointer, OpenApi::REF), 'Expected a non-empty reference string.');
            }

            if (count($node) === 1) {
                return;
            }
        }

        if ($context->openApi32) {
            $unsupported = match ($kind) {
                'document' => ['$self'],
                'path' => ['additionalOperations'],
                OpenApi::DISCRIMINATOR => ['defaultMapping'],
                'media', OpenApi::ENCODING => ['itemSchema', 'itemEncoding', 'prefixEncoding'],
                default => [],
            };
            foreach ($unsupported as $field) {
                if (array_key_exists($field, $node)) {
                    [$origin, $originalPointer] = $context->source !== null ? ($context->source)($pointer . '/' . $field) : [$context->document, $pointer . '/' . $field];
                    $context->diagnostics->add(new Diagnostic(
                        'feature.openapi32',
                        Diagnostic::ERROR,
                        $originalPointer,
                        'OpenAPI 3.2 ' . $field . ' is not supported.',
                        'Remove this feature or use a supported representation.',
                        $origin,
                    ));
                }
            }
            if ($kind === 'parameter' && ($node[OpenApi::IN] ?? null) === 'querystring') {
                [$origin, $originalPointer] = $context->source !== null ? ($context->source)($pointer . '/in') : [$context->document, $pointer . '/in'];
                $context->diagnostics->add(new Diagnostic(
                    'feature.openapi32',
                    Diagnostic::ERROR,
                    $originalPointer,
                    'OpenAPI 3.2 querystring parameters are not supported.',
                    'Use supported individual query parameters.',
                    $origin,
                ));
            }
            if ($kind === 'media') {
                $encodedType = substr($pointer, (int) strrpos($pointer, '/') + 1);
                $mediaType = strtolower(trim(explode(';', str_replace(['~1', '~0'], ['/', '~'], $encodedType), 2)[0]));
                if (in_array($mediaType, ['application/jsonl', 'application/x-ndjson', 'application/json-seq', 'text/event-stream', 'multipart/mixed'], true)
                    || str_ends_with($mediaType, '+json-seq')
                ) {
                    [$origin, $originalPointer] = $context->source !== null ? ($context->source)($pointer) : [$context->document, $pointer];
                    $context->diagnostics->add(new Diagnostic(
                        'feature.openapi32',
                        Diagnostic::ERROR,
                        $originalPointer,
                        'OpenAPI 3.2 sequential media types are not supported.',
                        'Use a supported non-sequential representation.',
                        $origin,
                    ));
                }
            }
        }

        $rule = $context->rules[$kind] ?? new StructureNodeRule(strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY]);
        if ($kind === OpenApi::SCHEMA) {
            $this->validateSchema($node, $pointer, $context);
            if (array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $node) && !is_bool($node[OpenApi::ADDITIONAL_PROPERTIES])) {
                $rule = new StructureNodeRule(
                    $rule->strings,
                    $rule->booleans,
                    [OpenApi::ADDITIONAL_PROPERTIES => OpenApi::SCHEMA] + $rule->objects,
                    $rule->maps,
                    $rule->lists,
                    $rule->stringLists,
                );
            }
        } elseif ($kind === OpenApi::DISCRIMINATOR && isset($node['mapping'])) {
            $this->stringMap($node['mapping'], false, $pointer . '/mapping', $context);
        } elseif ($kind === OpenApi::SECURITY) {
            $this->stringMap($node, true, $pointer, $context);
        }

        foreach ($rule->strings as $field) {
            if (array_key_exists($field, $node) && !is_string($node[$field])) {
                $this->error($context, $pointer . '/' . $field, 'Expected a string.');
            }
        }
        foreach ($rule->booleans as $field) {
            if (array_key_exists($field, $node) && !is_bool($node[$field])) {
                $this->error($context, $pointer . '/' . $field, 'Expected a boolean.');
            }
        }
        foreach ($rule->objects as $field => $childKind) {
            if (array_key_exists($field, $node)) {
                $this->visit($node[$field], $childKind, $pointer . '/' . $field, $context);
            }
        }
        foreach ($rule->maps as $field => $childKind) {
            if (!array_key_exists($field, $node)) {
                continue;
            }
            $map = $node[$field];
            if (!is_array($map) || ($map !== [] && array_is_list($map))) {
                $this->error($context, $pointer . '/' . $field, 'Expected an object map.');
                continue;
            }
            foreach ($map as $name => $child) {
                if (in_array($field, [OpenApi::PATHS, OpenApi::RESPONSES], true) && str_starts_with((string) $name, 'x-')) {
                    continue;
                }
                $this->visit($child, $childKind, Diagnostic::append($pointer . '/' . $field, (string) $name), $context);
            }
        }
        foreach ($rule->lists + array_fill_keys($rule->stringLists, 'string') as $field => $childKind) {
            if (!array_key_exists($field, $node)) {
                continue;
            }
            $list = $node[$field];
            if (!is_array($list) || !array_is_list($list)) {
                $this->error($context, $pointer . '/' . $field, 'Expected a list.');
                continue;
            }
            foreach ($list as $index => $child) {
                $childPointer = $pointer . '/' . $field . '/' . $index;
                if ($childKind === 'string') {
                    if (!is_string($child)) {
                        $this->error($context, $childPointer, 'Expected a string.');
                    }
                } else {
                    $this->visit($child, $childKind, $childPointer, $context);
                }
            }
        }
    }

    /** @param array<string, mixed> $node */
    private function validateSchema(array $node, string $pointer, StructureVisitContext $context): void
    {
        if (array_key_exists(OpenApi::TYPE, $node)) {
            $types = is_array($node[OpenApi::TYPE]) ? $node[OpenApi::TYPE] : [$node[OpenApi::TYPE]];
            if ($types === [] || !array_is_list($types)) {
                $this->error($context, $pointer . '/type', 'Expected a type name or a list of type names.');
            }
            foreach ($types as $type) {
                if (!is_string($type) || !in_array($type, ['string', 'integer', 'number', 'boolean', 'object', 'array', 'null'], true)) {
                    $this->error($context, $pointer . '/type', 'Expected a valid OpenAPI schema type.');
                    break;
                }
            }
        }
        foreach ([OpenApi::MINIMUM, OpenApi::MAXIMUM, OpenApi::MULTIPLE_OF, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::MIN_ITEMS, OpenApi::MAX_ITEMS, OpenApi::EXCLUSIVE_MINIMUM, OpenApi::EXCLUSIVE_MAXIMUM] as $field) {
            if (!array_key_exists($field, $node)) {
                continue;
            }
            $value = $node[$field];
            $exclusive = str_starts_with($field, 'exclusive');
            if (!is_int($value) && !is_float($value) && !($exclusive && is_bool($value))) {
                $this->error($context, $pointer . '/' . $field, 'Expected a number' . ($exclusive ? ' or boolean.' : '.'));
            }
        }
        foreach ([OpenApi::MIN_PROPERTIES, OpenApi::MAX_PROPERTIES] as $field) {
            if (array_key_exists($field, $node)
                && (!is_int($node[$field]) || $node[$field] < 0)
            ) {
                $this->error($context, $pointer . '/' . $field, 'Expected a non-negative integer.');
            }
        }
        if (array_key_exists(OpenApi::ENUM, $node) && (!is_array($node[OpenApi::ENUM]) || !array_is_list($node[OpenApi::ENUM]))) {
            $this->error($context, $pointer . '/enum', 'Expected a list.');
        }
    }

    private function stringMap(mixed $node, bool $lists, string $pointer, StructureVisitContext $context): void
    {
        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            $this->error($context, $pointer, 'Expected an object map.');

            return;
        }
        foreach ($node as $key => $value) {
            if ($lists ? (!is_array($value) || !array_is_list($value) || count(array_filter($value, 'is_string')) !== count($value)) : !is_string($value)) {
                $this->error($context, Diagnostic::append($pointer, (string) $key), $lists ? 'Expected a list of scope strings.' : 'Expected a reference string.');
            }
        }
    }

    private function error(StructureVisitContext $context, string $pointer, string $message): void
    {
        [$document, $pointer] = $context->source !== null ? ($context->source)($pointer) : [$context->document, $pointer];
        $context->diagnostics->add(new Diagnostic('structure.type', Diagnostic::ERROR, $pointer, $message, 'Correct the field type in the specification.', $document));
    }
}

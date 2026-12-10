<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\StructureValidator;
use MaxBeckers\OpenApiTools\Document\BundleSourceMap;
use MaxBeckers\OpenApiTools\Document\ReferenceContext;

class LocalReferenceResolver
{
    private readonly DocumentPathResolver $documentPathResolver;
    private readonly DocumentParser $documentParser;
    private readonly SchemaImportCollector $schemaImportCollector;

    /** @var array<string, array<string, mixed>> */
    private array $documentCache = [];

    /** @var array<string, string> Bundled source name => virtual path */
    private array $bundledPaths = [];
    /** @var array<string, string> Virtual path => bundled source name */
    private array $bundledNames = [];
    private bool $isBundle = false;

    /** @var array<string, array<string, mixed>> */
    private array $imports = [];

    /** @var array<string, string> */
    private array $componentSources = [];

    /** @var array<string, string> Canonical schema target => local component key */
    private array $schemaTargets = [];

    /** @var array<string, string> Bundled non-component schema target => root component name */
    private array $bundledSchemaAliases = [];

    /** @var array<string, mixed> */
    private array $rootDocument = [];

    private string $rootPath = '';
    private string $rootDirectory = '';
    private ?DiagnosticBag $diagnostics = null;

    private readonly SourceLocationRegistry $sourceLocations;

    public function __construct(bool $allowReferencesOutsideRoot = false)
    {
        $this->documentPathResolver = new DocumentPathResolver($allowReferencesOutsideRoot);
        $this->documentParser = new DocumentParser();
        $this->sourceLocations = new SourceLocationRegistry();
        $this->schemaImportCollector = new SchemaImportCollector(
            fn (string $reference, string $documentPath, array $location): array => $this->splitReference($reference, $documentPath, $location),
            fn (string $path, ?string $baseDirectory): string => $this->canonicalPath($path, $baseDirectory),
            fn (string $path): array => $this->loadDocument($path),
            fn (array $location): string => $this->referenceContext($location),
            fn (string $reference, string $documentPath): string => $this->discriminatorReference($reference, $documentPath),
        );
    }

    private function loadBundledDocuments(): void
    {
        if (!array_key_exists('x-openapi-generator-bundle', $this->rootDocument)) {
            return;
        }
        $bundle = $this->rootDocument['x-openapi-generator-bundle'];
        if (!is_array($bundle) || !isset($bundle['documents']) || !is_array($bundle['documents'])
            || ($bundle['documents'] === [] && (!isset($bundle['rootSource']) || !is_string($bundle['rootSource']) || $bundle['rootSource'] === ''))) {
            throw new ReferenceResolutionException('Invalid x-openapi-generator-bundle documents.');
        }
        $this->isBundle = true;
        foreach ($bundle['documents'] as $name => $document) {
            $name = (string) $name;
            if (!is_array($document) || $name === '' || str_starts_with($name, '/')
                || str_contains($name, '\\') || str_contains($name, "\0")
                || in_array('..', explode('/', $name), true)) {
                throw new ReferenceResolutionException('Invalid x-openapi-generator-bundle document entry.');
            }
            $virtual = $this->rootPath . DIRECTORY_SEPARATOR . '.openapi-bundle-' . hash('sha256', $name);
            $this->bundledPaths[$name] = $virtual;
            $this->bundledNames[$virtual] = $name;
            $this->sourceLocations->registerBundleDocument($virtual, $name);
            $this->documentCache[$virtual] = $document;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function resolve(string $path): array
    {
        $this->documentCache = [];
        $this->bundledPaths = [];
        $this->bundledNames = [];
        $this->isBundle = false;
        $this->imports = [];
        $this->componentSources = [];
        $this->schemaTargets = [];
        $this->bundledSchemaAliases = [];
        $this->rootDocument = [];

        $this->rootPath = $this->canonicalPath($path, null, true);
        $this->rootDirectory = dirname($this->rootPath);
        $this->sourceLocations->reset($this->rootPath);
        $this->rootDocument = $this->loadDocument($this->rootPath);
        $this->loadBundledDocuments();
        if ($this->diagnostics !== null) {
            (new StructureValidator())->validate($this->rootDocument, $this->diagnostics, $this->rootPath);
            if ($this->diagnostics->hasErrors()) {
                return $this->rootDocument;
            }
        }

        $resolved = $this->rootDocument;
        $components = $this->rootDocument[OpenApi::COMPONENTS] ?? [];

        if (is_array($components)) {
            $schemaImports = $this->schemaImportCollector->collect(
                $this->rootDocument,
                $this->rootPath,
                $this->rootDirectory,
                $this->bundledNames,
                $this->isBundle,
                $this->diagnostics !== null,
            );
            $this->componentSources = $schemaImports['componentSources'];
            $this->schemaTargets = $schemaImports['schemaTargets'];
            $this->bundledSchemaAliases = $schemaImports['bundledSchemaAliases'];
            $resolvedComponents = [];
            foreach ($components as $category => $items) {
                if (!is_array($items)) {
                    $resolvedComponents[$category] = $items;

                    continue;
                }

                foreach ($items as $name => $item) {
                    $resolvedComponents[$category][$name] = $this->resolveNode(
                        $item,
                        $this->rootPath,
                        [OpenApi::COMPONENTS, (string) $category, (string) $name],
                        [],
                    );
                }
            }
            $resolved[OpenApi::COMPONENTS] = $resolvedComponents;
        }

        foreach ($this->rootDocument as $key => $value) {
            if ($key === OpenApi::COMPONENTS) {
                continue;
            }

            $resolved[$key] = $this->resolveNode($value, $this->rootPath, [(string) $key], []);
        }

        return $this->mergeImports($resolved);
    }

    /**
     * Continues past failed references only to collect diagnostics. The returned
     * document must not be consumed when the bag contains errors.
     *
     * @return array<string, mixed>
     */
    public function resolveWithDiagnostics(string $path, DiagnosticBag $diagnostics): array
    {
        $this->diagnostics = $diagnostics;
        try {
            return $this->resolve($path);
        } finally {
            $this->diagnostics = null;
        }
    }

    /** @return array{?string, string} */
    public function sourceLocation(string $pointer): array
    {
        return $this->sourceLocations->locate($pointer);
    }

    public function annotateBundleDiagnostics(DiagnosticBag $diagnostics): void
    {
        if (!$this->isBundle) {
            return;
        }
        $map = new BundleSourceMap();
        $diagnostics->map(function (Diagnostic $diagnostic) use ($map): Diagnostic {
            if ($diagnostic->document !== $this->rootPath || $diagnostic->origin !== null) {
                return $diagnostic;
            }
            $origin = $map->locate($this->rootDocument, $diagnostic->pointer);
            if ($origin === null) {
                return $diagnostic;
            }

            return new Diagnostic(
                $diagnostic->code,
                $diagnostic->severity,
                $diagnostic->pointer,
                $diagnostic->message,
                $diagnostic->hint,
                $diagnostic->document,
                $origin,
            );
        });
    }

    /**
     * Parse one YAML or JSON document. Kept protected so alternate parsers and
     * cache assertions can be supplied without changing the loader API.
     *
     * @return array<string, mixed>
     */
    protected function parseDocument(string $path): array
    {
        return $this->documentParser->parse($path);
    }

    /**
     * @param mixed $node
     * @param list<string> $location
     * @param list<string> $activeReferences
     *
     * @return mixed
     */
    private function resolveNode(
        mixed $node,
        string $documentPath,
        array $location,
        array $activeReferences,
    ): mixed {
        try {
            return $this->resolveNodeValue($node, $documentPath, $location, $activeReferences);
        } catch (ReferenceResolutionException $exception) {
            if ($this->diagnostics === null) {
                throw $exception;
            }
            $pointer = '/' . implode('/', array_map(JsonPointer::encodeToken(...), $location));
            [$document, $pointer] = $this->sourceLocation($pointer);
            $this->diagnostics->add(new Diagnostic(
                'reference.invalid',
                Diagnostic::ERROR,
                Diagnostic::append($pointer, OpenApi::REF),
                $exception->getMessage(),
                'Use an existing local file and JSON Pointer, with sibling fields allowed by the OpenAPI version and object type.',
                $document,
            ));

            return [];
        }
    }

    /**
     * @param list<string> $location
     * @param list<string> $activeReferences
     */
    private function resolveNodeValue(mixed $node, string $documentPath, array $location, array $activeReferences): mixed
    {
        if (!is_array($node)) {
            return $node;
        }

        $context = $this->referenceContext($location);
        if ($context === 'data') {
            return $node;
        }
        if (!ReferenceContext::isContainer($context) && isset($node[OpenApi::REF])) {
            if (!is_string($node[OpenApi::REF]) || $node[OpenApi::REF] === '') {
                throw new ReferenceResolutionException(
                    sprintf('Invalid $ref at %s: the reference must be a non-empty string.', $this->formatLocation($documentPath, $location)),
                );
            }

            if (count($node) > 1) {
                $siblings = $node;
                unset($siblings[OpenApi::REF]);
                $is31 = preg_match('/^3\.[12]\./', (string) ($this->rootDocument[OpenApi::OPENAPI] ?? '')) === 1;
                if (!$is31) {
                    return $this->resolveReference($node[OpenApi::REF], $documentPath, $location, $activeReferences);
                }
                if ($context !== OpenApi::SCHEMA && array_diff(array_keys($siblings), [OpenApi::SUMMARY, OpenApi::DESCRIPTION]) !== []) {
                    throw new ReferenceResolutionException(sprintf(
                        'Unsupported $ref siblings at %s. OpenAPI 3.1 allows schema keywords beside a schema $ref, and summary/description beside a Reference Object.',
                        $this->formatLocation($documentPath, $location),
                    ));
                }
                [$siblingDocument, $siblingPointer] = $this->sourceLocation($this->locationPointer($location));
                $resolved = $this->resolveReference($node[OpenApi::REF], $documentPath, $location, $activeReferences);
                while ($context !== OpenApi::SCHEMA && isset($resolved[OpenApi::REF])) {
                    $reference = $resolved[OpenApi::REF];
                    $hashPosition = strpos($reference, '#');
                    if ($hashPosition === false) {
                        break;
                    }
                    $targetId = $this->rootPath . substr($reference, $hashPosition);
                    ReferenceCycleGuard::assertNoCycle($targetId, $activeReferences);
                    $fragment = substr($reference, $hashPosition + 1);
                    $target = JsonPointer::evaluate($this->mergeImports($this->rootDocument), $fragment, $this->rootPath, $reference);
                    $activeReferences[] = $targetId;
                    $resolved = $this->resolveNode($target, $this->rootPath, $location, $activeReferences);
                }
                if ($context === OpenApi::SCHEMA) {
                    $assertions = array_filter(
                        array_keys($siblings),
                        static fn (string $key): bool => !in_array($key, Schema::REFERENCE_ANNOTATIONS, true) && !str_starts_with($key, 'x-'),
                    );
                    if ($assertions === [OpenApi::TYPE] && ($siblings[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
                        && $this->referenceHasExplicitObjectType($node[OpenApi::REF], $documentPath, $location)
                    ) {
                        unset($siblings[OpenApi::TYPE]);
                        $assertions = [];
                    }
                    if ($assertions !== []) {
                        $pointer = $this->locationPointer($location);
                        [$targetDocument, $targetPointer] = $this->sourceLocation($pointer);
                        $this->sourceLocations->moveSubtree($pointer, $pointer . '/allOf/0');
                        $this->recordSource($location, $siblingDocument ?? $documentPath, $siblingPointer);
                        $this->recordSource([...$location, OpenApi::ALL_OF, '0'], $targetDocument ?? $documentPath, $targetPointer);
                        $this->recordSource([...$location, OpenApi::ALL_OF, '1'], $siblingDocument ?? $documentPath, $siblingPointer);

                        $assertionSiblings = array_intersect_key($siblings, array_fill_keys($assertions, true));
                        $intersection = [
                            OpenApi::ALL_OF => [
                                $resolved,
                                $this->resolveNode($assertionSiblings, $documentPath, [...$location, OpenApi::ALL_OF, '1'], $activeReferences),
                            ],
                        ];
                        foreach ($siblings as $key => $value) {
                            if (in_array((string) $key, $assertions, true)) {
                                continue;
                            }
                            $this->recordSource([...$location, (string) $key], $siblingDocument ?? $documentPath, Diagnostic::append($siblingPointer, (string) $key));
                            $intersection[$key] = $this->resolveNode($value, $documentPath, [...$location, (string) $key], $activeReferences);
                        }

                        return $intersection;
                    }
                }
                foreach ($siblings as $key => $value) {
                    $this->recordSource([...$location, (string) $key], $siblingDocument ?? $documentPath, Diagnostic::append($siblingPointer, (string) $key));
                    $resolved[$key] = $this->resolveNode($value, $documentPath, [...$location, (string) $key], $activeReferences);
                }

                return $resolved;
            }

            return $this->resolveReference($node[OpenApi::REF], $documentPath, $location, $activeReferences);
        }

        $resolved = [];
        foreach ($node as $key => $value) {
            if ($context === OpenApi::SCHEMA && $key === OpenApi::DISCRIMINATOR && is_array($value) && isset($value['mapping']) && is_array($value['mapping'])) {
                foreach ($value['mapping'] as $label => $reference) {
                    if (is_string($reference)) {
                        $reference = $this->discriminatorReference($reference, $documentPath);
                        $mapping = $this->resolveReference($reference, $documentPath, $location, $activeReferences, true);
                        $resolvedReference = $mapping[OpenApi::REF] ?? null;
                        $component = is_string($resolvedReference) && str_starts_with($resolvedReference, '#/')
                            ? JsonPointer::componentFromFragment(rawurldecode(substr($resolvedReference, 1))) : null;
                        if ($this->isBundle && ($component === null || $component[0] !== OpenApi::SCHEMAS)) {
                            throw new ReferenceResolutionException(sprintf(
                                'Bundled discriminator target "%s" at %s needs a direct root components.schemas alias.',
                                $reference,
                                $this->formatLocation($documentPath, [...$location, OpenApi::DISCRIMINATOR, 'mapping', (string) $label]),
                            ));
                        }
                        if (is_string($resolvedReference)) {
                            $value['mapping'][$label] = $mapping[OpenApi::REF];
                        }
                    }
                }
            }
            $resolved[$key] = $this->resolveNode(
                $value,
                $documentPath,
                [...$location, (string) $key],
                $activeReferences,
            );
        }

        if ($context === OpenApi::SCHEMA) {
            return RedundantStringUnion::normalize($resolved);
        }

        return $resolved;
    }

    /** @param list<string> $location */
    private function referenceContext(array $location): string
    {
        $kind = 'document';
        foreach ($location as $token) {
            if ($kind === 'data') {
                return 'data';
            }
            if (str_ends_with($kind, '-map') || str_ends_with($kind, '-list')) {
                $separator = strrpos($kind, '-');
                if ($separator !== false) {
                    $kind = substr($kind, 0, $separator);
                }
                continue;
            }
            if (str_starts_with($token, 'x-')) {
                return 'data';
            }
            $kind = match ($kind) {
                'document' => match ($token) {
                    OpenApi::COMPONENTS => OpenApi::COMPONENTS,
                    OpenApi::PATHS, OpenApi::WEBHOOKS => 'path-map',
                    default => 'data',
                },
                OpenApi::COMPONENTS => match ($token) {
                    OpenApi::SCHEMAS => 'schema-map',
                    OpenApi::PARAMETERS, OpenApi::HEADERS => 'parameter-map',
                    OpenApi::RESPONSES => 'response-map',
                    OpenApi::REQUEST_BODIES => 'body-map',
                    OpenApi::CALLBACKS => 'callback-map',
                    OpenApi::EXAMPLES => 'example-map',
                    OpenApi::SECURITY_SCHEMES => 'reference-map',
                    default => 'data',
                },
                'path' => match ($token) {
                    'get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace' => 'operation',
                    'query' => preg_match('/^3\.2\.\d+$/', (string) ($this->rootDocument[OpenApi::OPENAPI] ?? '')) === 1 ? 'operation' : 'data',
                    OpenApi::PARAMETERS => 'parameter-list',
                    default => 'data',
                },
                'operation' => match ($token) {
                    OpenApi::PARAMETERS => 'parameter-list',
                    OpenApi::RESPONSES => 'response-map',
                    OpenApi::REQUEST_BODY => 'body',
                    OpenApi::CALLBACKS => 'callback-map',
                    default => 'data',
                },
                'callback' => 'path',
                'parameter' => match ($token) {
                    OpenApi::SCHEMA => OpenApi::SCHEMA,
                    OpenApi::CONTENT => 'media-map',
                    OpenApi::EXAMPLES => 'example-map',
                    default => 'data',
                },
                'body', 'response' => match ($token) {
                    OpenApi::CONTENT => 'media-map',
                    OpenApi::HEADERS => 'parameter-map',
                    OpenApi::LINKS => 'reference-map',
                    default => 'data',
                },
                'media' => match ($token) {
                    OpenApi::SCHEMA => OpenApi::SCHEMA,
                    OpenApi::EXAMPLES => 'example-map',
                    default => 'data',
                },
                OpenApi::SCHEMA => match ($token) {
                    OpenApi::PROPERTIES, 'patternProperties', '$defs', 'definitions', 'dependentSchemas' => 'schema-map',
                    OpenApi::ALL_OF, OpenApi::ONE_OF, OpenApi::ANY_OF, 'prefixItems' => 'schema-list',
                    OpenApi::ITEMS, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NOT, OpenApi::IF, OpenApi::THEN, OpenApi::ELSE, 'contains',
                    'unevaluatedProperties', 'unevaluatedItems', OpenApi::PROPERTY_NAMES => OpenApi::SCHEMA,
                    default => 'data',
                },
                default => 'data',
            };
        }

        return $kind;
    }

    /**
     * @param list<string> $location
     */
    private function referenceHasExplicitObjectType(string $reference, string $documentPath, array $location): bool
    {
        [$filePart, $fragment] = $this->splitReference($reference, $documentPath, $location);
        $targetPath = $filePart === ''
            ? $documentPath
            : $this->canonicalPath(rawurldecode($filePart), dirname($documentPath));
        $target = JsonPointer::evaluate(
            $this->loadDocument($targetPath),
            $fragment,
            $targetPath,
            $reference,
        );

        return is_array($target) && ($target[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT;
    }

    /**
     * @param list<string> $location
     * @param list<string> $activeReferences
     *
     * @return array<string, mixed>
     */
    private function resolveReference(
        string $reference,
        string $documentPath,
        array $location,
        array $activeReferences,
        bool $discriminatorTarget = false,
    ): array {
        [$filePart, $fragment] = $this->splitReference($reference, $documentPath, $location);
        $isExternal = $filePart !== '';

        if (!$isExternal && $documentPath === $this->rootPath) {
            $target = JsonPointer::evaluate($this->rootDocument, $fragment, $this->rootPath, $reference);
            if (!is_array($target)) {
                throw new ReferenceResolutionException(sprintf(
                    'Reference "%s" resolves to %s; an object or array is required.',
                    $reference,
                    get_debug_type($target),
                ));
            }
            $targetId = $this->rootPath . '#' . $fragment;
            if ($this->isBundle && $this->referenceContext($location) === OpenApi::SCHEMA
                && isset($this->bundledSchemaAliases[$targetId])
            ) {
                if ($discriminatorTarget || count($location) > 3) {
                    return [OpenApi::REF => SchemaReference::COMPONENT_SCHEMA_PREFIX . rawurlencode(JsonPointer::encodeToken($this->bundledSchemaAliases[$targetId]))];
                }
                if (count($location) === 3 && $location[0] === OpenApi::COMPONENTS && $location[1] === OpenApi::SCHEMAS) {
                    ReferenceCycleGuard::assertNoCycle($targetId, $activeReferences);
                    $this->recordSource($location, $this->rootPath, $fragment);

                    return $this->resolveNode($target, $this->rootPath, $location, [...$activeReferences, $targetId]);
                }
            }
            if ($this->referenceContext($location) === OpenApi::SCHEMA
                && (count($location) > 3 || $discriminatorTarget)
                && JsonPointer::componentFromFragment($fragment) === null
                && !($this->isBundle && $discriminatorTarget)
                && isset($this->schemaTargets[$targetId])
            ) {
                return $this->importSchemaTarget(
                    $target,
                    $this->rootPath,
                    $fragment,
                    $targetId,
                    $this->schemaTargets[$targetId],
                    $activeReferences,
                );
            }
            if ($this->referenceContext($location) === 'parameter'
                && JsonPointer::componentFromFragment($fragment) === null
            ) {
                ReferenceCycleGuard::assertNoCycle($targetId, $activeReferences);
                $this->recordSource($location, $this->rootPath, $fragment);

                return $this->resolveNode($target, $this->rootPath, $location, [...$activeReferences, $targetId]);
            }

            return [OpenApi::REF => $reference];
        }

        $targetPath = $isExternal
            ? $this->canonicalPath(rawurldecode($filePart), dirname($documentPath))
            : $documentPath;
        $targetDocument = $this->loadDocument($targetPath);
        $target = JsonPointer::evaluate($targetDocument, $fragment, $targetPath, $reference);

        if (!is_array($target)) {
            throw new ReferenceResolutionException(
                sprintf(
                    'Reference "%s" at %s resolves to %s; an object or array is required.',
                    $reference,
                    $this->formatLocation($documentPath, $location),
                    get_debug_type($target),
                ),
            );
        }

        $targetId = $targetPath . '#' . $fragment;
        $component = JsonPointer::componentFromFragment($fragment);

        if (isset($this->bundledNames[$documentPath]) && $targetPath === $this->rootPath && $component !== null) {
            return [OpenApi::REF => '#' . implode('/', array_map(rawurlencode(...), explode('/', $fragment)))];
        }

        if ($component !== null) {
            [$category, $name] = $component;
            if ($category === OpenApi::SCHEMAS) {
                $rootName = count($location) === 3 && $location[0] === OpenApi::COMPONENTS && $location[1] === OpenApi::SCHEMAS
                    ? $location[2] : null;
                if ($documentPath === $this->rootPath && $rootName !== null
                    && ($this->componentSources['schemas/' . $rootName] ?? null) === $targetId
                ) {
                    ReferenceCycleGuard::assertNoExternalCycle($targetId, $activeReferences, $isExternal);
                    $this->recordSource($location, $targetPath, $fragment);

                    return $this->resolveNode($target, $targetPath, $location, [...$activeReferences, $targetId]);
                }
                $name = $this->schemaTargets[$targetId] ?? $name;
            }
            $componentKey = $category . '/' . $name;
            $localReference = '#/components/' . JsonPointer::encodeToken($category) . '/' . JsonPointer::encodeToken($name);

            if ($this->isRootComponentLocation($location, $category, $name)) {
                ReferenceCycleGuard::assertNoExternalCycle($targetId, $activeReferences, $isExternal);
                $this->componentSources[$componentKey] = $targetId;
                $this->recordSource($location, $targetPath, $fragment);

                return $this->resolveNode($target, $targetPath, $location, [...$activeReferences, $targetId]);
            }

            if (isset($this->componentSources[$componentKey])) {
                if ($this->componentSources[$componentKey] !== $targetId) {
                    throw new ReferenceResolutionException(
                        sprintf(
                            'Component name conflict for "%s": "%s" and "%s" resolve to the same local component.',
                            $componentKey,
                            $this->componentSources[$componentKey],
                            $targetId,
                        ),
                    );
                }

                ReferenceCycleGuard::assertNoExternalCycle($targetId, $activeReferences, $isExternal);

                return [OpenApi::REF => $localReference];
            }

            if (isset($this->rootDocument[OpenApi::COMPONENTS][$category][$name])) {
                throw new ReferenceResolutionException(
                    sprintf(
                        'External reference "%s" conflicts with existing root component "%s".',
                        $reference,
                        $componentKey,
                    ),
                );
            }

            ReferenceCycleGuard::assertNoExternalCycle($targetId, $activeReferences, $isExternal);
            $this->componentSources[$componentKey] = $targetId;
            $this->recordSource([OpenApi::COMPONENTS, $category, $name], $targetPath, $fragment);
            $this->imports[$category][$name] = $this->resolveNode(
                $target,
                $targetPath,
                [OpenApi::COMPONENTS, $category, $name],
                [...$activeReferences, $targetId],
            );

            return [OpenApi::REF => $localReference];
        }

        if ($this->referenceContext($location) === OpenApi::SCHEMA && (count($location) > 3 || $discriminatorTarget)
            && isset($this->bundledSchemaAliases[$targetId])
        ) {
            return [OpenApi::REF => SchemaReference::COMPONENT_SCHEMA_PREFIX . rawurlencode(JsonPointer::encodeToken($this->bundledSchemaAliases[$targetId]))];
        }

        if (!$this->isBundle && $this->referenceContext($location) === OpenApi::SCHEMA && (count($location) > 3 || $discriminatorTarget)
            && isset($this->schemaTargets[$targetId])
        ) {
            return $this->importSchemaTarget(
                $target,
                $targetPath,
                $fragment,
                $targetId,
                $this->schemaTargets[$targetId],
                $activeReferences,
            );
        }

        ReferenceCycleGuard::assertNoCycle($targetId, $activeReferences);
        $this->recordSource($location, $targetPath, $fragment);

        return $this->resolveNode($target, $targetPath, $location, [...$activeReferences, $targetId]);
    }

    /**
     * @param array<string, mixed> $target
     * @param list<string> $activeReferences
     *
     * @return array{ '$ref': string }
     */
    private function importSchemaTarget(
        array $target,
        string $targetPath,
        string $fragment,
        string $targetId,
        string $name,
        array $activeReferences,
    ): array {
        $componentKey = 'schemas/' . $name;
        $localReference = '#/components/schemas/' . JsonPointer::encodeToken($name);
        if (isset($this->componentSources[$componentKey])) {
            if ($this->componentSources[$componentKey] !== $targetId) {
                throw new ReferenceResolutionException(sprintf(
                    'Component name conflict for "%s": "%s" and "%s" resolve to the same local component.',
                    $componentKey,
                    $this->componentSources[$componentKey],
                    $targetId,
                ));
            }

            return [OpenApi::REF => $localReference];
        }
        if (isset($this->rootDocument[OpenApi::COMPONENTS][OpenApi::SCHEMAS][$name])) {
            throw new ReferenceResolutionException(sprintf(
                'External reference conflicts with existing root component "%s".',
                $componentKey,
            ));
        }

        $this->componentSources[$componentKey] = $targetId;
        $this->recordSource([OpenApi::COMPONENTS, OpenApi::SCHEMAS, $name], $targetPath, $fragment);
        $this->imports[OpenApi::SCHEMAS][$name] = $this->resolveNode(
            $target,
            $targetPath,
            [OpenApi::COMPONENTS, OpenApi::SCHEMAS, $name],
            [...$activeReferences, $targetId],
        );

        return [OpenApi::REF => $localReference];
    }

    /**
     * @param list<string> $location
     *
     * @return array{string, string}
     */
    private function splitReference(string $reference, string $documentPath, array $location): array
    {
        $hashPosition = strpos($reference, '#');
        $filePart = $hashPosition === false ? $reference : substr($reference, 0, $hashPosition);
        $fragment = $hashPosition === false ? '' : substr($reference, $hashPosition + 1);

        if ($filePart === '' && $this->isBundle) {
            if (preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) === 1) {
                throw new ReferenceResolutionException('Invalid percent-encoding in bundle reference: ' . $reference);
            }
            $decoded = rawurldecode($fragment);
            if ($decoded !== '' && !str_starts_with($decoded, '/')) {
                throw new ReferenceResolutionException('Invalid JSON Pointer fragment in bundle reference: ' . $reference);
            }
            $prefix = '/x-openapi-generator-bundle/documents/';
            if (str_starts_with($decoded, $prefix)) {
                $parts = explode('/', substr($decoded, strlen($prefix)));
                $encodedName = array_shift($parts);
                if (preg_match('/~(?![01])/', $encodedName) === 1) {
                    throw new ReferenceResolutionException('Invalid bundle reference: ' . $reference);
                }
                $name = str_replace(['~1', '~0'], ['/', '~'], $encodedName);
                if (!isset($this->bundledPaths[$name])) {
                    throw new ReferenceResolutionException('Unknown bundle document in reference: ' . $reference);
                }
                $targetPath = $this->bundledPaths[$name];
                $pointer = $parts === [] ? '' : '/' . implode('/', $parts);

                return [$targetPath === $documentPath ? '' : str_replace('%', '%25', $targetPath), $pointer];
            }
            if (isset($this->bundledNames[$documentPath])) {
                return [str_replace('%', '%25', $this->rootPath), $decoded];
            }
        }
        if ($filePart !== '' && $this->isBundle) {
            throw new ReferenceResolutionException('External references in bundled specifications are not supported: ' . $reference);
        }

        if ($filePart !== '' && preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $filePart) === 1
            && preg_match('/^[A-Za-z]:[\\\\\/]/', $filePart) !== 1
        ) {
            throw new ReferenceResolutionException(
                sprintf(
                    'Unsupported URI reference "%s" at %s. Only local filesystem references are supported.',
                    $reference,
                    $this->formatLocation($documentPath, $location),
                ),
            );
        }

        if (str_contains($filePart, '?')) {
            throw new ReferenceResolutionException(
                sprintf('Unsupported query string in reference "%s" at %s.', $reference, $this->formatLocation($documentPath, $location)),
            );
        }

        if ($fragment !== '' && $fragment[0] !== '/') {
            throw new ReferenceResolutionException(
                sprintf('Invalid JSON Pointer fragment in reference "%s": fragments must be empty or begin with "/".', $reference),
            );
        }

        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) === 1) {
            throw new ReferenceResolutionException(
                sprintf('Invalid percent-encoding in JSON Pointer fragment for reference "%s".', $reference),
            );
        }

        return [$filePart, rawurldecode($fragment)];
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return mixed
     */
    /**
     * @return array<string, mixed>
     */
    private function loadDocument(string $path): array
    {
        if (!isset($this->documentCache[$path])) {
            $this->documentCache[$path] = $this->parseDocument($path);
        }

        if ($path !== $this->rootPath
            && preg_match('/^3\.2\.\d+$/', (string) ($this->rootDocument[OpenApi::OPENAPI] ?? '')) === 1
            && array_key_exists('$self', $this->documentCache[$path])
        ) {
            throw new ReferenceResolutionException(sprintf('OpenAPI 3.2 $self is not supported in referenced document "%s".', $path));
        }

        return $this->documentCache[$path];
    }

    private function discriminatorReference(string $reference, string $documentPath): string
    {
        $document = $this->loadDocument($documentPath);
        if (isset($document[OpenApi::COMPONENTS][OpenApi::SCHEMAS][$reference])
            || (!str_contains($reference, '#') && !str_contains($reference, '/') && !str_contains($reference, '.'))
        ) {
            return SchemaReference::COMPONENT_SCHEMA_PREFIX . JsonPointer::encodeToken($reference);
        }

        return $reference;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function mergeImports(array $document): array
    {
        foreach ($this->imports as $category => $items) {
            foreach ($items as $name => $item) {
                if (isset($document[OpenApi::COMPONENTS][$category][$name])) {
                    continue;
                }

                $document[OpenApi::COMPONENTS][$category][$name] = $item;
            }
        }

        return $document;
    }

    private function canonicalPath(
        string $path,
        ?string $baseDirectory,
        bool $root = false,
    ): string {
        $candidate = DocumentPathResolver::candidatePath($path, $baseDirectory);
        if (isset($this->bundledNames[$candidate])) {
            return $candidate;
        }

        return $this->documentPathResolver->canonicalPath(
            $path,
            $baseDirectory,
            $this->rootDirectory !== '' ? $this->rootDirectory : null,
            $root,
        );
    }

    /**
     * @param list<string> $location
     */
    private function isRootComponentLocation(array $location, string $category, string $name): bool
    {
        return $location === [OpenApi::COMPONENTS, $category, $name];
    }

    /**
     * @param list<string> $location
     */
    private function formatLocation(string $documentPath, array $location): string
    {
        $pointer = implode('/', array_map(JsonPointer::encodeToken(...), $location));

        return $documentPath . '#/' . $pointer;
    }

    /** @param list<string> $location */
    private function recordSource(array $location, string $document, string $pointer): void
    {
        $outputPointer = $this->locationPointer($location);
        $this->sourceLocations->record($outputPointer, $document, $pointer);
    }

    /** @param list<string> $location */
    private function locationPointer(array $location): string
    {
        return '/' . implode('/', array_map(JsonPointer::encodeToken(...), $location));
    }

}

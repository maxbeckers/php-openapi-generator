<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Service;

use MaxBeckers\OpenApiGenerator\Support\FilePath;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Generator\ClientGenerator;
use MaxBeckers\OpenApiGenerator\Generator\ContractTestGenerator;
use MaxBeckers\OpenApiGenerator\Generator\ModelGenerator;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\OperationContextBuilder;
use MaxBeckers\OpenApiGenerator\Generator\OperationFilter;
use MaxBeckers\OpenApiGenerator\Generator\OperationSecurityMetadataGenerator;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Generator\SchemaResolver;
use MaxBeckers\OpenApiGenerator\Generator\ServerGenerator;
use MaxBeckers\OpenApiGenerator\Generator\TemplateEngine;
use MaxBeckers\OpenApiGenerator\Generator\WebhookGenerator;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Plugin\Builtin\SensitivePlugin;
use MaxBeckers\OpenApiGenerator\Plugin\Builtin\TrimPlugin;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\PreflightValidator;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Orchestrates the full generation pipeline:
 *
 * 1. Load the OpenAPI spec.
 * 2. Apply operation filters.
 * 3. Resolve & classify schemas.
 * 4. Build generation contexts.
 * 5. Generate code via ModelGenerator.
 * 6. Write files via FileWriter.
 */
readonly class OpenApiService
{
    public function __construct(
        private OpenApiLoader $loader,
        private FileWriter $fileWriter,
    ) {
    }

    /**
     * Run the full generation pipeline.
     *
     * @param string $configDir absolute directory containing the config file
     *                          (used to resolve relative paths in the config)
     */
    public function generate(GeneratorConfig $config, string $configDir, bool $adopt = false): DiagnosticBag
    {
        $diagnostics = new DiagnosticBag();
        $files = $this->prepare($config, $configDir, $diagnostics);
        if ($diagnostics->hasErrors()) {
            throw new ValidationException($diagnostics);
        }
        $outputDir = FilePath::resolve($config->outputDir, $configDir);
        $this->fileWriter->writeAll($outputDir, $files, $adopt);

        return $diagnostics;
    }

    /**
     * Exercise the same preparation pipeline without creating output files.
     * Unexpected implementation/plugin exceptions deliberately propagate.
     */
    public function validate(GeneratorConfig $config, string $configDir): DiagnosticBag
    {
        $diagnostics = new DiagnosticBag();
        $this->prepare($config, $configDir, $diagnostics);

        return $diagnostics;
    }

    /**
     * @return array{DiagnosticBag, list<string>}
     */
    public function check(GeneratorConfig $config, string $configDir): array
    {
        $diagnostics = new DiagnosticBag();
        $files = $this->prepare($config, $configDir, $diagnostics);
        if ($diagnostics->hasErrors()) {
            return [$diagnostics, []];
        }

        return [$diagnostics, $this->fileWriter->check(FilePath::resolve($config->outputDir, $configDir), $files)];
    }

    /** @return array<string, string> */
    private function prepare(GeneratorConfig $config, string $configDir, DiagnosticBag $diagnostics): array
    {
        $validator = new PreflightValidator();
        $validator->validateConfig($config, $diagnostics);
        $specFile = FilePath::resolve($config->specFile, $configDir);
        $spec = $this->loader->inspectFile($specFile, $diagnostics, $config->allowNullableObjectIntersection);
        if ($spec === null) {
            return [];
        }
        $generationMeta = [
            'generatedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'openapiVersion' => $spec->openapi !== '' ? $spec->openapi : null,
            'apiVersion' => $spec->info->version !== '' ? $spec->info->version : null,
            'generatorVersion' => $this->resolveGeneratorVersion(),
        ];

        if (
            !empty($config->includeTags) || !empty($config->excludeTags)
            || !empty($config->includeOperationIds) || !empty($config->excludeOperationIds)
            || !empty($config->includePaths) || !empty($config->excludePaths)
        ) {
            $filter = new OperationFilter();
            $spec = $filter->filter(
                $spec,
                $config->includeTags,
                $config->excludeTags,
                $config->includeOperationIds,
                $config->excludeOperationIds,
                $config->includePaths,
                $config->excludePaths,
            );
        }

        $this->enableRequiredCompatibility($spec, $config);
        $validator->validateSpec($spec, $this->loader->inspectedDocument(), $config, $diagnostics, $this->loader->sourceLocation(...));
        $this->loader->annotateBundleDiagnostics($diagnostics);
        if ($diagnostics->hasErrors()) {
            return [];
        }

        $naming = new NamingStrategy($config);
        $resolver = new SchemaResolver($naming);
        $templateBasePath = $this->findTemplatesDir();
        $templateEngine = new TemplateEngine($templateBasePath, $config->phpVersion, [
            'generationMeta' => $generationMeta,
        ]);

        $modelGenerator = new ModelGenerator($config, $naming, $resolver, $templateEngine);

        if (!$config->disableBuiltinPlugins) {
            $modelGenerator->addPropertyPlugin(new TrimPlugin());
            $modelGenerator->addPropertyPlugin(new SensitivePlugin());
        }

        foreach ($config->getPropertyPlugins() as $plugin) {
            $modelGenerator->addPropertyPlugin($plugin);
        }
        foreach ($config->getSchemaPlugins() as $plugin) {
            $modelGenerator->addSchemaPlugin($plugin);
        }

        $this->hoistInlineResponseUnions($spec, new ResponseRepresentationRules($config->jsonResponseMediaTypes));
        $this->hoistSimpleInlineResponses($spec, $config);
        $kinds = $resolver->resolve($spec->components);

        $contexts = $modelGenerator->buildContexts(
            $spec->components,
            $kinds,
            $this->responseUnionRoots($spec),
        );

        $files = [];
        $filePaths = [];
        $symbols = [];
        foreach ($contexts as $context) {
            if ($modelGenerator->canGenerate($context)) {
                $this->addSymbol($symbols, $context->schema->namespace . '\\' . $context->schema->className, $diagnostics);
                $generated = $modelGenerator->generate($context);
                foreach ($generated as $path => $content) {
                    $this->addFile($files, $filePaths, $path, $content, $diagnostics);
                }
            }
        }
        $hasOptionalProperties = false;
        if ($config->propertyPresenceMode === PropertyPresenceMode::Sentinel) {
            foreach ($contexts as $context) {
                foreach ($context->schema->properties as $property) {
                    if (!$property->required) {
                        $hasOptionalProperties = true;
                        break 2;
                    }
                }
            }
        }
        $hasNullableDeepObjectParameter = false;
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->parameters as $parameter) {
                if ($this->isNullableDeepObjectParameter($parameter)) {
                    $hasNullableDeepObjectParameter = true;
                    break 2;
                }
            }
            foreach ($pathItem->getOperations() as $operation) {
                foreach ($operation->parameters as $parameter) {
                    if ($this->isNullableDeepObjectParameter($parameter)) {
                        $hasNullableDeepObjectParameter = true;
                        break 3;
                    }
                }
            }
        }
        if (($config->propertyPresenceMode === PropertyPresenceMode::Sentinel && $hasOptionalProperties)
            || $hasNullableDeepObjectParameter
        ) {
            $this->addSymbol(
                $symbols,
                $naming->modelNamespace() . '\\UnsetValue',
                $diagnostics,
            );
            foreach ($modelGenerator->generateUnsetValue() as $path => $content) {
                $this->addFile($files, $filePaths, $path, $content, $diagnostics);
            }
        }

        if ($config->generationTarget !== GenerationTarget::Server
            || $config->apiOutputDir !== ''
            || $config->apiNamespace !== ''
            || $config->generateContractTests
            || $spec->webhooks !== []
        ) {
            $opBuilder = new OperationContextBuilder($config, $naming, $resolver);
            $groups = $opBuilder->build($spec);
            foreach ($groups as $group) {
                $suffixes = $config->generationTarget === GenerationTarget::Client ? ['Client', 'ClientInterface'] : ['Interface'];
                if ($config->generationTarget === GenerationTarget::Server && in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)) {
                    $suffixes[] = 'Controller';
                    if ($config->frameworkTarget->value === 'laravel') {
                        $suffixes[] = 'Routes';
                    }
                }
                foreach ($suffixes as $suffix) {
                    $this->addSymbol($symbols, $group->namespace . '\\' . $group->className . $suffix, $diagnostics);
                }
            }
            if ($config->typedResponses && isset($groups[0])) {
                $this->addSymbol($symbols, $groups[0]->namespace . '\\ApiResponse', $diagnostics);
            }
            if ($config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Psr15 && isset($groups[0])) {
                $this->addSymbol($symbols, $groups[0]->namespace . '\\Psr15Router', $diagnostics);
            }
            $webhooks = $opBuilder->buildWebhooks($spec);
            if ($webhooks !== null) {
                $webhookInterface = $config->generationTarget === GenerationTarget::Server
                    ? $webhooks->providerInterfaceName
                    : $webhooks->handlerInterfaceName;
                $this->addSymbol($symbols, $webhooks->namespace . '\\' . $webhookInterface, $diagnostics);
            }
            if ($config->generationTarget === GenerationTarget::Client && isset($groups[0])) {
                if ($groups[0]->allSecuritySchemes !== []) {
                    $this->addSymbol($symbols, $groups[0]->namespace . '\\ApiCredentials', $diagnostics);
                }
                $hasErrorAlternatives = false;
                foreach ($groups as $group) {
                    foreach ($group->operations as $operation) {
                        $hasErrorAlternatives = $hasErrorAlternatives || $operation->hasErrorAlternatives();
                    }
                }
                if ($config->typedErrorResponses || $hasErrorAlternatives) {
                    $this->addSymbol($symbols, $groups[0]->namespace . '\\Exception\\ApiException', $diagnostics);
                }
                if ($config->typedErrorResponses) {
                    $exceptionClasses = [];
                    foreach ($groups as $group) {
                        foreach ($group->operations as $operation) {
                            $exceptionClasses += $operation->errorExceptionClasses();
                        }
                    }
                    foreach ($exceptionClasses as $class) {
                        $this->addSymbol($symbols, $groups[0]->namespace . '\\Exception\\' . $class, $diagnostics);
                    }
                }
            }

            if ($config->generationTarget === GenerationTarget::Server) {
                $serverGen = new ServerGenerator($config, $templateEngine);
                foreach ($serverGen->generate($groups) as $path => $content) {
                    $this->addFile($files, $filePaths, $path, $content, $diagnostics);
                }
            } else {
                $clientGen = new ClientGenerator($config, $templateEngine);
                foreach ($clientGen->generate($groups) as $path => $content) {
                    $this->addFile($files, $filePaths, $path, $content, $diagnostics);
                }
            }
            if ($webhooks !== null) {
                $webhookGen = new WebhookGenerator($config, $templateEngine);
                foreach ($webhookGen->generate($webhooks) as $path => $content) {
                    $this->addFile($files, $filePaths, $path, $content, $diagnostics);
                }
            }
            $metadataNamespace = $groups[0]->namespace ?? $webhooks?->namespace;
            if ($metadataNamespace !== null) {
                $this->addSymbol($symbols, $metadataNamespace . '\\OperationSecurityMetadata', $diagnostics);
                $metadataGenerator = new OperationSecurityMetadataGenerator($config, $templateEngine);
                foreach ($metadataGenerator->generate($spec, $metadataNamespace) as $path => $content) {
                    $this->addFile($files, $filePaths, $path, $content, $diagnostics);
                }
            }
            if ($config->generateContractTests) {
                foreach ($groups as $group) {
                    $this->addSymbol(
                        $symbols,
                        $config->contractTestNamespace . '\\' . $group->className . 'ContractTest',
                        $diagnostics,
                    );
                }
                $contractTestGenerator = new ContractTestGenerator($config, $templateEngine);
                foreach ($contractTestGenerator->generate($groups) as $path => $content) {
                    $this->addFile($files, $filePaths, $path, $content, $diagnostics);
                }
            }
        }

        return $files;
    }

    private function enableRequiredCompatibility(
        OpenApiSpec $spec,
        GeneratorConfig $config,
    ): void {
        $isSymfonyClient = $config->generationTarget === GenerationTarget::Client
            && $config->httpClient === HttpClientAdapter::SymfonyHttpClient;
        $isSymfonyServer = $config->generationTarget === GenerationTarget::Server
            && $config->frameworkTarget === FrameworkTarget::Symfony;
        $enabled = ($config->generationTarget === GenerationTarget::Client && $config->autoEnableClientCompatibility)
            || ($config->generationTarget === GenerationTarget::Server && $config->autoEnableServerCompatibility
                && in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15], true))
            || ($config->autoEnableSymfonyCompatibility && ($isSymfonyClient || $isSymfonyServer));
        if (!$enabled) {
            return;
        }

        $hasMultipart = false;
        $needsTypedResponses = false;
        $inferredJsonMediaTypes = [];
        $responseRules = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                $hasMultipart = $hasMultipart
                    || isset($operation->requestBody?->content['multipart/form-data']);
                foreach ($operation->responses as $status => $response) {
                    $needsTypedResponses = $needsTypedResponses
                        || count($response->content) > 1
                        || ($response->headers !== []);
                    foreach ($response->content as $mediaType => $_) {
                        if ($responseRules->isInferredObjectJson((string) $mediaType)) {
                            $normalizedType = $responseRules->normalize((string) $mediaType);
                            $inferredJsonMediaTypes[$normalizedType] = true;
                        }
                        $needsTypedResponses = $needsTypedResponses
                            || $responseRules->kind((string) $mediaType) === 'stream'
                            || ($config->generationTarget === GenerationTarget::Server
                                && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                                && $responseRules->kind((string) $mediaType) !== 'json')
                            || ($config->generationTarget === GenerationTarget::Server
                                && preg_match('/^2[0-9]{2}$/', (string) $status) === 1
                                && $responseRules->kind((string) $mediaType) !== 'json');
                    }
                }
            }
        }

        foreach (array_keys($inferredJsonMediaTypes) as $mediaType) {
            if (!in_array($mediaType, $config->jsonResponseMediaTypes, true)) {
                $config->jsonResponseMediaTypes[] = $mediaType;
            }
        }
        if ($hasMultipart) {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->enumUnknownDefault = EnumUnknownDefault::Throw;
            $config->assumeJsonMultipartNullableScalars = true;
            $config->assumeJsonMultipartNullableUnions = true;
            $config->assumeBracketedMultipartObjects = true;
            if ($config->generationTarget === GenerationTarget::Client
                || in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)
            ) {
                $config->symfonyRawMultipart = true;
            }
            if ($config->generationTarget === GenerationTarget::Client) {
                $config->validateClientRequest = true;
                $config->validateClientResponse = true;
            } else {
                $config->validateServerRequest = true;
                $config->validateServerResponse = true;
            }
        }

        if ($needsTypedResponses && !$config->typedResponses) {
            $config->typedResponses = true;
        }
    }

    private function hoistSimpleInlineResponses(OpenApiSpec $spec, GeneratorConfig $config): void
    {
        if (!$config->typedResponses || ($config->generationTarget === GenerationTarget::Server
                && ($config->frameworkTarget !== FrameworkTarget::Symfony || !$config->generateToArray))
            || ($config->generationTarget === GenerationTarget::Client && !$config->generateFromArray)
        ) {
            return;
        }

        $rules = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
        foreach ($spec->paths as $path => $pathItem) {
            foreach ($pathItem->getOperations() as $method => $operation) {
                foreach ($operation->responses as $status => $response) {
                    if ($method === 'head' || in_array((string) $status, ['204', '205'], true)
                        || !$rules->hasSingleBodySuccess($operation, (string) $status)
                        || count($response->content) !== 1
                        || ($operation->responses['default']->content ?? []) !== []
                    ) {
                        continue;
                    }
                    $type = (string) array_key_first($response->content);
                    $media = $response->content[$type];
                    $schema = $media->schema;
                    if ($rules->kind($type) !== 'json' || $schema === null
                        || $schema->type !== 'object' || $schema->additionalProperties !== false
                        || !$this->isSimpleInlineResponseSchema($schema)
                    ) {
                        continue;
                    }

                    $base = preg_replace(
                        '/[^a-zA-Z0-9_]+/',
                        '_',
                        ($operation->operationId ?? $method . ' ' . $path) . '_response_' . $status . '_' . $type,
                    );
                    $name = $base;
                    $suffix = 2;
                    while (isset($spec->components->schemas[$name])) {
                        $name = $base . '_' . $suffix++;
                    }
                    $spec->components->schemas[$name] = $schema;
                    $reference = new Schema();
                    $reference->ref = SchemaReference::COMPONENT_SCHEMA_PREFIX . $name;
                    $media->schema = $reference;
                }
            }
        }
    }

    private function isSimpleInlineResponseSchema(Schema $schema): bool
    {
        if ($schema->ref !== null || $schema->nullable || !in_array($schema->types, [[], [$schema->type]], true)
            || $schema->allOf !== [] || $schema->oneOf !== [] || $schema->anyOf !== []
            || $schema->not !== null || $schema->if !== null || $schema->then !== null || $schema->else !== null
            || $schema->discriminator !== null || $schema->additionalProperties instanceof Schema
            || $schema->propertyNames !== null || $schema->minProperties !== null || $schema->maxProperties !== null
            || $schema->enum !== null || $schema->hasConst || $schema->hasDefault || $schema->readOnly || $schema->writeOnly
            || $schema->format !== null || $schema->openScalarObject || $schema->requiredPropertyUnion
        ) {
            return false;
        }
        if ($schema->type === 'object') {
            if (array_diff($schema->required, array_keys($schema->properties)) !== []) {
                return false;
            }
            foreach ($schema->properties as $name => $property) {
                if (!in_array($property->type, ['string', 'integer', 'number', 'boolean'], true)
                    || !in_array($name, $schema->required, true)
                    || !$this->isSimpleInlineResponseSchema($property)
                ) {
                    return false;
                }
            }

            return true;
        }

        return in_array($schema->type, ['string', 'integer', 'number', 'boolean'], true);
    }

    private function hoistInlineResponseUnions(OpenApiSpec $spec, ResponseRepresentationRules $responseRepresentation): void
    {
        foreach ($spec->paths as $path => $pathItem) {
            foreach ($pathItem->getOperations() as $method => $operation) {
                foreach ($operation->responses as $status => $response) {
                    if (!$responseRepresentation->hasSingleBodySuccess($operation, (string) $status)
                        || !$responseRepresentation->supportsClientSuccessModelAlternatives($response, $spec->components)
                    ) {
                        continue;
                    }
                    foreach ($response->content as $type => $media) {
                        $schema = $media->schema;
                        if ($responseRepresentation->kind((string) $type) !== 'json'
                            || $schema === null
                            || (!$responseRepresentation->isInlineObjectReferenceUnion($schema, $spec->components)
                                && !$responseRepresentation->isArrayObjectUnion($schema, $spec->components))
                        ) {
                            continue;
                        }
                        $base = preg_replace(
                            '/[^a-zA-Z0-9_]+/',
                            '_',
                            ($operation->operationId ?? $method . ' ' . $path) . '_response_' . $status . '_' . $type,
                        );
                        $name = $base;
                        $suffix = 2;
                        while (isset($spec->components->schemas[$name])) {
                            $name = $base . '_' . $suffix++;
                        }
                        $union = clone $schema;
                        $union->type = null;
                        $union->types = [];
                        $union->discriminator = null;
                        $spec->components->schemas[$name] = $union;
                        $reference = new Schema();
                        $reference->ref = SchemaReference::COMPONENT_SCHEMA_PREFIX . $name;
                        $media->schema = $reference;
                    }
                }
            }
        }
    }

    /** @return array<string, true> */
    private function responseUnionRoots(OpenApiSpec $spec): array
    {
        $roots = [];
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                foreach ($operation->responses as $response) {
                    foreach ($response->content as $mediaType) {
                        $reference = $mediaType->schema?->ref;
                        if ($reference === null || !SchemaReference::isComponentSchema($reference)) {
                            continue;
                        }
                        $name = SchemaReference::componentName($reference);
                        $roots[$name] = true;
                    }
                }
            }
        }

        return $roots;
    }

    private function isNullableDeepObjectParameter(\MaxBeckers\OpenApiGenerator\Spec\Parameter $parameter): bool
    {
        $schema = $parameter->schema;

        return $parameter->in === 'query'
            && ($parameter->style ?? 'form') === 'deepObject'
            && !$parameter->required
            && $schema !== null
            && $schema->hasType('object')
            && $schema->hasType('null')
            && $schema->additionalProperties instanceof \MaxBeckers\OpenApiGenerator\Spec\Schema
            && $schema->additionalProperties->type === 'string';
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $filePaths
     */
    private function addFile(array &$files, array &$filePaths, string $path, string $content, DiagnosticBag $diagnostics): void
    {
        $key = strtolower(str_replace('\\', '/', $path));
        if (isset($filePaths[$key])) {
            $diagnostics->add(new Diagnostic(
                'name.file-collision',
                Diagnostic::ERROR,
                '',
                'Generated output paths collide: ' . $filePaths[$key] . ' and ' . $path . '.',
                'Use distinct model/API output directories and names.',
            ));
        }
        $filePaths[$key] = $path;
        $files[$path] = $content;
    }

    /** @param array<string, string> $symbols */
    private function addSymbol(array &$symbols, string $name, DiagnosticBag $diagnostics): void
    {
        $key = strtolower(ltrim($name, '\\'));
        if (isset($symbols[$key])) {
            $diagnostics->add(new Diagnostic(
                'name.symbol-collision',
                Diagnostic::ERROR,
                '',
                'Generated PHP symbols collide: ' . $symbols[$key] . ' and ' . $name . '.',
                'Use distinct namespaces or generated class names.',
            ));
        }
        $symbols[$key] = $name;
    }

    /**
     * Remove owned, unmodified generated files in the configured output directory.
     */
    public function clean(GeneratorConfig $config, string $configDir): void
    {
        $outputDir = FilePath::resolve($config->outputDir, $configDir);
        $this->fileWriter->clean($outputDir);
    }


    private function findTemplatesDir(): string
    {
        $candidates = [
            __DIR__ . '/../../templates',
            __DIR__ . '/../../../templates',
        ];

        foreach ($candidates as $candidate) {
            $real = realpath($candidate);
            if ($real !== false && is_dir($real)) {
                return $real;
            }
        }

        throw new RuntimeException('Could not locate the templates/ directory.');
    }

    private function resolveGeneratorVersion(): ?string
    {
        if (!class_exists(\Composer\InstalledVersions::class)) {
            return null;
        }

        if (!\Composer\InstalledVersions::isInstalled('maxbeckers/php-openapi-generator')) {
            return null;
        }

        return \Composer\InstalledVersions::getPrettyVersion('maxbeckers/php-openapi-generator');
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\DistinctJsonValueRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartJsonRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartSchemaRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\SchemaFeatureInspector;

/**
 * Everything a spec check needs: the parsed and raw document, the configuration and the reporter.
 */
final readonly class SpecValidationContext
{
    private const OPENAPI_30_PATTERN = '/^3\.0\.\d+$/';

    public NamingStrategy $naming;
    public TargetProfile $target;
    public ResponseRepresentationRules $responseRules;
    public MultipartSchemaRules $multipartSchemas;
    public MultipartJsonRules $multipartJson;
    public DistinctJsonValueRules $distinctJson;
    public bool $supportsOpenApi30Nullable;
    /** @var array<string, mixed> */
    public array $componentSchemas;
    private SchemaFeatureInspector $features;

    /** @param array<string, mixed> $raw */
    public function __construct(
        public OpenApiSpec $spec,
        public array $raw,
        public GeneratorConfig $config,
        public DiagnosticReporter $reporter,
    ) {
        $this->naming = new NamingStrategy($config);
        $this->target = new TargetProfile($config);
        $this->responseRules = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
        $this->supportsOpenApi30Nullable = preg_match(self::OPENAPI_30_PATTERN, $spec->openapi) === 1;
        $this->multipartSchemas = new MultipartSchemaRules();
        $this->multipartJson = new MultipartJsonRules($this->supportsOpenApi30Nullable, $this->multipartSchemas);
        $this->distinctJson = new DistinctJsonValueRules($this->multipartSchemas);
        $this->componentSchemas = $raw[OpenApi::COMPONENTS][OpenApi::SCHEMAS] ?? [];
        $this->features = new SchemaFeatureInspector(
            $this->supportsOpenApi30Nullable,
            $this->componentSchemas,
            $config->validationStrategy === ValidationStrategy::NativeMethod,
        );
    }

    /** @return array<string, mixed> */
    public function nodeAt(string $pointer): array
    {
        return RawNode::nodeAt($this->raw, $pointer);
    }

    /** @return iterable<OperationScope> */
    public function operations(): iterable
    {
        foreach ($this->spec->paths as $path => $item) {
            foreach ($item->getOperations() as $method => $operation) {
                $raw = $this->raw[OpenApi::PATHS][$path][$method] ?? [];
                yield new OperationScope(
                    $path,
                    $method,
                    $operation,
                    Diagnostic::append('/paths', $path) . '/' . $method,
                    is_array($raw) ? $raw : [],
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    public function checkFeatures(array $node, string $pointer, bool $isSchema = false): void
    {
        $this->features->checkFeatures($node, $pointer, $this->reporter, $isSchema);
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

/**
 * Materializes scalar and array allOf constraints and repeated object
 * properties where their conjunction has a faithful schema representation.
 */
final class SchemaIntersectionResolver
{
    /** @var array<int, true> */
    private array $visitedSchemas = [];

    private readonly ObjectIntersectionResolver $objectIntersections;
    private readonly CompositionIntersectionResolver $compositionIntersections;
    private readonly ScalarIntersectionResolver $scalarIntersections;

    public function __construct()
    {
        $this->objectIntersections = new ObjectIntersectionResolver(
            function (Schema $schema, Components $components, string $openapi): void {
                $this->resolveSchema($schema, $components, $openapi);
            },
        );
        $this->compositionIntersections = new CompositionIntersectionResolver(
            function (Schema $schema, Components $components, string $openapi): void {
                $this->resolveSchema($schema, $components, $openapi);
            },
        );
        $this->scalarIntersections = new ScalarIntersectionResolver(
            function (Schema $schema, Components $components, string $openapi): void {
                $this->resolveSchema($schema, $components, $openapi);
            },
            $this->objectIntersections,
        );
    }

    public function resolve(OpenApiSpec $spec): void
    {
        $this->visitedSchemas = [];
        foreach ($spec->components->schemas as $schema) {
            $this->resolveSchema($schema, $spec->components, $spec->openapi);
        }

        foreach ([...$spec->paths, ...$spec->webhooks] as $path) {
            foreach ($path->parameters as $parameter) {
                if ($parameter->schema !== null) {
                    $this->resolveSchema($parameter->schema, $spec->components, $spec->openapi);
                }
            }
            foreach ($path->getOperations() as $operation) {
                foreach ($operation->parameters as $parameter) {
                    if ($parameter->schema !== null) {
                        $this->resolveSchema($parameter->schema, $spec->components, $spec->openapi);
                    }
                }
                if ($operation->requestBody !== null) {
                    foreach ($operation->requestBody->content as $mediaType) {
                        if ($mediaType->schema !== null) {
                            $this->resolveSchema($mediaType->schema, $spec->components, $spec->openapi);
                        }
                    }
                }
                foreach ($operation->responses as $response) {
                    foreach ($response->content as $mediaType) {
                        if ($mediaType->schema !== null) {
                            $this->resolveSchema($mediaType->schema, $spec->components, $spec->openapi);
                        }
                    }
                }
            }
        }
    }

    private function resolveSchema(Schema $schema, Components $components, string $openapi): void
    {
        $id = spl_object_id($schema);
        if (isset($this->visitedSchemas[$id])) {
            return;
        }
        $this->visitedSchemas[$id] = true;

        foreach ($schema->properties as $property) {
            $this->resolveSchema($property, $components, $openapi);
            $this->objectIntersections->materializePropertyIntersection($property, $components);
        }
        if ($schema->items !== null) {
            $this->resolveSchema($schema->items, $components, $openapi);
        }
        if ($schema->additionalProperties instanceof Schema) {
            $this->resolveSchema($schema->additionalProperties, $components, $openapi);
        }
        foreach ([...$schema->allOf, ...$schema->oneOf, ...$schema->anyOf] as $member) {
            $this->resolveSchema($member, $components, $openapi);
        }
        foreach ([$schema->not, $schema->if, $schema->then, $schema->else] as $member) {
            if ($member !== null) {
                $this->resolveSchema($member, $components, $openapi);
            }
        }

        $this->compositionIntersections->distribute($schema, $components, $openapi);
        $this->scalarIntersections->reduceComposition($schema, $components, $openapi);

        if ($schema->allOf === []) {
            return;
        }

        $this->objectIntersections->mergePropertyIntersections($schema, $components, $openapi);
        $this->scalarIntersections->mergeAllOf($schema, $components, $openapi);
    }

}

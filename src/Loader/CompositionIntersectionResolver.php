<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use Closure;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final readonly class CompositionIntersectionResolver
{
    /**
     * @param Closure(Schema, Components, string): void $resolveSchema
     */
    public function __construct(private Closure $resolveSchema)
    {
    }

    public function distribute(Schema $schema, Components $components, string $openapi): void
    {
        if ($schema->oneOf !== [] || $schema->anyOf !== []) {
            return;
        }

        $composition = null;
        $intersections = [];
        foreach ($schema->allOf as $member) {
            if ($this->isCompositionOnlyWrapper($member)) {
                if ($composition !== null) {
                    return;
                }
                $composition = $member;
            } else {
                $intersections[] = $member;
            }
        }
        if ($composition === null) {
            return;
        }
        foreach ($intersections as $member) {
            if ($member->type !== OpenApi::TYPE_OBJECT && ($member->type !== null || $member->properties === [])) {
                return;
            }
        }

        $branches = $composition->oneOf !== [] ? $composition->oneOf : $composition->anyOf;
        if ($intersections !== []) {
            $branches = array_map(
                static function (Schema $branch) use ($intersections): Schema {
                    $intersection = new Schema();
                    $intersection->allOf = [$branch, ...$intersections];

                    return $intersection;
                },
                $branches,
            );
            foreach ($branches as $branch) {
                ($this->resolveSchema)($branch, $components, $openapi);
            }
        }

        $schema->oneOf = $composition->oneOf !== [] ? $branches : [];
        $schema->anyOf = $composition->anyOf !== [] ? $branches : [];
        $schema->description ??= $composition->description;
        $schema->deprecated = $schema->deprecated || $composition->deprecated;
        $schema->readOnly = $schema->readOnly || $composition->readOnly;
        $schema->writeOnly = $schema->writeOnly || $composition->writeOnly;
        $schema->default = $composition->hasDefault && !$schema->hasDefault ? $composition->default : $schema->default;
        $schema->hasDefault = $schema->hasDefault || $composition->hasDefault;
        $schema->example ??= $composition->example;
        $schema->extensions = array_replace($composition->extensions, $schema->extensions);
        $schema->allOf = [];
    }

    private function isCompositionOnlyWrapper(Schema $member): bool
    {
        return $member->ref === null && $member->allOf === []
            && (($member->oneOf !== []) !== ($member->anyOf !== []))
            && $member->type === null && $member->types === [] && $member->format === null
            && !$member->nullable && $member->enum === null && !$member->hasConst
            && $member->properties === [] && $member->required === []
            && $member->additionalProperties === null && $member->propertyNames === null
            && $member->items === null && $member->minProperties === null && $member->maxProperties === null
            && $member->minItems === null && $member->maxItems === null && !$member->uniqueItems
            && $member->minLength === null && $member->maxLength === null && $member->pattern === null
            && $member->patterns === [] && $member->minimum === null && $member->maximum === null
            && !$member->exclusiveMinimum && !$member->exclusiveMaximum && $member->multipleOf === null
            && $member->not === null && $member->if === null && $member->then === null && $member->else === null
            && $member->discriminator === null && !$member->openScalarObject && !$member->requiredPropertyUnion;
    }
}

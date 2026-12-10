<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use RuntimeException;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class PropertySchemaResolver
{
    public function __construct(private SchemaResolver $resolver)
    {
    }

    public function normalizeNullableModelReference(Schema $schema, Components $components): Schema
    {
        if (count($schema->anyOf) !== 2) {
            return $schema;
        }
        $outer = $this->withoutSchemaAnnotations($schema);
        $outer->anyOf = [];
        if ($outer != new Schema()) {
            return $schema;
        }
        $reference = null;
        $hasNull = false;
        foreach ($schema->anyOf as $branch) {
            $plain = $this->withoutSchemaAnnotations($branch);
            if ($plain->ref !== null) {
                $ref = $plain->ref;
                $plain->ref = null;
                $name = SchemaReference::lastSegment($ref);
                if ($reference !== null || $plain != new Schema()
                    || !isset($components->schemas[$name])
                    || !in_array($this->resolver->getKind($name), [SchemaKind::Object, SchemaKind::Enum], true)
                ) {
                    return $schema;
                }
                $reference = $ref;
            } else {
                $nullSchema = new Schema();
                $nullSchema->type = 'null';
                if ($hasNull || $plain != $nullSchema) {
                    return $schema;
                }
                $hasNull = true;
            }
        }
        if (!$hasNull || $reference === null) {
            return $schema;
        }
        $result = clone $schema;
        $result->anyOf = [];
        $result->ref = $reference;
        $result->nullable = true;

        return $result;
    }

    public function resolveAlias(Schema $schema, Components $components): Schema
    {
        $seen = [];
        while ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if ($this->resolver->getKind($name) !== SchemaKind::Alias) {
                break;
            }
            if (isset($seen[$name]) || !isset($components->schemas[$name])) {
                throw new RuntimeException('Unable to resolve property schema alias: ' . $schema->ref);
            }
            $seen[$name] = true;
            $target = clone $components->schemas[$name];
            $target->nullable = $target->nullable || $schema->nullable;
            $target->readOnly = $target->readOnly || $schema->readOnly;
            $target->writeOnly = $target->writeOnly || $schema->writeOnly;
            $target->deprecated = $target->deprecated || $schema->deprecated;
            $target->description = $schema->description ?? $target->description;
            $target->extensions = array_replace($target->extensions, $schema->extensions);
            if ($schema->hasDefault) {
                $target->default = $schema->default;
                $target->hasDefault = true;
            }
            $schema = $target;
        }

        return $schema;
    }

    private function withoutSchemaAnnotations(Schema $schema): Schema
    {
        $result = clone $schema;
        $result->description = null;
        $result->deprecated = false;
        $result->readOnly = false;
        $result->writeOnly = false;
        $result->default = null;
        $result->hasDefault = false;
        $result->example = null;
        $result->extensions = [];

        return $result;
    }
}

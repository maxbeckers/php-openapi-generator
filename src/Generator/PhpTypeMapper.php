<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class PhpTypeMapper
{
    public function __construct(
        private NamingStrategy $naming,
        private SchemaResolver $resolver,
        private GeneratorConfig $config,
    ) {
    }

    /**
     * @return array{string|null, string} format and wire-value type
     */
    public function parameterValueType(Schema $schema, Components $components): array
    {
        if ($schema->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            $kind = $this->resolver->getKind($refName);
            if ($kind === SchemaKind::Enum) {
                return [null, $this->naming->modelNamespace() . '\\' . $this->naming->generatedSchemaName($refName, $kind)];
            }
            $target = $components->schemas[$refName] ?? null;

            return $target !== null ? $this->parameterValueType($target, $components) : [null, 'string'];
        }

        if ($schema->type === OpenApi::TYPE_ARRAY) {
            return $schema->items !== null ? $this->parameterValueType($schema->items, $components) : [null, 'string'];
        }

        if ($schema->type === 'string' && in_array($schema->format, ['date', 'date-time'], true)) {
            return [$schema->format, $schema->format];
        }

        $types = $schema->types !== []
            ? array_values(array_filter($schema->types, static fn (string $type): bool => $type !== 'null'))
            : ($schema->type !== null ? [$schema->type] : []);
        if (count($types) > 1) {
            $valueTypes = array_map(static fn (string $type): string => match ($type) {
                'integer' => 'int',
                'number' => 'float',
                'boolean' => 'bool',
                'array', 'object' => 'array',
                default => 'string',
            }, $types);

            return [null, implode('|', array_values(array_unique($valueTypes)))];
        }

        return [null, match ($schema->type) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            default => 'string',
        }];
    }

    public function schemaToPhpType(Schema $schema, Components $components): string
    {
        if ($schema->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            $kind = $this->resolver->getKind($refName);

            if ($kind === SchemaKind::Alias) {
                $aliasSchema = $components->schemas[$refName] ?? null;
                if ($aliasSchema !== null) {
                    return $this->schemaToPhpType($aliasSchema, $components);
                }
            }

            return $this->naming->modelNamespace() . '\\' . $this->naming->generatedSchemaName($refName, $kind);
        }

        $types = $schema->types !== []
            ? array_values(array_filter($schema->types, static fn (string $type): bool => $type !== 'null'))
            : ($schema->type !== null ? [$schema->type] : []);
        if (count($types) > 1) {
            $phpTypes = array_map(static fn (string $type): string => match ($type) {
                'integer' => 'int',
                'number' => 'float',
                'boolean' => 'bool',
                'array', 'object' => 'array',
                'null' => 'null',
                default => 'string',
            }, $types);

            return implode('|', array_values(array_unique($phpTypes)));
        }

        if ($schema->type === OpenApi::TYPE_ARRAY) {
            return $schema->items !== null
                ? $this->schemaToPhpType($schema->items, $components) . '[]'
                : 'array';
        }

        return match ($schema->type) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'string' => 'string',
            'null' => 'null',
            default => 'mixed',
        };
    }

    public function modelPhpType(Schema $schema, ImportManager $imports, Components $components): string
    {
        if ($schema->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            $kind = $this->resolver->getKind($refName);
            $fqcn = $this->naming->modelNamespace() . '\\' . $this->naming->generatedSchemaName($refName, $kind);

            return $imports->add($fqcn);
        }

        $types = $schema->types !== []
            ? array_values(array_filter($schema->types, static fn (string $type): bool => $type !== 'null'))
            : ($schema->type !== null ? [$schema->type] : []);
        if (count($types) > 1) {
            $phpTypes = [];
            foreach ($types as $type) {
                $phpTypes[] = $this->modelSinglePhpType($type, $schema, $imports, $components);
            }

            return implode('|', array_values(array_unique($phpTypes)));
        }

        if ($schema->type === OpenApi::TYPE_ARRAY) {
            return $schema->items !== null
                ? $this->modelPhpType($schema->items, $imports, $components) . '[]'
                : 'array';
        }

        if ($schema->type === OpenApi::TYPE_OBJECT || $schema->properties !== []) {
            return 'array';
        }

        if ($schema->format !== null && isset($this->config->model->typeMapping[$schema->format])) {
            return $this->config->model->typeMapping[$schema->format];
        }

        return match ($schema->type) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'null' => 'null',
            'string' => $this->modelStringType($schema),
            default => 'mixed',
        };
    }

    public function isNullableSchema(Schema $schema, Components $components): bool
    {
        if ($schema->nullable) {
            return true;
        }
        if ($schema->ref === null) {
            return false;
        }

        $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;

        return $target !== null && $target->nullable;
    }

    public function isEnumType(string $type, Components $components): bool
    {
        if (!str_contains($type, '\\')) {
            return false;
        }

        $shortName = substr($type, (int) strrpos($type, '\\') + 1);
        foreach ($components->schemas as $name => $schema) {
            if ($this->resolver->getKind((string) $name) === SchemaKind::Enum
                && $this->naming->generatedSchemaName((string) $name, SchemaKind::Enum) === $shortName
            ) {
                return true;
            }
        }

        return false;
    }

    private function modelSinglePhpType(
        string $type,
        Schema $schema,
        ImportManager $imports,
        Components $components,
    ): string {
        if ($type === OpenApi::TYPE_ARRAY && $schema->items !== null) {
            $this->modelPhpType($schema->items, $imports, $components);
        }

        if ($type === 'string') {
            if ($schema->format !== null && isset($this->config->model->typeMapping[$schema->format])) {
                return $this->config->model->typeMapping[$schema->format];
            }

            return $this->modelStringType($schema);
        }

        return match ($type) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'object', 'array' => 'array',
            'null' => 'null',
            default => 'mixed',
        };
    }

    private function modelStringType(Schema $schema): string
    {
        return match ($schema->format) {
            'date-time', 'date-time-only' => '\\' . ltrim($this->config->model->dateTimeClass, '\\'),
            'date' => '\\' . ltrim($this->config->model->dateClass, '\\'),
            default => 'string',
        };
    }
}

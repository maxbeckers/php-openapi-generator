<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Spec;

class Schema
{
    public const REFERENCE_ANNOTATIONS = [
        OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED, OpenApi::READ_ONLY, OpenApi::WRITE_ONLY, '$comment',
    ];

    // Core type
    public ?string $type = null;
    /** @var list<string> Members of the OpenAPI type keyword, including null when explicitly declared. */
    public array $types = [];
    public ?string $format = null;
    public ?string $ref = null;        // resolved from $ref
    public ?string $description = null;
    public bool $nullable = false;
    public bool $deprecated = false;
    public bool $readOnly = false;
    public bool $writeOnly = false;
    public mixed $default = null;
    public bool $hasDefault = false;
    public mixed $const = null;
    public bool $hasConst = false;
    public mixed $example = null;

    // Object
    /** @var array<string, Schema> */
    public array $properties = [];
    /** @var string[] */
    public array $required = [];
    public Schema|bool|null $additionalProperties = null;
    public ?Schema $propertyNames = null;
    public bool $openScalarObject = false;
    public ?int $minProperties = null;
    public ?int $maxProperties = null;

    // Array
    public ?Schema $items = null;
    public ?int $minItems = null;
    public ?int $maxItems = null;
    public bool $uniqueItems = false;

    // String constraints
    public ?int $minLength = null;
    public ?int $maxLength = null;
    public ?string $pattern = null;
    /** @var list<string> Conjunctive patterns accumulated from schema intersections. */
    public array $patterns = [];

    // Numeric constraints
    public int|float|null $minimum = null;
    public int|float|null $maximum = null;
    public bool $exclusiveMinimum = false;
    public bool $exclusiveMaximum = false;
    public int|float|null $multipleOf = null;

    // Enum
    /** @var mixed[]|null */
    public ?array $enum = null;

    // Composition
    /** @var Schema[] */
    public array $allOf = [];
    /** @var Schema[] */
    public array $oneOf = [];
    /** @var Schema[] */
    public array $anyOf = [];
    public bool $requiredPropertyUnion = false;
    public ?Schema $not = null;
    public ?Schema $if = null;
    public ?Schema $then = null;
    public ?Schema $else = null;

    // Discriminator
    public ?Discriminator $discriminator = null;

    /** @var array<string, mixed> */
    public array $extensions = [];

    public function hasType(string $type): bool
    {
        return in_array($type, $this->types !== [] ? $this->types : ($this->type !== null ? [$this->type] : []), true);
    }
}

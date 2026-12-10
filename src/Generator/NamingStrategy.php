<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use InvalidArgumentException;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyNaming;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

/**
 * Derives PHP names (classes, interfaces, enums, properties) from OpenAPI names.
 *
 * Names are derived from OpenAPI identifiers, with schema overrides installed
 * by SchemaResolver after the complete schema set is known.
 */
class NamingStrategy
{
    /** PHP reserved words that cannot be used as identifiers. */
    private const RESERVED_WORDS = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
        'class', 'clone', OpenApi::CONST, 'continue', 'declare', OpenApi::DEFAULT, 'die', 'do',
        'echo', OpenApi::ELSE, 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach',
        'endif', 'endswitch', 'endwhile', OpenApi::ENUM, 'eval', 'exit', 'extends',
        'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto',
        OpenApi::IF, 'implements', 'include', 'include_once', 'instanceof', 'insteadof',
        'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print',
        'private', 'protected', 'public', 'readonly', 'require', 'require_once',
        'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use',
        'var', 'while', 'xor', 'yield',
    ];

    private const RESERVED_CLASS_NAMES = [
        'bool', 'false', 'float', 'int', 'iterable', 'mixed', 'never',
        'null', 'object', 'parent', 'self', 'string', 'true', 'void',
        '__class__', '__dir__', '__file__', '__function__', '__line__',
        '__method__', '__namespace__', '__property__', '__trait__', '__halt_compiler',
    ];

    /** @var array<string, string> */
    private array $resolvedSchemaNames = [];

    public function __construct(private readonly GeneratorConfig $config)
    {
    }

    // -------------------------------------------------------------------------
    // Class / enum / interface names
    // -------------------------------------------------------------------------

    /** Derive the PHP class name for an OAS schema named $schemaName. */
    public function className(string $schemaName): string
    {
        $name = $this->config->naming->classPrefix . $this->toPascalCase($schemaName) . $this->config->naming->classSuffix;
        $name = $this->ensureIdentifier($name, 'Schema');

        return $this->escapeClassName($name);
    }

    /** Derive the PHP enum name for an OAS schema named $schemaName. */
    public function enumName(string $schemaName): string
    {
        $name = $this->config->naming->classPrefix . $this->toPascalCase($schemaName) . $this->config->naming->enumSuffix;
        $name = $this->ensureIdentifier($name, 'Schema');

        return $this->escapeClassName($name);
    }

    /** Derive the PHP interface name for an OAS schema named $schemaName. */
    public function interfaceName(string $schemaName): string
    {
        $name = $this->config->naming->classPrefix . $this->toPascalCase($schemaName) . $this->config->naming->interfaceSuffix;
        $name = $this->ensureIdentifier($name, 'Schema');

        return $this->escapeClassName($name);
    }

    /**
     * Register the final PHP names for generated schemas after the complete
     * schema set (including hoisted inline schemas) is known.
     *
     * @param array<string, string> $names
     */
    public function setResolvedSchemaNames(array $names): void
    {
        $this->resolvedSchemaNames = $names;
    }

    public function generatedSchemaName(string $schemaName, SchemaKind $kind): string
    {
        if (isset($this->resolvedSchemaNames[$schemaName])) {
            return $this->resolvedSchemaNames[$schemaName];
        }

        return match ($kind) {
            SchemaKind::Enum => $this->enumName($schemaName),
            SchemaKind::Interface => $this->interfaceName($schemaName),
            default => $this->className($schemaName),
        };
    }

    /**
     * Derive the PHP class name for an inline (anonymous) object schema
     * that is a property of a parent class.
     *
     * e.g. parent="Pet", property="address" → "PetAddress"
     */
    public function inlineClassName(string $parentSchemaName, string $propertyName): string
    {
        return $this->className($parentSchemaName . ucfirst($this->toCamelCase($propertyName)));
    }

    /**
     * Derive a raw component-schema key for a hoisted inline object.
     *
     * @see inlineClassName()
     */
    public function inlineSchemaName(string $parentSchemaName, string $propertyName): string
    {
        return $parentSchemaName . ucfirst($this->toCamelCase($propertyName));
    }

    // -------------------------------------------------------------------------
    // Property names
    // -------------------------------------------------------------------------

    /** Derive the PHP property name for an OAS property with wire name $wireName. */
    public function propertyName(string $wireName): string
    {
        $name = match ($this->config->naming->propertyNaming) {
            PropertyNaming::CamelCase => $this->toCamelCase($wireName),
            PropertyNaming::SnakeCase => $this->toSnakeCase($wireName),
            PropertyNaming::Original => $wireName,
        };
        $name = $this->ensureIdentifier($name, 'value');
        if ($name === 'this') {
            return $name . $this->config->naming->reservedWordSuffix;
        }

        return $this->escapeReservedWord($name);
    }

    /**
     * Resolve PHP property names as a set so normalized collisions are stable
     * and do not depend on property traversal order.
     *
     * @param string[] $wireNames
     * @param array<string, string> $overrides
     *
     * @return array<array-key, string> wire name => PHP property name
     */
    public function propertyNames(array $wireNames, array $overrides = []): array
    {
        $candidates = [];
        foreach ($wireNames as $wireName) {
            $candidates[$wireName] = $overrides[$wireName] ?? $this->propertyName($wireName);
        }

        return $this->makeUniqueNames($candidates, false, [], $overrides);
    }

    /**
     * Resolve generated API group class names together so normalized tag
     * collisions remain distinct without changing names for non-colliding tags.
     *
     * @param list<string> $tags
     *
     * @return array<array-key, string> tag => generated class name
     */
    public function apiGroupNames(array $tags): array
    {
        $candidates = [];
        $alternatives = [];
        foreach (array_unique($tags) as $tag) {
            $candidate = $this->className($tag . 'Api');
            $candidates[$tag] = $candidate;
            $letters = preg_replace('/[^a-zA-Z]/', '', $tag) ?? '';
            if ($letters !== '') {
                $case = strtolower($letters) === $letters ? 'Lowercase'
                    : (strtoupper($letters) === $letters ? 'Uppercase' : 'MixedCase');
                $alternatives[$tag] = [$candidate . $case, ...$this->readableAlternatives($tag, $candidate, true)];
            }
        }

        return $this->makeUniqueNames($candidates, true, $alternatives);
    }

    public function validateOverride(mixed $name, bool $className): string
    {
        if (!is_string($name) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name) !== 1
            || $this->escapeReservedWord($name) !== $name
            || ($className && $this->escapeClassName($name) !== $name)
            || (!$className && $name === 'this')
        ) {
            throw new InvalidArgumentException('x-php-name / x-php-class-name must be a non-reserved ASCII PHP identifier.');
        }

        return $name;
    }

    // -------------------------------------------------------------------------
    // Enum case names
    // -------------------------------------------------------------------------

    /**
     * Derive the PHP enum case name from a raw enum value string.
     * Enum case names use PascalCase and must start with a letter.
     */
    public function enumCaseName(string $value): string
    {
        // Prefix numeric-starting values with 'Value'
        $name = $this->toPascalCase($value);
        if ($name === '' || is_numeric($name[0])) {
            $name = 'Value' . $name;
        }

        return $this->escapeReservedWord($name);
    }

    // -------------------------------------------------------------------------
    // Namespace helpers
    // -------------------------------------------------------------------------

    public function modelNamespace(): string
    {
        return rtrim($this->config->naming->modelNamespace, '\\');
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function toPascalCase(string $input): string
    {
        // Split on non-alphanumeric characters and capitalise each word
        $words = preg_split('/[^a-zA-Z0-9]+/', $input) ?: [$input];

        return implode('', array_map('ucfirst', $words));
    }

    private function toCamelCase(string $input): string
    {
        $pascal = $this->toPascalCase($input);

        return lcfirst($pascal);
    }

    private function toSnakeCase(string $input): string
    {
        // Insert underscore before uppercase sequences, then lowercase
        $snake = preg_replace('/([a-z\d])([A-Z])/', '$1_$2', $input) ?? $input;
        $snake = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $snake) ?? $snake;
        $snake = strtolower($snake);
        // Replace non-word chars with underscores
        $snake = preg_replace('/[^a-z0-9_]/', '_', $snake) ?? $snake;

        return ltrim($snake, '_');
    }

    private function escapeReservedWord(string $name): string
    {
        if (in_array(strtolower($name), self::RESERVED_WORDS, true)) {
            return $name . $this->config->naming->reservedWordSuffix;
        }

        return $name;
    }

    private function escapeClassName(string $name): string
    {
        return in_array(strtolower($name), self::RESERVED_CLASS_NAMES, true)
            ? $name . $this->config->naming->reservedWordSuffix
            : $this->escapeReservedWord($name);
    }

    private function ensureIdentifier(string $name, string $prefix): string
    {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $name) ?? '';
        if ($name === '') {
            return $prefix;
        }

        if (preg_match('/^[a-zA-Z_]/', $name) !== 1) {
            return $prefix . ucfirst($name);
        }

        return $name;
    }

    /**
     * @param array<string, string> $candidates
     * @param array<string, list<string>> $alternatives Contextual names that yield to ordinary names
     * @param array<string, string> $overrides Exact names that must not be changed
     * @param list<string> $reservedNames Names already occupied outside this set
     *
     * @return array<string, string>
     */
    public function makeUniqueNames(array $candidates, bool $caseInsensitive, array $alternatives = [], array $overrides = [], array $reservedNames = []): array
    {
        $key = static fn (string $name): string => $caseInsensitive ? strtolower($name) : $name;
        $reserved = array_fill_keys(array_map($key, $reservedNames), true);
        $fixed = [];
        foreach ($overrides as $source => $name) {
            $this->validateOverride($name, $caseInsensitive);
            if (isset($reserved[$key($name)])) {
                throw new InvalidArgumentException(sprintf('x-php-name override "%s" is already reserved.', $name));
            }
            if (isset($fixed[$key($name)])) {
                throw new InvalidArgumentException(sprintf('Conflicting x-php-name / x-php-class-name overrides for "%s" and "%s": "%s".', $fixed[$key($name)], $source, $name));
            }
            $fixed[$key($name)] = $source;
            $candidates[$source] = $name;
        }

        $choices = [];
        foreach ($candidates as $source => $candidate) {
            $choices[$source] = array_values(array_unique([
                $candidate,
                ...($alternatives[$source] ?? $this->readableAlternatives((string) $source, $candidate, $caseInsensitive)),
            ]));
        }
        /** @var array<string, int> $positions */
        $positions = array_fill_keys(array_keys($candidates), 0);
        /** @var array<string, int> $suffixLengths */
        $suffixLengths = [];
        $limit = 1;
        foreach ($choices as $options) {
            $limit += count($options) + 9;
        }
        for ($attempt = 0; $attempt < $limit; ++$attempt) {
            $names = [];
            foreach ($candidates as $source => $candidate) {
                $length = $suffixLengths[$source] ?? 0;
                $names[$source] = $length === 0
                    ? $choices[$source][$positions[$source]]
                    : $candidate . '__' . substr(hash('sha256', (string) $source), 0, $length);
            }

            $groups = [];
            foreach ($names as $source => $name) {
                $groups[$key($name)][] = $source;
            }
            $collisions = array_filter($groups, static fn (array $sources, string $name): bool => count($sources) > 1 || isset($reserved[$name]), ARRAY_FILTER_USE_BOTH);
            if ($collisions === []) {
                return $names;
            }

            foreach ($collisions as $sources) {
                // Exact overrides outrank ordinary names; contextual names yield.
                $priorities = [];
                foreach ($sources as $source) {
                    $priorities[$source] = isset($overrides[$source]) ? 3
                        : (($positions[$source] === 0 && !isset($suffixLengths[$source]))
                            ? (isset($alternatives[$source]) ? 1 : 2) : 0);
                }
                $highest = max($priorities);
                $samePriority = count(array_unique($priorities)) === 1;
                foreach ($sources as $source) {
                    if (isset($overrides[$source])
                        || (!$samePriority && $priorities[$source] === $highest)
                    ) {
                        continue;
                    }
                    if ($positions[$source] + 1 < count($choices[$source]) && !isset($suffixLengths[$source])) {
                        ++$positions[$source];
                    } else {
                        $suffixLengths[$source] = min(64, ($suffixLengths[$source] ?? 0) + 8);
                    }
                }
            }
        }

        throw new InvalidArgumentException('Unable to derive unique generated names.');
    }

    /** @return list<string> */
    public function readableAlternatives(string $source, string $candidate, bool $className): array
    {
        $symbols = [
            '+' => ' plus ', '-' => ' minus ', '@' => ' at ', '$' => ' dollar ',
            '%' => ' percent ', '&' => ' and ', '*' => ' star ', '#' => ' hash ',
            '/' => ' slash ', '\\' => ' backslash ', '=' => ' equals ',
            '<' => ' less than ', '>' => ' greater than ', '!' => ' bang ', '?' => ' question ',
        ];
        $alternatives = [];
        if (strtr($source, $symbols) !== $source && preg_match('/^[+-]\d|[@$%&*#\/\\\\=<>!?]/', $source) === 1) {
            $translated = strtr($source, $symbols);
            if ($className) {
                $stem = $this->ensureIdentifier($this->config->naming->classPrefix . $this->toPascalCase($source), 'Schema');
                if (str_starts_with($candidate, $stem)) {
                    $translatedStem = $this->ensureIdentifier($this->config->naming->classPrefix . $this->toPascalCase($translated), 'Schema');
                    $alternatives[] = $this->escapeClassName($translatedStem . substr($candidate, strlen($stem)));
                }
            } else {
                $alternatives[] = $this->propertyName($translated);
            }
        }

        $descriptors = [];
        if ($this->escapeReservedWord($source) !== $source
            || ($className && $this->escapeClassName($source) !== $source)
            || (!$className && $source === 'this')
        ) {
            $descriptors[] = 'Reserved';
        }
        foreach (['-' => 'Hyphenated', '_' => 'Underscored', '.' => 'Dotted', ' ' => 'Spaced', '/' => 'Slashed', '\\' => 'Backslashed'] as $symbol => $descriptor) {
            $count = substr_count($source, $symbol);
            if ($count > 0) {
                $descriptors[] = $descriptor . ($count > 1 ? $count : '');
            }
        }
        if ($descriptors === [] && preg_match('/^[a-zA-Z0-9]+$/D', $source) === 1) {
            $descriptors[] = strtolower($source) === $source ? 'Lowercase' : (strtoupper($source) === $source ? 'Uppercase' : 'MixedCase');
        }
        if ($descriptors !== []) {
            $suffix = implode('', $descriptors);
            $alternatives[] = !$className && $this->config->naming->propertyNaming === PropertyNaming::SnakeCase
                ? rtrim($candidate, '_') . '_' . $this->toSnakeCase($suffix)
                : rtrim($candidate, '_') . $suffix;
        }

        return $alternatives;
    }
}

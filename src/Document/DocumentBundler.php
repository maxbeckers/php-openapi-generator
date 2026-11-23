<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Document;

/**
 * Bundles local JSON Pointer references without dereferencing their targets.
 */
final class DocumentBundler
{
    private const EXTENSION = 'x-openapi-generator-bundle';

    /** @var array<string, mixed> */
    private array $documents = [];
    /** @var array<string, true> */
    private array $visited = [];
    /** @var array<string, string> */
    private array $contexts = [];
    private string $root = '';
    private string $rootDirectory = '';
    private bool $openApi32 = false;

    public function __construct(private readonly JsonDocumentReader $reader)
    {
    }

    public function bundle(string $input): \stdClass
    {
        $root = realpath($input);
        if ($root === false || !is_file($root)) {
            throw new \InvalidArgumentException('Input document not found: ' . $input);
        }
        $this->root = $root;
        $this->rootDirectory = dirname($root);
        $this->documents = [];
        $this->visited = [];
        $this->contexts = [];
        $this->documents[$root] = $this->reader->read($root);
        $document = $this->documents[$root];
        if (!$document instanceof \stdClass || !isset($document->openapi) || !is_string($document->openapi)
            || preg_match('/^3\\.[012]\\.\\d+$/D', $document->openapi) !== 1) {
            throw new \InvalidArgumentException('Input must be an OpenAPI 3.0, 3.1 or 3.2 document object.');
        }
        if (property_exists($document, self::EXTENSION)) {
            throw new \InvalidArgumentException('Input already contains reserved extension ' . self::EXTENSION);
        }
        if (property_exists($document, '$self')) {
            throw new \InvalidArgumentException('Bundling OpenAPI $self is not supported.');
        }
        $this->openApi32 = str_starts_with($document->openapi, '3.2.');
        $this->walk($this->documents[$root], $root, [], 'document');

        $bundle = new \stdClass();
        $documents = [];
        foreach ($this->documents as $path => $content) {
            if ($path !== $root) {
                $documents[$this->relativePath($path)] = $content;
            }
        }
        if ($documents !== []) {
            ksort($documents, SORT_STRING);
            $bundle->documents = (object) $documents;
            $document->{self::EXTENSION} = $bundle;
        }

        return $document;
    }

    /** @param list<string> $location */
    private function walk(mixed &$node, string $document, array $location, string $context): void
    {
        if ($context === 'data') {
            return;
        }
        $locationId = $document . '#' . $this->pointer($location);
        if (isset($this->contexts[$locationId]) && $this->contexts[$locationId] !== $context) {
            throw new \InvalidArgumentException('Reference target used in incompatible contexts at ' . $locationId);
        }
        $this->contexts[$locationId] = $context;
        $id = $locationId . '|' . $context;
        if (isset($this->visited[$id])) {
            return;
        }
        $this->visited[$id] = true;
        if ($node instanceof \stdClass) {
            if ($context === 'schema') {
                foreach (['$id', '$schema', '$anchor', '$dynamicAnchor', '$dynamicRef', '$recursiveAnchor', '$recursiveRef'] as $keyword) {
                    if (property_exists($node, $keyword)) {
                        throw new \InvalidArgumentException('Unsupported schema identity keyword ' . $keyword . ' at ' . $document . '#' . $this->pointer($location));
                    }
                }
                if (isset($node->discriminator) && $node->discriminator instanceof \stdClass && property_exists($node->discriminator, 'mapping')) {
                    throw new \InvalidArgumentException('Bundling discriminator mappings is not supported at ' . $document . '#' . $this->pointer($location));
                }
            }
            if (($context === 'reference' || $context === 'example') && (property_exists($node, 'operationRef') || property_exists($node, 'externalValue'))) {
                throw new \InvalidArgumentException('Bundling operationRef or externalValue is not supported at ' . $document . '#' . $this->pointer($location));
            }
            if (property_exists($node, '$ref')) {
                if (!is_string($node->{'$ref'}) || $node->{'$ref'} === '') {
                    throw new \InvalidArgumentException('Invalid $ref at ' . $document . '#' . $this->pointer($location));
                }
                [$targetPath, $tokens] = $this->reference($node->{'$ref'}, $document);
                $this->rejectScopedAncestors($targetPath, $tokens);
                $target = &$this->target($targetPath, $tokens);
                if (!$target instanceof \stdClass && !($context === 'schema' && is_bool($target))) {
                    throw new \InvalidArgumentException('Reference target must be an object or boolean schema: ' . $node->{'$ref'});
                }
                $this->walk($target, $targetPath, $tokens, $context);
                $prefix = $targetPath === $this->root
                    ? []
                    : [self::EXTENSION, 'documents', $this->relativePath($targetPath)];
                $node->{'$ref'} = '#' . $this->uriPointer([...$prefix, ...$tokens]);
            }
            foreach (get_object_vars($node) as $key => $_value) {
                if ($key === '$ref') {
                    continue;
                }
                $childContext = ReferenceContext::child($context, (string) $key, $this->openApi32);
                $this->walk($node->$key, $document, [...$location, (string) $key], $childContext);
            }
        } elseif (is_array($node)) {
            foreach (array_keys($node) as $key) {
                $this->walk($node[$key], $document, [...$location, (string) $key], ReferenceContext::child($context, (string) $key, $this->openApi32));
            }
        }
    }

    /** @return array{string, list<string>} */
    private function reference(string $reference, string $document): array
    {
        [$file, $fragment] = array_pad(explode('#', $reference, 2), 2, '');
        if (str_contains($file, '?') || preg_match('/%(?![0-9a-f]{2})/i', $reference) === 1
            || preg_match('/^(?:[a-z][a-z0-9+.-]*:|[\\/\\\\\\\\])/i', $file) === 1) {
            throw new \InvalidArgumentException('Only relative local file references are supported: ' . $reference);
        }
        $file = rawurldecode($file);
        if (str_contains($file, "\0") || str_contains($file, '\\')
            || preg_match('/^(?:[a-z][a-z0-9+.-]*:|\\/)/i', $file) === 1) {
            throw new \InvalidArgumentException('Invalid local reference path: ' . $reference);
        }
        $path = $file === '' ? $document : realpath(dirname($document) . DIRECTORY_SEPARATOR . $file);
        if ($path === false || !is_file($path) || !$this->insideRoot($path)) {
            throw new \InvalidArgumentException('Reference is missing or outside the input directory: ' . $reference);
        }
        if (!array_key_exists($path, $this->documents)) {
            $this->documents[$path] = $this->reader->read($path);
            if ($this->documents[$path] instanceof \stdClass && property_exists($this->documents[$path], '$self')) {
                throw new \InvalidArgumentException('Bundling OpenAPI $self is not supported in: ' . $path);
            }
        }
        $fragment = rawurldecode($fragment);
        if ($fragment !== '' && !str_starts_with($fragment, '/')) {
            throw new \InvalidArgumentException('Only JSON Pointer reference fragments are supported: ' . $reference);
        }
        $tokens = [];
        foreach ($fragment === '' ? [] : explode('/', substr($fragment, 1)) as $token) {
            if (preg_match('/~(?![01])/', $token) === 1) {
                throw new \InvalidArgumentException('Invalid JSON Pointer in reference: ' . $reference);
            }
            $tokens[] = str_replace(['~1', '~0'], ['/', '~'], $token);
        }

        return [$path, $tokens];
    }

    /** @param list<string> $tokens */
    private function rejectScopedAncestors(string $document, array $tokens): void
    {
        $node = $this->documents[$document];
        foreach ($tokens as $token) {
            if ($node instanceof \stdClass) {
                if (property_exists($node, '$id') || property_exists($node, '$self')) {
                    throw new \InvalidArgumentException('Referenced target has an unsupported identity scope in: ' . $document);
                }
                if (!property_exists($node, $token)) {
                    return;
                }
                $node = $node->$token;
            } elseif (is_array($node) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $token) === 1 && array_key_exists((int) $token, $node)) {
                $node = $node[(int) $token];
            } else {
                return;
            }
        }
    }

    /** @param list<string> $tokens */
    private function &target(string $document, array $tokens): mixed
    {
        $target = &$this->documents[$document];
        foreach ($tokens as $token) {
            if ($target instanceof \stdClass && property_exists($target, $token)) {
                $target = &$target->$token;
            } elseif (is_array($target) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $token) === 1 && array_key_exists((int) $token, $target)) {
                $target = &$target[(int) $token];
            } else {
                throw new \InvalidArgumentException('Reference target not found: ' . $document . '#' . $this->pointer($tokens));
            }
        }

        return $target;
    }

    private function insideRoot(string $path): bool
    {
        $root = rtrim($this->rootDirectory, '/\\') . DIRECTORY_SEPARATOR;
        if (DIRECTORY_SEPARATOR === '\\') {
            $root = strtolower($root);
            $path = strtolower($path);
        }

        return str_starts_with($path, $root);
    }

    private function relativePath(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen(rtrim($this->rootDirectory, '/\\')) + 1));
    }

    /** @param list<string> $tokens */
    private function pointer(array $tokens): string
    {
        return implode('', array_map(static fn (string $token): string => '/' . str_replace(['~', '/'], ['~0', '~1'], $token), $tokens));
    }

    /** @param list<string> $tokens */
    private function uriPointer(array $tokens): string
    {
        return implode('', array_map(static fn (string $token): string => '/' . rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $token)), $tokens));
    }
}

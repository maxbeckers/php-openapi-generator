<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Document;

/**
 * Applies the supported subset of Overlay 1.0.
 */
final class OverlayApplier
{
    public function apply(\stdClass $document, \stdClass $overlay): \stdClass
    {
        if (!isset($overlay->overlay) || !is_string($overlay->overlay) || preg_match('/^1\\.0\\.\\d+$/D', $overlay->overlay) !== 1) {
            throw new \InvalidArgumentException('Only Overlay 1.0.x is supported.');
        }
        if (!isset($overlay->info) || !$overlay->info instanceof \stdClass
            || !isset($overlay->info->title, $overlay->info->version)
            || !is_string($overlay->info->title) || !is_string($overlay->info->version)
            || !isset($overlay->actions) || !is_array($overlay->actions) || $overlay->actions === []) {
            throw new \InvalidArgumentException('Overlay must contain info.title, info.version and a non-empty actions array.');
        }
        foreach (array_keys(get_object_vars($overlay)) as $field) {
            if (!in_array($field, ['overlay', 'info', 'extends', 'actions'], true) && !str_starts_with($field, 'x-')) {
                throw new \InvalidArgumentException('Unsupported overlay field: ' . $field);
            }
        }
        foreach ($overlay->actions as $index => $action) {
            if (!$action instanceof \stdClass || !isset($action->target) || !is_string($action->target)
                || (property_exists($action, 'remove') && !is_bool($action->remove))
                || (property_exists($action, 'description') && !is_string($action->description))) {
                throw new \InvalidArgumentException('Invalid overlay action at index ' . $index);
            }
            foreach (get_object_vars($action) as $key => $_value) {
                if (!in_array($key, ['target', 'description', 'update', 'remove'], true) && !str_starts_with($key, 'x-')) {
                    throw new \InvalidArgumentException('Unsupported overlay action field "' . $key . '" at index ' . $index);
                }
            }
            if (empty($action->remove) && !property_exists($action, 'update')) {
                throw new \InvalidArgumentException('Overlay action requires update or remove at index ' . $index);
            }
            $paths = $this->select($document, $this->parseTarget($action->target));
            foreach (array_reverse($paths) as $path) {
                $this->applyAt($document, $path, $action, $index);
            }
        }

        return $document;
    }

    /** @return list<array{string, string|int|null}> */
    private function parseTarget(string $target): array
    {
        if ($target === '' || $target[0] !== '$') {
            throw new \InvalidArgumentException('Unsupported JSONPath: ' . $target);
        }
        $tokens = [];
        $offset = 1;
        $length = strlen($target);
        while ($offset < $length) {
            $remaining = substr($target, $offset);
            if (preg_match('/^\\.([A-Za-z_][A-Za-z0-9_-]*|\\*)/', $remaining, $match) === 1) {
                $tokens[] = $match[1] === '*' ? ['wildcard', null] : ['member', $match[1]];
            } elseif (preg_match('/^\\[(\\*|0|[1-9][0-9]*)\\]/', $remaining, $match) === 1) {
                $tokens[] = $match[1] === '*' ? ['wildcard', null] : ['index', (int) $match[1]];
            } elseif (preg_match('/^\\[\\x27([^\\x27\\\\\\\\]*)\\x27\\]/', $remaining, $match) === 1) {
                $tokens[] = ['member', $match[1]];
            } else {
                throw new \InvalidArgumentException('Unsupported JSONPath at offset ' . $offset . ': ' . $target);
            }
            $offset += strlen($match[0]);
        }

        return $tokens;
    }

    /**
     * @param list<array{string, string|int|null}> $tokens
     *
     * @return list<list<string|int>>
     */
    private function select(mixed $document, array $tokens): array
    {
        $nodes = [[$document, []]];
        foreach ($tokens as [$type, $key]) {
            $next = [];
            foreach ($nodes as [$node, $path]) {
                if ($type === 'wildcard' && ($node instanceof \stdClass || is_array($node))) {
                    foreach ($node as $childKey => $value) {
                        $next[] = [$value, [...$path, $childKey]];
                    }
                } elseif ($type === 'member' && $node instanceof \stdClass && is_string($key) && property_exists($node, $key)) {
                    $next[] = [$node->$key, [...$path, $key]];
                } elseif ($type === 'index' && is_array($node) && is_int($key) && array_key_exists($key, $node)) {
                    $next[] = [$node[$key], [...$path, $key]];
                }
            }
            $nodes = $next;
        }

        return array_map(static fn (array $node): array => $node[1], $nodes);
    }

    /** @param list<string|int> $path */
    private function applyAt(\stdClass $document, array $path, \stdClass $action, int $index): void
    {
        if ($path === []) {
            if (!empty($action->remove)) {
                throw new \InvalidArgumentException('Cannot remove the document root.');
            }
            if (!$action->update instanceof \stdClass) {
                throw new \InvalidArgumentException('Overlay root update must be an object at action ' . $index);
            }
            $this->merge($document, $action->update);

            return;
        }
        $parent = $document;
        foreach (array_slice($path, 0, -1) as $part) {
            $parent = is_array($parent) ? $parent[$part] : $parent->$part;
        }
        $key = $path[count($path) - 1];
        $value = is_array($parent) ? $parent[$key] : $parent->$key;
        if (!$value instanceof \stdClass && !is_array($value)) {
            throw new \InvalidArgumentException('Overlay 1.0 targets must select objects or arrays at action ' . $index);
        }
        if (!empty($action->remove)) {
            if (is_array($parent)) {
                array_splice($parent, (int) $key, 1);
                $this->replaceArray($document, array_slice($path, 0, -1), $parent);
            } else {
                unset($parent->$key);
            }

            return;
        }
        if ($value instanceof \stdClass) {
            if (!$action->update instanceof \stdClass) {
                throw new \InvalidArgumentException('Overlay object update must be an object at action ' . $index);
            }
            $this->merge($value, $action->update);
        } else {
            $value[] = $this->copy($action->update);
            $this->replaceArray($document, $path, $value);
        }
    }

    /**
     * @param list<string|int> $path
     * @param list<mixed> $value
     */
    private function replaceArray(\stdClass $document, array $path, array $value): void
    {
        $node = $document;
        foreach (array_slice($path, 0, -1) as $part) {
            if (is_array($node)) {
                $node = &$node[$part];
            } else {
                $node = &$node->$part;
            }
        }
        $key = $path[count($path) - 1];
        if (is_array($node)) {
            $node[$key] = $value;
        } else {
            $node->$key = $value;
        }
    }

    private function merge(\stdClass $target, \stdClass $update): void
    {
        foreach (get_object_vars($update) as $key => $value) {
            if (!property_exists($target, $key)) {
                $target->$key = $this->copy($value);
            } elseif ($value instanceof \stdClass && $target->$key instanceof \stdClass) {
                $this->merge($target->$key, $value);
            } elseif (is_array($value) && is_array($target->$key)) {
                $target->$key = [...$target->$key, ...$this->copy($value)];
            } elseif (!$value instanceof \stdClass && !is_array($value) && !$target->$key instanceof \stdClass && !is_array($target->$key)) {
                $target->$key = $value;
            } else {
                throw new \InvalidArgumentException('Incompatible overlay update for property: ' . $key);
            }
        }
    }

    private function copy(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $copy = new \stdClass();
            foreach (get_object_vars($value) as $key => $child) {
                $copy->$key = $this->copy($child);
            }

            return $copy;
        }
        if (is_array($value)) {
            return array_map($this->copy(...), $value);
        }

        return $value;
    }
}

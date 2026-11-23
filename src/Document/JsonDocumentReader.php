<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Document;

use MaxBeckers\YamlParser\Config\ParsingConfig;
use MaxBeckers\YamlParser\Metadata\MetadataProvider;
use MaxBeckers\YamlParser\YamlParser;

final class JsonDocumentReader
{
    public function read(string $path): mixed
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Unable to read document: ' . $path);
        }

        try {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json') {
                return json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
            }
            $parser = new YamlParser(config: new ParsingConfig(preserveMetadata: true));
            $data = $parser->parse($contents);

            return $this->convert($data, $parser->getMetadataProvider(), [], $path);
        } catch (\JsonException | \MaxBeckers\YamlParser\Exception\YamlParserException $e) {
            throw new \RuntimeException('Unable to parse document ' . $path . ': ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param list<int|string> $path */
    private function convert(mixed $value, MetadataProvider $metadata, array $path, string $document): mixed
    {
        $kind = $metadata->getNodeKind($path);
        if ($kind === null) {
            throw new \RuntimeException('YAML node kind is unavailable at ' . $document . '#' . $this->pointer($path) . '; aliases and merged nodes are not supported.');
        }
        if ($kind === 'scalar') {
            if (is_object($value) || is_array($value) || is_resource($value) || (is_float($value) && !is_finite($value))) {
                throw new \RuntimeException('Non-JSON YAML value at ' . $document . '#' . $this->pointer($path));
            }

            return $value;
        }
        if (!$value instanceof \ArrayObject && !is_array($value)) {
            throw new \RuntimeException('Invalid YAML collection at ' . $document . '#' . $this->pointer($path));
        }
        $result = $kind === 'mapping' ? new \stdClass() : [];
        foreach ($value as $key => $child) {
            $converted = $this->convert($child, $metadata, [...$path, $key], $document);
            if ($result instanceof \stdClass) {
                $result->{(string) $key} = $converted;
            } else {
                $result[] = $converted;
            }
        }

        return $result;
    }

    /** @param list<int|string> $path */
    private function pointer(array $path): string
    {
        return implode('', array_map(static fn (int|string $part): string => '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $part), $path));
    }
}

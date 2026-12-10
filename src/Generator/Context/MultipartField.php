<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final readonly class MultipartField implements PhpExportable
{
    public function __construct(
        public bool $binary,
        public ?string $contentType,
        public bool $array = false,
        public bool $scalarArray = false,
        public bool $repeatedScalarArray = false,
        public bool $binaryChoice = false,
        public bool $repeatedBinaryChoice = false,
        public ?int $maxItems = null,
        public bool $binaryObjectChoice = false,
        public bool $json = false,
        public bool $jsonScalar = false,
        public bool $jsonStringObject = false,
        public bool $bracketedObject = false,
    ) {
    }

    /**
     * @param array{
     *     binary: bool,
     *     contentType: string|null,
     *     array?: bool,
     *     scalarArray?: bool,
     *     repeatedScalarArray?: bool,
     *     binaryChoice?: bool,
     *     repeatedBinaryChoice?: bool,
     *     maxItems?: int,
     *     binaryObjectChoice?: bool,
     *     json?: bool,
     *     jsonScalar?: bool,
     *     jsonStringObject?: bool,
     *     bracketedObject?: bool
     * } $field
     */
    public static function fromArray(array $field): self
    {
        return new self(
            binary: $field['binary'],
            contentType: $field['contentType'],
            array: $field['array'] ?? false,
            scalarArray: $field['scalarArray'] ?? false,
            repeatedScalarArray: $field['repeatedScalarArray'] ?? false,
            binaryChoice: $field['binaryChoice'] ?? false,
            repeatedBinaryChoice: $field['repeatedBinaryChoice'] ?? false,
            maxItems: $field[OpenApi::MAX_ITEMS] ?? null,
            binaryObjectChoice: $field['binaryObjectChoice'] ?? false,
            json: $field['json'] ?? false,
            jsonScalar: $field['jsonScalar'] ?? false,
            jsonStringObject: $field['jsonStringObject'] ?? false,
            bracketedObject: $field['bracketedObject'] ?? false,
        );
    }

    public function toArray(): array
    {
        $field = [
            'binary' => $this->binary,
            'contentType' => $this->contentType,
        ];
        if ($this->bracketedObject) {
            $field['bracketedObject'] = true;
        }
        if ($this->jsonStringObject) {
            $field['jsonStringObject'] = true;
        }
        if ($this->jsonScalar) {
            $field['jsonScalar'] = true;
        }
        if ($this->array) {
            $field['array'] = true;
        }
        if ($this->scalarArray) {
            $field['scalarArray'] = true;
        }
        if ($this->repeatedScalarArray) {
            $field['repeatedScalarArray'] = true;
        }
        if ($this->binaryChoice) {
            $field['binaryChoice'] = true;
        }
        if ($this->repeatedBinaryChoice) {
            $field['repeatedBinaryChoice'] = true;
        }
        if ($this->maxItems !== null) {
            $field[OpenApi::MAX_ITEMS] = $this->maxItems;
        }
        if ($this->binaryObjectChoice) {
            $field['binaryObjectChoice'] = true;
        }
        if ($this->json) {
            $field['json'] = true;
        }

        return $field;
    }
}

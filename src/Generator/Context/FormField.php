<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final readonly class FormField implements PhpExportable
{
    public function __construct(
        public string $type,
        public bool $array,
        public ?bool $required = null,
        public bool $deepObject = false,
    ) {
    }

    /** @param array{type: string, array: bool, required?: bool, deepObject?: bool} $field */
    public static function fromArray(array $field): self
    {
        return new self(
            type: $field[OpenApi::TYPE],
            array: $field['array'],
            required: $field[OpenApi::REQUIRED] ?? null,
            deepObject: $field['deepObject'] ?? false,
        );
    }

    /** @return array{type: string, array: bool, required?: bool, deepObject?: bool} */
    public function toArray(): array
    {
        $field = [
            OpenApi::TYPE => $this->type,
            'array' => $this->array,
        ];
        if ($this->required !== null) {
            $field[OpenApi::REQUIRED] = $this->required;
        }
        if ($this->deepObject) {
            $field['deepObject'] = true;
        }

        return $field;
    }
}

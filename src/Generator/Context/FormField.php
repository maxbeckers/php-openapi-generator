<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

final readonly class FormField implements PhpExportable
{
    public function __construct(
        public string $type,
        public bool $array,
        public ?bool $required = null,
    ) {
    }

    /** @param array{type: string, array: bool, required?: bool} $field */
    public static function fromArray(array $field): self
    {
        return new self(
            type: $field['type'],
            array: $field['array'],
            required: $field['required'] ?? null,
        );
    }

    /** @return array{type: string, array: bool, required?: bool} */
    public function toArray(): array
    {
        $field = [
            'type' => $this->type,
            'array' => $this->array,
        ];
        if ($this->required !== null) {
            $field['required'] = $this->required;
        }

        return $field;
    }
}

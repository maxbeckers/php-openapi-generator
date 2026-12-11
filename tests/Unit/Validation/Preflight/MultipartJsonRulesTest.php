<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartJsonRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartSchemaRules;
use PHPUnit\Framework\TestCase;

final class MultipartJsonRulesTest extends TestCase
{
    public function testRecognizesNullableMultipartScalarsWithJsonEncoding(): void
    {
        $rules = $this->rules();
        $encoding = ['contentType' => 'application/json'];

        self::assertTrue($rules->supportsNullableMultipartJsonScalar([
            'type' => ['string', 'null'],
            'minLength' => 1,
        ], $encoding));
        self::assertTrue($rules->supportsNullableMultipartJsonScalar([
            'type' => ['integer', 'null'],
            'minimum' => 0,
        ], $encoding));
        self::assertFalse($rules->supportsNullableMultipartJsonScalar([
            'type' => ['object', 'null'],
        ], $encoding));
        self::assertFalse($rules->supportsNullableMultipartJsonScalar([
            'type' => ['string', 'null'],
        ], ['contentType' => 'text/plain']));
        self::assertFalse($rules->supportsNullableMultipartJsonScalar([
            'type' => ['string', 'null'],
            'format' => 'email',
        ], $encoding));
    }

    public function testSupportsOpenApi30NullableStringWhenEnabled(): void
    {
        $schema = ['type' => 'string', 'nullable' => true];
        $encoding = ['contentType' => 'application/json'];

        self::assertTrue($this->rules(true)->supportsNullableMultipartJsonScalar($schema, $encoding));
        self::assertFalse($this->rules()->supportsNullableMultipartJsonScalar($schema, $encoding));
    }

    public function testRecognizesExplicitMultipartJsonObjectReferencesWhenConversionsExist(): void
    {
        $schema = ['$ref' => '#/components/schemas/Metadata'];
        $raw = [
            'components' => [
                'schemas' => [
                    'Metadata' => [
                        'type' => 'object',
                        'properties' => ['source' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $config = new GeneratorConfig();
        $rules = $this->rules();

        self::assertTrue($rules->supportsExplicitMultipartJsonObject(
            $schema,
            ['contentType' => 'application/json'],
            $raw,
            $config,
        ));
        $config->generateToArray = false;
        self::assertFalse($rules->supportsExplicitMultipartJsonObject(
            $schema,
            ['contentType' => 'application/json'],
            $raw,
            $config,
        ));
        $config->generateToArray = true;
        self::assertFalse($rules->supportsExplicitMultipartJsonObject(
            $schema,
            ['contentType' => 'application/json', 'explode' => true],
            $raw,
            $config,
        ));
    }

    public function testRecognizesNullableStringEnumAndObjectUnion(): void
    {
        $schema = [
            'anyOf' => [
                ['type' => 'null'],
                [
                    'anyOf' => [
                        ['type' => 'string', 'enum' => ['compact', 'full']],
                        ['$ref' => '#/components/schemas/Options'],
                    ],
                ],
            ],
        ];
        $raw = [
            'components' => [
                'schemas' => [
                    'Options' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['limit' => ['type' => 'integer']],
                    ],
                ],
            ],
        ];
        $rules = $this->rules();

        self::assertTrue($rules->supportsNullableMultipartStringObjectUnion($schema, $raw));
        $schema['anyOf'][1]['anyOf'][0]['enum'][] = 42;
        self::assertFalse($rules->supportsNullableMultipartStringObjectUnion($schema, $raw));
    }

    public function testAcceptsOnlyClosedMultipartJsonObjectsWithScalarProperties(): void
    {
        $rules = $this->rules();
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'name' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
            ],
        ];

        self::assertTrue($rules->supportsMultipartJsonObject($schema));
        $schema['properties']['name']['nullable'] = true;
        self::assertFalse($rules->supportsMultipartJsonObject($schema));
        $schema['properties']['name'] = ['type' => 'string'];
        $schema['additionalProperties'] = true;
        self::assertFalse($rules->supportsMultipartJsonObject($schema));
    }

    public function testDetectsSupportedJsonScalarConstraints(): void
    {
        $rules = $this->rules();

        self::assertFalse($rules->hasMultipartJsonScalarConstraints(['type' => 'string']));
        self::assertTrue($rules->hasMultipartJsonScalarConstraints(['minimum' => 1]));
        self::assertTrue($rules->hasMultipartJsonScalarConstraints(['maxLength' => 10]));
        self::assertTrue($rules->hasMultipartJsonScalarConstraints(['enum' => ['a']]));
    }

    private function rules(bool $openApi30 = false): MultipartJsonRules
    {
        return new MultipartJsonRules($openApi30, new MultipartSchemaRules());
    }
}

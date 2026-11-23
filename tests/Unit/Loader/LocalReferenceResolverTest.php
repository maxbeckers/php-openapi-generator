<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\LocalReferenceResolver;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Loader\ReferenceResolutionException;
use PHPUnit\Framework\TestCase;

class LocalReferenceResolverTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/split-spec/openapi.yaml';

    /** @var string[] */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
    }

    public function testLoadsSplitYamlAndJsonDocumentsWithNestedReferences(): void
    {
        $spec = (new OpenApiLoader())->loadFile(self::FIXTURE);

        self::assertSame('Split API', $spec->info->title);
        self::assertArrayHasKey('User', $spec->components->schemas);
        self::assertArrayHasKey('Address', $spec->components->schemas);
        self::assertSame(
            '#/components/schemas/Address',
            $spec->components->schemas['User']->properties['address']->ref,
        );
        self::assertSame(['resolved'], $spec->components->schemas['EscapedPointer']->enum);

        $get = $spec->paths['/users/{userId}']->get;
        self::assertNotNull($get);
        self::assertSame(['userId', 'verbose'], array_map(static fn ($parameter) => $parameter->name, $get->parameters));
        $successResponse = null;
        foreach ($get->responses as $statusCode => $response) {
            if ((string) $statusCode === '200') {
                $successResponse = $response;

                break;
            }
        }
        self::assertNotNull($successResponse);
        self::assertSame(
            '#/components/schemas/User',
            $successResponse->content['application/json']->schema->ref,
        );

        $post = $spec->paths['/users/{userId}']->post;
        self::assertNotNull($post);
        self::assertNotNull($post->requestBody);
        self::assertTrue($post->requestBody->required);
        self::assertSame(
            '#/components/schemas/User',
            $post->requestBody->content['application/json']->schema->ref,
        );
        self::assertSame('bearer', $spec->components->securitySchemes['BearerAuth']->scheme);
    }

    public function testParsesEveryReferencedDocumentOnlyOnce(): void
    {
        $resolver = new class () extends LocalReferenceResolver {
            /** @var array<string, int> */
            public array $parseCounts = [];

            protected function parseDocument(string $path): array
            {
                $this->parseCounts[$path] = ($this->parseCounts[$path] ?? 0) + 1;

                return parent::parseDocument($path);
            }
        };

        (new OpenApiLoader($resolver))->loadFile(self::FIXTURE);

        self::assertNotEmpty($resolver->parseCounts);
        self::assertSame([1], array_values(array_unique($resolver->parseCounts)));
        self::assertSame(1, $resolver->parseCounts[realpath(__DIR__ . '/../../Fixtures/split-spec/components/models.json')]);
    }

    public function testSameNamedSchemasFromDifferentFilesKeepTheirIdentity(): void
    {
        $resolver = new LocalReferenceResolver();
        $raw = $resolver->resolve(__DIR__ . '/../../Fixtures/readable-name-collisions/openapi.yaml');
        $schemas = $raw['components']['schemas'];
        self::assertArrayHasKey('User', $schemas);
        self::assertArrayHasKey('CustomersUser', $schemas);
        self::assertArrayHasKey('AdministrationUser', $schemas);
        self::assertSame('#/components/schemas/CustomersUser', $schemas['Directory']['properties']['customer']['$ref']);
        self::assertSame($schemas['Directory']['properties']['customer'], $schemas['Directory']['properties']['sameCustomer']);
        self::assertSame('#/components/schemas/AdministrationUser', $schemas['Directory']['properties']['administrator']['$ref']);
        self::assertSame([
            'customer' => '#/components/schemas/CustomersUser',
            'administrator' => '#/components/schemas/AdministrationUser',
        ], $schemas['Principal']['discriminator']['mapping']);
        [$document, $pointer] = $resolver->sourceLocation('/components/schemas/CustomersUser/properties/customerId');
        self::assertSame(realpath(__DIR__ . '/../../Fixtures/readable-name-collisions/customers.yaml'), $document);
        self::assertSame('/components/schemas/User/properties/customerId', $pointer);
    }

    public function testCrossFileNamesAreOrderAndCheckoutLocationIndependent(): void
    {
        $results = [];
        foreach ([false, true] as $reverse) {
            $directory = $this->createDirectory();
            $schemas = [];
            foreach (['customers', 'administration'] as $name) {
                mkdir($directory . '/' . $name);
                $this->write($directory . '/' . $name . '/models.json', '{"components":{"schemas":{"User":{"type":"object","properties":{"id":{"type":"string"}}}}}}');
                $schemas[$name] = ['$ref' => './' . $name . '/models.json#/components/schemas/User'];
            }
            $root = ['openapi' => '3.0.3', 'info' => ['title' => 'Order', 'version' => '1'], 'paths' => [],
                'components' => ['schemas' => ['Holder' => ['type' => 'object', 'properties' => $reverse ? array_reverse($schemas, true) : $schemas]]]];
            $this->write($directory . '/openapi.json', json_encode($root, JSON_THROW_ON_ERROR));
            $resolved = (new LocalReferenceResolver())->resolve($directory . '/openapi.json');
            $properties = $resolved['components']['schemas']['Holder']['properties'];
            ksort($properties);
            $results[] = $properties;
            self::assertSame('#/components/schemas/CustomersModelsUser', $properties['customers']['$ref']);
            self::assertSame('#/components/schemas/AdministrationModelsUser', $properties['administration']['$ref']);
        }
        self::assertSame($results[0], $results[1]);
    }

    public function testExplicitRootAliasesAreReusedByNestedReferences(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/models.json', '{"components":{"schemas":{"User":{"type":"object","properties":{"friend":{"$ref":"#/components/schemas/Friend"}}},"Friend":{"type":"object","properties":{"name":{"type":"string"}}}}}}');
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    CustomerUser:\n      \$ref: './models.json#/components/schemas/User'\n    CustomerFriend:\n      \$ref: './models.json#/components/schemas/Friend'\n"));
        $resolved = (new LocalReferenceResolver())->resolve($directory . '/openapi.yaml');
        self::assertSame('#/components/schemas/CustomerFriend', $resolved['components']['schemas']['CustomerUser']['properties']['friend']['$ref']);
        self::assertCount(2, $resolved['components']['schemas']);
    }

    public function testCrossFileHashFallbackUsesRootRelativeIdentity(): void
    {
        foreach ([false, true] as $reverse) {
            $directory = $this->createDirectory();
            $this->write($directory . '/users.json', '{"components":{"schemas":{"User":{"type":"object"}}}}');
            $this->write($directory . '/users.yaml', "components:\n  schemas:\n    User:\n      type: object\n");
            $properties = [
                'first' => ['$ref' => './users.json#/components/schemas/User'],
                'second' => ['$ref' => './users.yaml#/components/schemas/User'],
            ];
            $root = ['openapi' => '3.0.3', 'info' => ['title' => 'Fallback', 'version' => '1'], 'paths' => [],
                'components' => ['schemas' => ['Holder' => ['type' => 'object', 'properties' => $reverse ? array_reverse($properties, true) : $properties]]]];
            $this->write($directory . '/openapi.json', json_encode($root, JSON_THROW_ON_ERROR));
            $resolved = (new LocalReferenceResolver())->resolve($directory . '/openapi.json');
            foreach (['first' => 'users.json', 'second' => 'users.yaml'] as $name => $file) {
                $expected = 'User__' . substr(hash('sha256', $file . '#/components/schemas/User'), 0, 8);
                self::assertArrayHasKey($expected, $resolved['components']['schemas']);
                self::assertSame('#/components/schemas/' . $expected, $resolved['components']['schemas']['Holder']['properties'][$name]['$ref']);
            }
        }
    }

    public function testMissingReferencedFileHasActionableError(): void
    {
        $root = $this->createSpec("components:\n  schemas:\n    Missing:\n      \$ref: './missing.yaml'\n");

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Referenced OpenAPI file not found');
        (new OpenApiLoader())->loadFile($root);
    }

    public function testMalformedJsonHasActionableError(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    Broken:\n      \$ref: './broken.json'\n"));
        $this->write($directory . '/broken.json', '{"type":');

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Unable to parse OpenAPI document');
        (new OpenApiLoader())->loadFile($directory . '/openapi.yaml');
    }

    public function testMalformedYamlHasActionableError(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    Broken:\n      \$ref: './broken.yaml'\n"));
        $this->write($directory . '/broken.yaml', "type: object\n  invalid: indentation\n");

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Unable to parse OpenAPI document');
        (new OpenApiLoader())->loadFile($directory . '/openapi.yaml');
    }

    public function testMissingJsonPointerFailsEarly(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    Broken:\n      \$ref: './schema.json#/\$defs/Missing'\n"));
        $this->write($directory . '/schema.json', '{"$defs":{"Present":{"type":"string"}}}');

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('was not found');
        (new OpenApiLoader())->loadFile($directory . '/openapi.yaml');
    }

    public function testInvalidJsonPointerEscapeFailsEarly(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    Broken:\n      \$ref: './schema.json#/\$defs/Bad~2Name'\n"));
        $this->write($directory . '/schema.json', '{"$defs":{}}');

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Invalid JSON Pointer escape');
        (new OpenApiLoader())->loadFile($directory . '/openapi.yaml');
    }

    public function testScalarReferenceTargetIsRejected(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    Broken:\n      \$ref: './schema.json#/\$defs/Scalar'\n"));
        $this->write($directory . '/schema.json', '{"$defs":{"Scalar":"not an object"}}');

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('an object or array is required');
        (new OpenApiLoader())->loadFile($directory . '/openapi.yaml');
    }

    public function testRemoteUriReferenceIsRejected(): void
    {
        $root = $this->createSpec("components:\n  schemas:\n    Remote:\n      \$ref: 'https://example.com/schema.yaml#/User'\n");

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Only local filesystem references are supported');
        (new OpenApiLoader())->loadFile($root);
    }

    public function testReferenceOutsideRootDirectoryIsRejectedByDefault(): void
    {
        $parent = $this->createDirectory();
        mkdir($parent . '/root');
        $this->write($parent . '/shared.yaml', "type: string\n");
        $this->write(
            $parent . '/root/openapi.yaml',
            $this->baseSpec("components:\n  schemas:\n    Shared:\n      \$ref: '../shared.yaml'\n"),
        );

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('outside the root document directory');
        (new OpenApiLoader())->loadFile($parent . '/root/openapi.yaml');
    }

    public function testReferenceOutsideRootDirectoryCanBeEnabled(): void
    {
        $parent = $this->createDirectory();
        mkdir($parent . '/root');
        $this->write($parent . '/shared.yaml', "type: string\n");
        $this->write(
            $parent . '/root/openapi.yaml',
            $this->baseSpec("components:\n  schemas:\n    Shared:\n      \$ref: '../shared.yaml'\n"),
        );

        $spec = (new OpenApiLoader(new LocalReferenceResolver(true)))->loadFile($parent . '/root/openapi.yaml');

        self::assertSame('string', $spec->components->schemas['Shared']->type);
    }

    public function testCircularExternalReferencesReportTheChain(): void
    {
        $directory = $this->createDirectory();
        $this->write($directory . '/openapi.yaml', $this->baseSpec("components:\n  schemas:\n    A:\n      \$ref: './a.yaml#/components/schemas/A'\n"));
        $this->write($directory . '/a.yaml', "components:\n  schemas:\n    A:\n      \$ref: './b.yaml#/components/schemas/B'\n");
        $this->write($directory . '/b.yaml', "components:\n  schemas:\n    B:\n      \$ref: './a.yaml#/components/schemas/A'\n");

        try {
            (new OpenApiLoader())->loadFile($directory . '/openapi.yaml');
            self::fail('Expected a circular reference error.');
        } catch (ReferenceResolutionException $exception) {
            self::assertStringContainsString('Circular external $ref detected', $exception->getMessage());
            self::assertStringContainsString('a.yaml#/components/schemas/A', $exception->getMessage());
            self::assertStringContainsString('b.yaml#/components/schemas/B', $exception->getMessage());
        }
    }

    public function testReferenceSiblingsAreRejectedExplicitly(): void
    {
        $root = $this->createSpec("components:\n  schemas:\n    Invalid:\n      \$ref: '#/components/schemas/Base'\n      description: ignored otherwise\n    Base:\n      type: string\n");

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Unsupported $ref siblings');
        (new OpenApiLoader())->loadFile($root);
    }

    public function testSchemaReferenceAnnotationsAndRecursiveReferencesArePreservedIn31(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'Node' => ['type' => 'object', 'properties' => [
                    'child' => [
                        '$ref' => '#/components/schemas/Node',
                        'description' => 'Nested node',
                        'readOnly' => true,
                        'deprecated' => true,
                        'x-custom' => ['$ref' => 'literal metadata'],
                    ],
                    'x-label' => ['$ref' => '#/components/schemas/Label', 'default' => 'label'],
                ]],
                'Label' => ['type' => 'string'],
            ]],
        ]);

        $spec = (new OpenApiLoader())->loadFile($root);
        $child = $spec->components->schemas['Node']->properties['child'];
        self::assertSame('#/components/schemas/Node', $child->ref);
        self::assertSame('Nested node', $child->description);
        self::assertTrue($child->readOnly);
        self::assertTrue($child->deprecated);
        self::assertSame(['$ref' => 'literal metadata'], $child->extensions['x-custom']);
        self::assertTrue($spec->components->schemas['Node']->properties['x-label']->hasDefault);
    }

    public function testExternalSchemaAnnotationsDoNotMutateSharedTargets(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => ['Holder' => ['type' => 'object', 'properties' => [
                'first' => ['$ref' => './models.json#/components/schemas/Value', 'description' => 'First usage'],
                'second' => ['$ref' => './models.json#/components/schemas/Value', 'description' => 'Second usage'],
            ]]]],
        ]);
        $this->write(dirname($root) . '/models.json', json_encode([
            'components' => ['schemas' => ['Value' => ['type' => 'string', 'description' => 'Shared']]],
        ], JSON_THROW_ON_ERROR));

        $spec = (new OpenApiLoader())->loadFile($root);
        self::assertSame('Shared', $spec->components->schemas['Value']->description);
        self::assertSame('First usage', $spec->components->schemas['Holder']->properties['first']->description);
        self::assertSame('Second usage', $spec->components->schemas['Holder']->properties['second']->description);
        self::assertSame('#/components/schemas/Value', $spec->components->schemas['Holder']->properties['first']->ref);
    }

    public function testSchemaSiblingConstraintsDoNotOverwriteReferencedConstraints(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'Base' => ['type' => 'string', 'maxLength' => 3],
                'Local' => ['$ref' => '#/components/schemas/Base', 'type' => 'string', 'maxLength' => 9],
                'External' => ['$ref' => './base.json', 'type' => 'string', 'maxLength' => 9],
                'Indirect' => ['$ref' => './wrapper.json', 'type' => 'string', 'maxLength' => 12],
            ]],
        ]);
        $this->write(dirname($root) . '/base.json', '{"type":"string","maxLength":3}');
        $this->write(dirname($root) . '/wrapper.json', '{"$ref":"./base.json","type":"string","maxLength":9}');

        $resolver = new LocalReferenceResolver();
        $spec = (new OpenApiLoader($resolver))->loadFile($root);
        self::assertSame(3, $spec->components->schemas['Base']->maxLength);
        self::assertNull($spec->components->schemas['Local']->ref);
        self::assertSame('string', $spec->components->schemas['Local']->type);
        self::assertSame(3, $spec->components->schemas['Local']->maxLength);
        self::assertSame([], $spec->components->schemas['Local']->allOf);
        self::assertSame(
            [realpath($root), '/components/schemas/Local/maxLength'],
            $resolver->sourceLocation('/components/schemas/Local/allOf/1/maxLength'),
        );
        self::assertSame(3, $spec->components->schemas['External']->maxLength);
        self::assertSame('string', $spec->components->schemas['External']->type);
        self::assertSame(3, $spec->components->schemas['Indirect']->maxLength);
        self::assertSame('string', $spec->components->schemas['Indirect']->type);
        self::assertSame([], $spec->components->schemas['Indirect']->allOf);
        self::assertSame(
            [realpath(dirname($root) . '/wrapper.json'), '/maxLength'],
            $resolver->sourceLocation('/components/schemas/Indirect/allOf/0/allOf/1/maxLength'),
        );
        self::assertSame(
            [realpath($root), '/components/schemas/Indirect/maxLength'],
            $resolver->sourceLocation('/components/schemas/Indirect/allOf/1/maxLength'),
        );
    }

    public function testScalarAllOfIntersectionsCombineBoundsEnumsAndPatterns(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'Base' => [
                    'type' => 'string',
                    'minLength' => 2,
                    'maxLength' => 20,
                    'pattern' => '^[a-z]+$',
                    'enum' => ['aaaa', 'aaaaa', 'abcdef'],
                ],
                'Constrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/Base'],
                        [
                            'type' => 'string',
                            'minLength' => 4,
                            'maxLength' => 10,
                            'pattern' => '^[a-z]{4,}$',
                            'enum' => ['aaaaa', 'zzzzzz'],
                        ],
                    ],
                ],
                'NumberBase' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                'NumberConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NumberBase'],
                        [
                            'type' => 'number',
                            'minimum' => 20,
                            'exclusiveMinimum' => true,
                            'maximum' => 80,
                            'exclusiveMaximum' => true,
                        ],
                    ],
                ],
                'MultipleBase' => ['type' => 'integer', 'multipleOf' => 6],
                'MultipleConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/MultipleBase'],
                        ['type' => 'integer', 'multipleOf' => 8],
                    ],
                ],
                'NullableBase' => ['type' => ['string', 'null'], 'maxLength' => 20],
                'NullableConstrained' => [
                    '$ref' => '#/components/schemas/NullableBase',
                    'minLength' => 3,
                ],
                'ArrayBase' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 10,
                    'items' => ['type' => 'string', 'minLength' => 2],
                ],
                'ArrayConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/ArrayBase'],
                        [
                            'type' => 'array',
                            'maxItems' => 4,
                            'uniqueItems' => true,
                            'items' => ['type' => 'string', 'maxLength' => 8],
                        ],
                    ],
                ],
                'ObjectBase' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string', 'minLength' => 2]],
                ],
                'ObjectConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/ObjectBase'],
                        [
                            'type' => 'object',
                            'required' => ['label'],
                            'properties' => [
                                'name' => ['type' => 'string', 'maxLength' => 6],
                                'label' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ]],
        ]);

        $spec = (new OpenApiLoader())->loadFile($root);
        $string = $spec->components->schemas['Constrained'];
        self::assertSame('string', $string->type);
        self::assertSame(4, $string->minLength);
        self::assertSame(10, $string->maxLength);
        self::assertSame(['aaaaa'], $string->enum);
        self::assertSame(['^[a-z]+$', '^[a-z]{4,}$'], $string->patterns);
        self::assertSame([], $string->allOf);

        $number = $spec->components->schemas['NumberConstrained'];
        self::assertSame('number', $number->type);
        self::assertSame(20, $number->minimum);
        self::assertTrue($number->exclusiveMinimum);
        self::assertSame(80, $number->maximum);
        self::assertTrue($number->exclusiveMaximum);

        $multiple = $spec->components->schemas['MultipleConstrained'];
        self::assertSame('integer', $multiple->type);
        self::assertSame(24, $multiple->multipleOf);
        self::assertSame([], $multiple->allOf);

        $nullable = $spec->components->schemas['NullableConstrained'];
        self::assertSame('string', $nullable->type);
        self::assertTrue($nullable->nullable);
        self::assertSame(3, $nullable->minLength);
        self::assertSame([], $nullable->allOf);

        $array = $spec->components->schemas['ArrayConstrained'];
        self::assertSame('array', $array->type);
        self::assertSame(1, $array->minItems);
        self::assertSame(4, $array->maxItems);
        self::assertTrue($array->uniqueItems);
        self::assertSame(2, $array->items?->minLength);
        self::assertSame(8, $array->items?->maxLength);
        self::assertSame([], $array->allOf);

        $object = $spec->components->schemas['ObjectConstrained'];
        self::assertSame(2, $object->properties['name']->minLength);
        self::assertSame(6, $object->properties['name']->maxLength);
        self::assertSame(['name'], $spec->components->schemas['ObjectBase']->required);
        self::assertSame(['label'], $object->allOf[1]->required);
        self::assertCount(2, $object->allOf);
    }

    public function testOpenApi30NullableIsNotRemovedByAnUnconstrainedIntersectionBranch(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'NullableName' => ['type' => 'string', 'nullable' => true, 'maxLength' => 20],
                'StillNullable' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NullableName'],
                        ['maxLength' => 10],
                    ],
                ],
                'NotNullable' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NullableName'],
                        ['type' => 'string', 'minLength' => 4],
                    ],
                ],
            ]],
        ]);
        $document = json_decode((string) file_get_contents($root), true, 512, JSON_THROW_ON_ERROR);
        $document['openapi'] = '3.0.3';
        $this->write($root, json_encode($document, JSON_THROW_ON_ERROR));

        $spec = (new OpenApiLoader())->loadFile($root);

        self::assertTrue($spec->components->schemas['StillNullable']->nullable);
        self::assertFalse($spec->components->schemas['NotNullable']->nullable);
    }

    public function testReferenceObjectDescriptionsOverrideOnlyTheUsage(): void
    {
        $root = $this->createJsonSpec([
            'components' => [
                'responses' => [
                    'Base' => ['description' => 'Original', 'content' => ['application/json' => ['schema' => ['type' => 'string']]]],
                    'Alias' => ['$ref' => '#/components/responses/Base'],
                ],
            ],
            'paths' => ['/value' => ['get' => ['responses' => [
                'default' => ['$ref' => '#/components/responses/Alias', 'description' => 'Usage', 'summary' => 'Summary'],
                '2XX' => ['$ref' => '#/components/responses/Base'],
            ]]]],
        ]);

        $spec = (new OpenApiLoader())->loadFile($root);
        self::assertSame('Usage', $spec->paths['/value']->get->responses['default']->description);
        self::assertSame('Original', $spec->paths['/value']->get->responses['2XX']->description);
        self::assertSame('Original', $spec->components->responses['Base']->description);
        self::assertSame('string', $spec->paths['/value']->get->responses['default']->content['application/json']->schema->type);
    }

    public function testNonSchemaReferenceObjectsRejectAssertionSiblingsIn31(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['responses' => [
                'Base' => ['description' => 'Base'],
                'Invalid' => ['$ref' => '#/components/responses/Base', 'required' => true],
            ]],
        ]);
        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Unsupported $ref siblings');
        (new OpenApiLoader())->loadFile($root);
    }

    public function testExternalParameterAndRequestBodyDescriptionsAreOverridden(): void
    {
        $root = $this->createJsonSpec([
            'paths' => ['/value' => ['post' => [
                'parameters' => [['$ref' => './shared.json#/components/parameters/Query', 'description' => 'Usage query']],
                'requestBody' => ['$ref' => './shared.json#/components/requestBodies/Body', 'description' => 'Usage body'],
                'responses' => ['204' => ['description' => 'Done']],
            ]]],
        ]);
        $this->write(dirname($root) . '/shared.json', json_encode([
            'components' => [
                'parameters' => ['Query' => ['name' => 'query', 'in' => 'query', 'description' => 'Original query', 'schema' => ['type' => 'string']]],
                'requestBodies' => ['Body' => ['description' => 'Original body', 'required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'string']]]]],
            ],
        ], JSON_THROW_ON_ERROR));

        $spec = (new OpenApiLoader())->loadFile($root);
        $operation = $spec->paths['/value']->post;
        self::assertSame('Usage query', $operation->parameters[0]->description);
        self::assertSame('Original query', $spec->components->parameters['Query']->description);
        self::assertSame('Usage body', $operation->requestBody->description);
        self::assertTrue($operation->requestBody->required);
        self::assertSame('Original body', $spec->components->requestBodies['Body']->description);
    }

    public function testInlinedExternalAnnotationsKeepTheirOriginalSourceLocations(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'Value' => ['$ref' => './value.json#/$defs/Value', 'description' => 'Usage description'],
            ]],
        ]);
        $this->write(dirname($root) . '/value.json', '{"$defs":{"Value":{"type":"string","description":"Original","minLength":2}}}');
        $resolver = new LocalReferenceResolver();
        $resolver->resolve($root);

        self::assertSame([realpath($root), '/components/schemas/Value/description'], $resolver->sourceLocation('/components/schemas/Value/description'));
        self::assertSame(
            [realpath(dirname($root) . '/value.json'), '/$defs/Value/minLength'],
            $resolver->sourceLocation('/components/schemas/Value/minLength'),
        );
    }

    public function testLiteralReferenceKeysInExamplesAndDefaultsAreNotResolved(): void
    {
        $literal = ['$ref' => 'https://example.test/not-a-reference', 'description' => 'Data'];
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'Value' => ['type' => 'object', 'example' => $literal, 'default' => $literal],
                'x-Value' => ['$ref' => '#/components/schemas/Value', 'description' => 'Referenced schema'],
            ]],
        ]);

        $spec = (new OpenApiLoader())->loadFile($root);
        self::assertSame($literal, $spec->components->schemas['Value']->example);
        self::assertSame($literal, $spec->components->schemas['Value']->default);
        self::assertSame('#/components/schemas/Value', $spec->components->schemas['x-Value']->ref);
    }

    /** @param array<string, mixed> $extra */
    private function createJsonSpec(array $extra): string
    {
        $root = $this->createDirectory() . '/openapi.json';
        $this->write($root, json_encode(array_replace([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'paths' => (object) [],
        ], $extra), JSON_THROW_ON_ERROR));

        return $root;
    }

    private function createSpec(string $extra): string
    {
        $directory = $this->createDirectory();
        $path = $directory . '/openapi.yaml';
        $this->write($path, $this->baseSpec($extra));

        return $path;
    }

    private function baseSpec(string $extra): string
    {
        return "openapi: 3.0.0\ninfo:\n  title: Test\n  version: 1.0.0\npaths: {}\n" . $extra;
    }

    private function createDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/openapi-ref-' . uniqid('', true);
        mkdir($directory);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function write(string $path, string $contents): void
    {
        self::assertNotFalse(file_put_contents($path, $contents));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}

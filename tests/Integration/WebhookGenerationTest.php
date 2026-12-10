<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\OperationFilter;
use MaxBeckers\OpenApiGenerator\Generator\OperationContextBuilder;
use MaxBeckers\OpenApiGenerator\Generator\SchemaResolver;
use MaxBeckers\OpenApiGenerator\Generator\TemplateEngine;
use MaxBeckers\OpenApiGenerator\Generator\WebhookGenerator;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\StructureValidator;
use PHPUnit\Framework\TestCase;
use FilesystemIterator;

class WebhookGenerationTest extends TestCase
{
    public function testServiceWritesProviderAndConsumerWebhookContractsWithoutNormalApiGeneration(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openapi-webhook-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $documentPath = $directory . DIRECTORY_SEPARATOR . 'openapi.json';
        file_put_contents($documentPath, json_encode([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Webhook API', 'version' => '1.0.0'],
            'paths' => [],
            'webhooks' => [
                'pet-created' => [
                    'post' => [
                        'operationId' => 'petCreated',
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]],
                        ],
                        'responses' => ['202' => ['description' => 'Accepted']],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
            $config = new GeneratorConfig();
            $config->specFile = basename($documentPath);
            $config->outputDir = $directory . DIRECTORY_SEPARATOR . 'generated';
            $config->modelNamespace = 'Generated\\Model';
            $config->apiNamespace = 'Generated\\Api';
            $config->apiOutputDir = '';
            $config->generationTarget = GenerationTarget::Server;
            $diagnostics = $service->generate($config, $directory);
            self::assertNotContains('feature.unsupported', array_column($diagnostics->all(), 'code'));
            self::assertFileExists($config->outputDir . DIRECTORY_SEPARATOR . 'Server' . DIRECTORY_SEPARATOR . 'WebhookProviderInterface.php');
            $metadata = file_get_contents($config->outputDir . DIRECTORY_SEPARATOR . 'Server' . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php');
            self::assertIsString($metadata);
            self::assertStringContainsString("'security' => []", $metadata);

            $config->generationTarget = GenerationTarget::Client;
            $service->generate($config, $directory);
            self::assertFileExists($config->outputDir . DIRECTORY_SEPARATOR . 'Client' . DIRECTORY_SEPARATOR . 'WebhookHandlerInterface.php');
        } finally {
            $this->removeTree($directory);
        }
    }

    public function testTopLevelWebhookProducesTypedProviderAndHandlerContracts(): void
    {
        $document = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Webhook API', 'version' => '1.0.0'],
            'paths' => [],
            'webhooks' => [
                'pet-created' => [
                    'post' => [
                        'operationId' => 'petCreated',
                        'summary' => 'A pet was created.',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/Pet'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '202' => [
                                'description' => 'Accepted',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/Acknowledgement'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                    'Acknowledgement' => ['type' => 'object', 'properties' => ['received' => ['type' => 'boolean']]],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();
        (new StructureValidator())->validate($document, $diagnostics);
        self::assertFalse($diagnostics->hasErrors());
        $spec = (new OpenApiLoader())->load($document);

        self::assertArrayHasKey('pet-created', $spec->webhooks);
        self::assertNotNull($spec->webhooks['pet-created']->post);
        $filtered = (new OperationFilter())->filter($spec, includeOperationIds: ['petCreated']);
        self::assertArrayHasKey('pet-created', $filtered->webhooks);
        self::assertArrayHasKey('Pet', $filtered->components->schemas);
        self::assertArrayHasKey('Acknowledgement', $filtered->components->schemas);

        $config = new GeneratorConfig();
        $config->modelNamespace = 'Generated\\Model';
        $config->apiNamespace = 'Generated\\Api';
        $config->generationTarget = GenerationTarget::Server;
        $context = $this->buildWebhookContext($config, $spec);
        $engine = new TemplateEngine(dirname(__DIR__, 2) . '/templates', '8.2');

        $providerFiles = (new WebhookGenerator($config, $engine))->generate($context);
        $provider = reset($providerFiles);
        self::assertStringContainsString('function sendPetCreated(Pet $payload): Acknowledgement;', $provider);
        self::assertStringContainsString('Response mapping: 202 => Acknowledgement', $provider);

        $config->generationTarget = GenerationTarget::Client;
        $context = $this->buildWebhookContext($config, $spec);
        $handlerFiles = (new WebhookGenerator($config, $engine))->generate($context);
        $handler = reset($handlerFiles);
        self::assertStringContainsString('function handlePetCreated(Pet $payload): Acknowledgement;', $handler);
        self::assertStringContainsString('Response mapping: 202 => Acknowledgement', $handler);
    }

    private function buildWebhookContext(GeneratorConfig $config, \MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec $spec): \MaxBeckers\OpenApiGenerator\Generator\Context\WebhookGroupContext
    {
        $naming = new NamingStrategy($config);
        $resolver = new SchemaResolver($naming);
        $resolver->resolve($spec->components);

        return (new OperationContextBuilder($config, $naming, $resolver))->buildWebhooks($spec);
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new FilesystemIterator($directory);
        foreach ($items as $item) {
            $item->isDir() ? $this->removeTree($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationSecurityMetadataTest extends TestCase
{
    use GeneratedCodeTestSupport;

    protected function setUp(): void
    {
        $this->initializeGeneratedCodeTestSupport();
    }

    protected function tearDown(): void
    {
        $this->removeGeneratedCodeOutput();
    }

    #[DataProvider('targets')]
    public function testEffectiveRequirementsForAllTargets(
        GenerationTarget $target,
        FrameworkTarget $framework,
        HttpClientAdapter $adapter,
        bool $generateSecuritySchemes,
    ): void {
        $config = $this->config();
        $config->generationTarget = $target;
        $config->frameworkTarget = $framework;
        $config->httpClient = $adapter;
        $config->generateSecuritySchemes = $generateSecuritySchemes;
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures');
        $metadataPath = $output . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php';
        self::assertFileExists($metadataPath);
        require $metadataPath;
        $class = $config->apiNamespace . '\\OperationSecurityMetadata';

        $inherited = [
            ['oauth' => ['read:items', 'write:items'], 'apiKey' => []],
            ['openId' => ['profile']],
        ];
        self::assertSame([
            'paths' => [
                '/items' => [
                    'get' => ['operationId' => 'listItems', 'security' => $inherited],
                    'post' => ['operationId' => 'createItems', 'security' => [
                        ['oauth' => ['write:items']],
                        ['apiKey' => [], 'openId' => ['email']],
                    ]],
                ],
                '/public' => ['get' => ['operationId' => 'publicItems', 'security' => []]],
                '/optional' => ['get' => ['operationId' => null, 'security' => [[], ['oauth' => ['read:items']]]]],
                '/notice' => ['post' => ['operationId' => 'postNotice', 'security' => $inherited]],
            ],
            'webhooks' => [
                '/notice' => ['post' => ['operationId' => 'noticeWebhook', 'security' => [['apiKey' => []]]]],
                'inherited' => ['post' => ['operationId' => 'inheritedWebhook', 'security' => $inherited]],
            ],
        ], $class::OPERATIONS);
        $this->assertAllGeneratedFilesLint($output);
    }

    /** @return iterable<string, array{GenerationTarget, FrameworkTarget, HttpClientAdapter, bool}> */
    public static function targets(): iterable
    {
        foreach (FrameworkTarget::cases() as $framework) {
            yield 'server-' . $framework->value => [GenerationTarget::Server, $framework, HttpClientAdapter::SymfonyHttpClient, false];
        }
        foreach (HttpClientAdapter::cases() as $adapter) {
            foreach ([true, false] as $security) {
                yield 'client-' . $adapter->value . '-' . (int) $security => [GenerationTarget::Client, FrameworkTarget::None, $adapter, $security];
            }
        }
    }

    public function testFilteringAppliesToPathsAndWebhooks(): void
    {
        $config = $this->config();
        $config->includeOperationIds = ['listItems', 'noticeWebhook'];
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures');
        $metadataPath = $output . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php';
        require $metadataPath;
        $class = $config->apiNamespace . '\\OperationSecurityMetadata';

        self::assertSame([
            'paths' => [
                '/items' => ['get' => ['operationId' => 'listItems', 'security' => [
                    ['oauth' => ['read:items', 'write:items'], 'apiKey' => []],
                    ['openId' => ['profile']],
                ]]],
            ],
            'webhooks' => [
                '/notice' => ['post' => ['operationId' => 'noticeWebhook', 'security' => [['apiKey' => []]]]],
            ],
        ], $class::OPERATIONS);
    }

    public function testWebhookOnlyOutputUsesDefaultDirectoryAndInheritsSecurity(): void
    {
        $config = $this->config();
        $config->includeOperationIds = ['inheritedWebhook'];
        $config->apiOutputDir = '';
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures');
        $metadataPath = $output . DIRECTORY_SEPARATOR . 'Server' . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php';
        self::assertFileExists($metadataPath);
        require $metadataPath;
        $class = $config->apiNamespace . '\\OperationSecurityMetadata';

        self::assertSame([
            'paths' => [],
            'webhooks' => [
                'inherited' => ['post' => ['operationId' => 'inheritedWebhook', 'security' => [
                    ['oauth' => ['read:items', 'write:items'], 'apiKey' => []],
                    ['openId' => ['profile']],
                ]]],
            ],
        ], $class::OPERATIONS);
    }

    public function testMetadataClassCollisionIsReported(): void
    {
        $config = $this->config();
        $config->modelNamespace = $config->apiNamespace;
        $config->modelOutputDir = $config->apiOutputDir;
        $diagnostics = (new OpenApiService(new OpenApiLoader(), new FileWriter()))->validate($config, __DIR__ . '/../Fixtures');

        self::assertContains('name.symbol-collision', array_column($diagnostics->all(), 'code'));
        self::assertContains('name.file-collision', array_column($diagnostics->all(), 'code'));
    }

    public function testMetadataCanBeLoadedWithoutDependencies(): void
    {
        $config = $this->config();
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures');
        $path = $output . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php';
        $code = 'require ' . var_export($path, true) . '; echo json_encode(constant('
            . var_export($config->apiNamespace . '\\OperationSecurityMetadata::OPERATIONS', true) . '));';
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);
        self::assertIsString($stdout);
        $metadata = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['write:items'], $metadata['paths']['/items']['post']['security'][0]['oauth']);
    }

    public function testNoMetadataIsGeneratedWhenNoOperationsRemain(): void
    {
        $config = $this->config();
        $config->includeOperationIds = ['notFound'];
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures');
        self::assertFileDoesNotExist($output . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php');
    }

    private function config(): GeneratorConfig
    {
        $config = new GeneratorConfig();
        $config->specFile = 'security-metadata.yaml';
        $config->modelNamespace = 'Generated\\Model';
        $config->apiNamespace = 'Generated\\Api';
        $config->apiOutputDir = 'Api';

        return $config;
    }
}

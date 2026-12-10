<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\IncompleteTestError;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ContractTestScaffoldTest extends TestCase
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

    public function testScaffoldContainsOfflineRequestResponseAndStatusCases(): void
    {
        $namespace = 'Generated\\ContractTests' . bin2hex(random_bytes(5));
        $config = new GeneratorConfig();
        $config->specFile = 'contract-test-scaffold.yaml';
        $modelNamespace = 'Generated\\ContractModels' . bin2hex(random_bytes(5));
        $config->modelNamespace = $modelNamespace;
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = 'Generated\\ContractApi' . bin2hex(random_bytes(5));
        $config->apiOutputDir = 'Api';
        $config->generationTarget = GenerationTarget::Server;
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->generateContractTests = true;
        $config->contractTestNamespace = $namespace;
        $config->contractTestOutputDir = 'ContractTests';

        $outputDir = $this->generateCode($config, __DIR__ . '/../Fixtures', false);
        $this->assertAllGeneratedFilesLint($outputDir);

        $testFile = $outputDir . DIRECTORY_SEPARATOR . 'ContractTests' . DIRECTORY_SEPARATOR . 'WidgetsApiContractTest.php';
        self::assertFileExists($testFile);
        $source = (string) file_get_contents($testFile);
        self::assertStringContainsString('createWidget', $source);
        self::assertStringContainsString('/widgets', $source);
        self::assertStringContainsString('requestBody', $source);
        self::assertStringContainsString("'204'", $source);
        self::assertStringContainsString("'400'", $source);
        self::assertStringContainsString('NativeMethod', $source);
        self::assertStringContainsString('no network calls are made.', strtolower($source));

        require_once $testFile;
        $testClass = $namespace . '\\WidgetsApiContractTest';
        $method = 'testContractDocumentsRequestsAndResponses';
        self::assertCount(1, iterator_to_array($testClass::operationContracts()));

        foreach ($testClass::operationContracts() as [$contract]) {
            $test = new $testClass($method);
            $test->{$method}($contract);

            $invalidContract = $contract;
            $invalidContract['method'] = 'CONNECT';
            $failed = false;
            try {
                (new $testClass($method))->{$method}($invalidContract);
            } catch (AssertionFailedError) {
                $failed = true;
            }
            self::assertTrue($failed, 'Unsupported contract method should fail the generated scaffold.');

            $invalidContract = $contract;
            $invalidContract['responses'][0]['category'] = 'error';
            $failed = false;
            try {
                (new $testClass($method))->{$method}($invalidContract);
            } catch (AssertionFailedError) {
                $failed = true;
            }
            self::assertTrue($failed, 'A response status with the wrong category should fail the generated scaffold.');
        }

        $modelFile = $outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        require_once $modelFile;
        $modelClass = $modelNamespace . '\\Widget';
        $validModel = $modelClass::fromArray(['id' => 'AB', 'name' => 'Valid']);
        $invalidModel = $modelClass::fromArray(['id' => 'A', 'name' => 'Valid']);
        $validAssertion = new ReflectionMethod($testClass, 'assertNativeModelIsValid');
        $invalidAssertion = new ReflectionMethod($testClass, 'assertNativeModelIsInvalid');
        $validAssertion->invoke($test, $validModel);
        $invalidAssertion->invoke($test, $invalidModel, ['id must have length >= 2.']);

        $unsupported = new GeneratorConfig();
        $unsupported->validationStrategy = ValidationStrategy::None;
        $unsupported->generateContractTests = true;
        $unsupported->contractTestNamespace = 'Generated\\Unsupported' . bin2hex(random_bytes(5));
        $unsupported->contractTestOutputDir = 'Unsupported';
        $unsupported->specFile = 'contract-test-scaffold.yaml';
        $unsupported->modelNamespace = $modelNamespace;
        $unsupported->modelOutputDir = 'Model';
        $unsupported->apiNamespace = $config->apiNamespace;
        $unsupported->apiOutputDir = 'Api';
        $unsupported->generationTarget = GenerationTarget::Server;
        $unsupportedOutput = $this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . 'unsupported';
        $unsupported->outputDir = $unsupportedOutput;
        (new \MaxBeckers\OpenApiGenerator\Service\OpenApiService(
            new \MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader(),
            new \MaxBeckers\OpenApiGenerator\FileWriter\FileWriter(),
        ))->generate($unsupported, __DIR__ . '/../Fixtures');
        $unsupportedTestFile = $unsupportedOutput . DIRECTORY_SEPARATOR . 'Unsupported' . DIRECTORY_SEPARATOR . 'WidgetsApiContractTest.php';
        require_once $unsupportedTestFile;
        $unsupportedClass = $unsupported->contractTestNamespace . '\\WidgetsApiContractTest';
        $unsupportedTest = new $unsupportedClass($method);
        try {
            (new ReflectionMethod($unsupportedClass, 'assertNativeModelIsValid'))->invoke($unsupportedTest, $validModel);
            self::fail('Unsupported validation strategies must not report a passing schema check.');
        } catch (IncompleteTestError) {
            self::assertTrue(true);
        }
    }
}

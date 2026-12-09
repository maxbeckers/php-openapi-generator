<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Config;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\PropertyNaming;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use PHPUnit\Framework\TestCase;

class GeneratorConfigTest extends TestCase
{
    public function testPhpVersionDefaultsToRunningPhpVersion(): void
    {
        self::assertSame(PHP_VERSION, (new GeneratorConfig())->phpVersion);
    }

    public function testPhpVersionCanBeOverriddenDirectly(): void
    {
        $config = new GeneratorConfig();
        $config->phpVersion = '8.4.22';

        self::assertSame('8.4.22', $config->phpVersion);
    }

    public function testPhpVersionCanBeOverriddenFluently(): void
    {
        $config = new GeneratorConfig();

        self::assertSame($config, $config->setPhpVersion('9.0'));
        self::assertSame('9.0', $config->phpVersion);
    }

    public function testPropertyPresenceModeDefaultsToNullAndCanBeSetFluently(): void
    {
        $config = new GeneratorConfig();

        self::assertSame(PropertyPresenceMode::Null, $config->propertyPresenceMode);
        self::assertSame($config, $config->setPropertyPresenceMode(PropertyPresenceMode::Sentinel));
        self::assertSame(PropertyPresenceMode::Sentinel, $config->propertyPresenceMode);
    }

    public function testNamingConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->classSuffix = 'Dto';
        self::assertSame('Dto', $config->naming->classSuffix);

        $config->naming->propertyNaming = PropertyNaming::SnakeCase;
        self::assertSame(PropertyNaming::SnakeCase, $config->propertyNaming);

        $config->setReservedWordSuffix('Safe');
        self::assertSame('Safe', $config->naming->reservedWordSuffix);
    }

    public function testModelConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->generateFromArray = false;
        self::assertFalse($config->model->generateFromArray);

        $config->model->dateClass = 'DateOnly';
        self::assertSame('DateOnly', $config->dateClass);

        $config->setTypeMapping(['uuid' => 'string']);
        self::assertSame(['uuid' => 'string'], $config->model->typeMapping);
    }

    public function testValidationConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->strictSpecValidation = true;
        self::assertTrue($config->validation->strictSpecValidation);

        $config->validation->symfonyRawMultipartMaxBytes = 1024;
        self::assertSame(1024, $config->symfonyRawMultipartMaxBytes);

        $config->setValidationStrategy(ValidationStrategy::NativeMethod);
        self::assertSame(
            ValidationStrategy::NativeMethod,
            $config->validation->validationStrategy,
        );
    }

    public function testOutputConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->output->outputDir = 'build';
        self::assertSame('build', $config->outputDir);

        $config->setPhpVersion('8.4');
        self::assertSame('8.4', $config->output->phpVersion);

        $config->modelOutputDir = 'GeneratedModels';
        self::assertSame('GeneratedModels', $config->output->modelOutputDir);
    }

    public function testFilterConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->includeTags = ['pets'];
        self::assertSame(['pets'], $config->filter->includeTags);

        $config->filter->excludePaths = ['/internal/*'];
        self::assertSame(['/internal/*'], $config->excludePaths);

        $config->setIncludeOperationIds(['listPets']);
        self::assertSame(['listPets'], $config->filter->includeOperationIds);
    }

    public function testApiConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->generationTarget = GenerationTarget::Client;
        self::assertSame(GenerationTarget::Client, $config->api->generationTarget);

        $config->api->typedResponses = true;
        self::assertTrue($config->typedResponses);

        $config->setApiNamespace('Generated\\Api');
        self::assertSame('Generated\\Api', $config->api->apiNamespace);
    }

    public function testContractTestConfigAndLegacyPropertiesShareState(): void
    {
        $config = new GeneratorConfig();

        $config->generateContractTests = true;
        self::assertTrue($config->contractTests->generateContractTests);

        $config->contractTests->contractTestNamespace = 'Tests\\Generated';
        self::assertSame('Tests\\Generated', $config->contractTestNamespace);

        $config->setContractTestOutputDir('tests/contract');
        self::assertSame('tests/contract', $config->contractTests->contractTestOutputDir);
    }

    public function testClonedConfigGetsIndependentSubConfigState(): void
    {
        $config = new GeneratorConfig();
        $config->classSuffix = 'Dto';
        $config->strictSpecValidation = true;
        $config->includeTags = ['public'];
        $config->typedResponses = true;
        $config->contractTestNamespace = 'Generated\\Tests';

        $clone = clone $config;
        $clone->classSuffix = 'Model';
        $clone->strictSpecValidation = false;
        $clone->filter->includeTags[] = 'internal';
        $clone->api->typedResponses = false;
        $clone->contractTests->contractTestNamespace = 'Other\\Tests';

        self::assertSame('Dto', $config->naming->classSuffix);
        self::assertTrue($config->validation->strictSpecValidation);
        self::assertSame(['public'], $config->filter->includeTags);
        self::assertTrue($config->api->typedResponses);
        self::assertSame('Generated\\Tests', $config->contractTests->contractTestNamespace);
        self::assertSame('Model', $clone->naming->classSuffix);
        self::assertFalse($clone->validation->strictSpecValidation);
        self::assertSame(['public', 'internal'], $clone->filter->includeTags);
        self::assertFalse($clone->api->typedResponses);
        self::assertSame('Other\\Tests', $clone->contractTests->contractTestNamespace);
    }
}

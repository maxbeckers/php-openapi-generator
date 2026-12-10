<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\ConfigCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\ConfigValueCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\JsonResponseMediaTypeCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\MultipartLimitCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\PropertyPresenceCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\StringEntriesCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\TargetMappingCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\ValidationStrategyCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Config\UnknownOptionCheck;
use PHPUnit\Framework\TestCase;
use AllowDynamicProperties;

final class ConfigChecksTest extends TestCase
{
    public function testConfigValueCheckAcceptsSupportedPhpAndRejectsInvalidValues(): void
    {
        $config = new GeneratorConfig();
        $config->phpVersion = '8.2.0';
        $diagnostics = $this->check(new ConfigValueCheck(), $config);
        self::assertSame([], $diagnostics->all());

        $config->phpVersion = '8.1';
        $config->modelNamespace = 'Invalid\\2Namespace';
        $config->outputDir = ' ';
        $diagnostics = $this->check(new ConfigValueCheck(), $config);
        self::assertSame(
            ['/modelNamespace', '/outputDir', '/phpVersion'],
            array_column($diagnostics->all(), 'pointer'),
        );
        self::assertSame(['config.invalid', 'config.invalid', 'config.invalid'], array_column($diagnostics->all(), 'code'));
    }

    public function testStringEntriesCheckReportsEveryInvalidEntry(): void
    {
        $config = new GeneratorConfig();
        $config->includeTags = ['pets', 42];
        $config->typeMapping = ['uuid' => 'string', 'date' => false];

        $diagnostics = $this->check(new StringEntriesCheck(), $config);

        self::assertSame(['/includeTags/1', '/typeMapping/date'], array_column($diagnostics->all(), 'pointer'));
        self::assertSame(['config.type', 'config.type'], array_column($diagnostics->all(), 'code'));
    }

    public function testMultipartLimitCheckRequiresFinitePositiveLimits(): void
    {
        $config = new GeneratorConfig();
        $config->symfonyRawMultipartMaxBytes = 0;
        $config->symfonyRawMultipartMaxFileBytes = PHP_INT_MAX;

        $diagnostics = $this->check(new MultipartLimitCheck(), $config);

        self::assertSame(
            ['/symfonyRawMultipartMaxBytes', '/symfonyRawMultipartMaxFileBytes'],
            array_column($diagnostics->all(), 'pointer'),
        );

        $config->symfonyRawMultipartMaxBytes = 1;
        $config->symfonyRawMultipartMaxFileBytes = PHP_INT_MAX - 1;
        self::assertSame([], $this->check(new MultipartLimitCheck(), $config)->all());
    }

    public function testTargetMappingCheckAppliesOnlyToClientsAndPsr15Servers(): void
    {
        $config = new GeneratorConfig();
        $config->generateFromArray = false;
        $config->generateToArray = true;

        $config->generationTarget = GenerationTarget::Server;
        $config->frameworkTarget = FrameworkTarget::Psr15;
        $diagnostics = $this->check(new TargetMappingCheck(), $config);
        self::assertSame('config.psr15-mapping', $diagnostics->all()[0]->code);

        $config->generationTarget = GenerationTarget::Client;
        $config->frameworkTarget = FrameworkTarget::None;
        $diagnostics = $this->check(new TargetMappingCheck(), $config);
        self::assertSame('config.client-mapping', $diagnostics->all()[0]->code);
        self::assertSame('warning', $diagnostics->all()[0]->severity);

        $config->generationTarget = GenerationTarget::Server;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        self::assertSame([], $this->check(new TargetMappingCheck(), $config)->all());
    }

    public function testJsonResponseMediaTypesMustBeConcreteAndNotEventStreams(): void
    {
        $config = new GeneratorConfig();
        $config->jsonResponseMediaTypes = [
            'application/problem+json',
            'text/plain',
            'text/event-stream',
            'application/json; charset=utf-8',
            'bad media type',
        ];

        $diagnostics = $this->check(new JsonResponseMediaTypeCheck(), $config);

        self::assertSame(
            ['/jsonResponseMediaTypes/2', '/jsonResponseMediaTypes/3', '/jsonResponseMediaTypes/4'],
            array_column($diagnostics->all(), 'pointer'),
        );
        self::assertSame(
            ['config.json-response-media-type', 'config.json-response-media-type', 'config.json-response-media-type'],
            array_column($diagnostics->all(), 'code'),
        );
        self::assertSame(['error', 'error', 'error'], array_column($diagnostics->all(), 'severity'));
    }

    public function testSentinelPresenceRequiresCompleteMappingAndCompatibleValidation(): void
    {
        $config = new GeneratorConfig();
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $config->generateConstructor = false;
        $config->generateToArray = true;
        $config->generateFromArray = true;
        $config->validationStrategy = ValidationStrategy::SymfonyConstraints;

        $diagnostics = $this->check(new PropertyPresenceCheck(), $config);

        self::assertSame(
            ['config.property-presence-mapping', 'config.property-presence-validation'],
            array_column($diagnostics->all(), 'code'),
        );

        $config->propertyPresenceMode = PropertyPresenceMode::Null;
        self::assertSame([], $this->check(new PropertyPresenceCheck(), $config)->all());
    }

    public function testValidationStrategyCheckReportsDisabledAndIncompatibleStrategies(): void
    {
        $config = new GeneratorConfig();
        $config->validateServerRequest = true;
        $diagnostics = $this->check(new ValidationStrategyCheck(), $config);
        self::assertSame('config.validation-disabled', $diagnostics->all()[0]->code);
        self::assertSame('warning', $diagnostics->all()[0]->severity);

        $config->validationStrategy = ValidationStrategy::LaravelValidation;
        $config->generationTarget = GenerationTarget::Server;
        $config->frameworkTarget = FrameworkTarget::Psr15;
        $diagnostics = $this->check(new ValidationStrategyCheck(), $config);
        self::assertSame('config.validation-incompatible', $diagnostics->all()[0]->code);
        self::assertSame('error', $diagnostics->all()[0]->severity);

        $config->frameworkTarget = FrameworkTarget::Laravel;
        self::assertSame([], $this->check(new ValidationStrategyCheck(), $config)->all());
    }

    public function testUnknownOptionCheckFindsOnlyDynamicConfigurationProperties(): void
    {
        $config = new #[AllowDynamicProperties] class () extends GeneratorConfig {
        };
        $config->generateFormArray = true;

        $diagnostics = $this->check(new UnknownOptionCheck(), $config);

        self::assertCount(1, $diagnostics->all());
        self::assertSame('config.unknown-option', $diagnostics->all()[0]->code);
        self::assertSame('/generateFormArray', $diagnostics->all()[0]->pointer);
    }

    private function check(
        ConfigCheck $check,
        GeneratorConfig $config,
    ): DiagnosticBag {
        $diagnostics = new DiagnosticBag();
        $check->check($config, DiagnosticReporter::forConfiguration($diagnostics, false));

        return $diagnostics;
    }
}

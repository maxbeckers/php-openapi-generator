<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\TargetProfile;
use PHPUnit\Framework\TestCase;

final class TargetProfileTest extends TestCase
{
    public function testClientsSupportTypedSelectorsAndFileChoices(): void
    {
        $profile = $this->profile(GenerationTarget::Client, FrameworkTarget::None);

        self::assertTrue($profile->isClient());
        self::assertTrue($profile->supportsTypedSelectors());
        self::assertTrue($profile->supportsMultipartFileChoices());
        self::assertFalse($profile->isTypedFrameworkServer());
    }

    public function testPlainServersHaveNoTypedSelectors(): void
    {
        $profile = $this->profile(GenerationTarget::Server, FrameworkTarget::None);

        self::assertFalse($profile->supportsTypedSelectors());
        self::assertFalse($profile->supportsMultipartFileChoices());
        self::assertFalse($profile->parsesMultipartFields());
    }

    public function testPsr15ServersParseMultipartFields(): void
    {
        $profile = $this->profile(GenerationTarget::Server, FrameworkTarget::Psr15);

        self::assertTrue($profile->isPsr15Server());
        self::assertTrue($profile->isTypedFrameworkServer());
        self::assertTrue($profile->parsesMultipartFields());
        self::assertTrue($profile->supportsRawScalarArrays());
        self::assertFalse($profile->hasRawMultipartFramework());
    }

    public function testRawMultipartRequiresSymfonyRawMultipartOption(): void
    {
        $default = $this->profile(GenerationTarget::Server, FrameworkTarget::Laravel);
        $raw = $this->profile(GenerationTarget::Server, FrameworkTarget::Laravel, static function (GeneratorConfig $config): void {
            $config->symfonyRawMultipart = true;
        });

        self::assertFalse($default->isRawMultipartServer());
        self::assertFalse($default->supportsMultipartFileChoices());
        self::assertTrue($raw->isRawMultipartServer());
        self::assertTrue($raw->supportsMultipartFileChoices());
        self::assertTrue($raw->supportsRawScalarArrays());
    }

    public function testValidatesMultipartJsonNeedsNativeSentinelValidationAndModelMapping(): void
    {
        $enable = static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->validateClientRequest = true;
            $config->generateFromArray = true;
            $config->generateToArray = true;
        };
        $withoutToArray = static function (GeneratorConfig $config) use ($enable): void {
            $enable($config);
            $config->generateToArray = false;
        };

        self::assertTrue($this->profile(GenerationTarget::Client, FrameworkTarget::None, $enable)->validatesMultipartJson());
        self::assertFalse($this->profile(GenerationTarget::Client, FrameworkTarget::None, $withoutToArray)->validatesMultipartJson());
    }

    /** @param (callable(GeneratorConfig): void)|null $configure */
    private function profile(GenerationTarget $target, FrameworkTarget $framework, ?callable $configure = null): TargetProfile
    {
        $config = new GeneratorConfig();
        $config->generationTarget = $target;
        $config->frameworkTarget = $framework;
        if ($configure !== null) {
            $configure($config);
        }

        return new TargetProfile($config);
    }
}

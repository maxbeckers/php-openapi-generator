<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;

/**
 * Named predicates over the generation target that the representation checks share.
 */
final readonly class TargetProfile
{
    private const TYPED_FRAMEWORKS = [FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15];
    private const RAW_MULTIPART_FRAMEWORKS = [FrameworkTarget::Symfony, FrameworkTarget::Laravel];

    public function __construct(private GeneratorConfig $config)
    {
    }

    public function isClient(): bool
    {
        return $this->config->generationTarget === GenerationTarget::Client;
    }

    public function isServer(): bool
    {
        return $this->config->generationTarget === GenerationTarget::Server;
    }

    public function hasTypedFramework(): bool
    {
        return in_array($this->config->frameworkTarget, self::TYPED_FRAMEWORKS, true);
    }

    /** Clients and Symfony, Laravel or PSR-15 servers generate typed request and response selectors. */
    public function supportsTypedSelectors(): bool
    {
        return $this->isClient() || $this->hasTypedFramework();
    }

    public function isTypedFrameworkServer(): bool
    {
        return $this->isServer() && $this->hasTypedFramework();
    }

    public function isPsr15Server(): bool
    {
        return $this->isServer() && $this->config->frameworkTarget === FrameworkTarget::Psr15;
    }

    public function hasRawMultipartFramework(): bool
    {
        return in_array($this->config->frameworkTarget, self::RAW_MULTIPART_FRAMEWORKS, true);
    }

    public function isRawMultipartServer(): bool
    {
        return $this->isServer() && $this->hasRawMultipartFramework() && $this->config->symfonyRawMultipart;
    }

    /** Symfony raw multipart parsing or the PSR-15 server both parse multipart bodies field by field. */
    public function parsesMultipartFields(): bool
    {
        return $this->config->symfonyRawMultipart || $this->isPsr15Server();
    }

    public function supportsMultipartFileChoices(): bool
    {
        return $this->isClient()
            || $this->config->frameworkTarget === FrameworkTarget::Psr15
            || ($this->hasRawMultipartFramework() && $this->config->symfonyRawMultipart);
    }

    public function supportsRawScalarArrays(): bool
    {
        $rawMultipartSide = $this->isClient() || ($this->isServer() && $this->hasRawMultipartFramework());

        return ($this->config->symfonyRawMultipart && $rawMultipartSide) || $this->isPsr15Server();
    }

    /** The configuration under which generated code validates and maps JSON-encoded multipart parts. */
    public function validatesMultipartJson(): bool
    {
        return $this->usesNativeSentinelValidation()
            && $this->validatesRequests()
            && $this->mapsModels()
            && $this->supportsTypedSelectors();
    }

    public function validatesRequests(): bool
    {
        return $this->isClient() ? $this->config->validateClientRequest : $this->config->validateServerRequest;
    }

    public function mapsModels(): bool
    {
        return $this->config->generateFromArray && $this->config->generateToArray;
    }

    public function usesSentinelPresence(): bool
    {
        return $this->config->propertyPresenceMode === PropertyPresenceMode::Sentinel;
    }

    public function usesNativeValidation(): bool
    {
        return $this->config->validationStrategy === ValidationStrategy::NativeMethod;
    }

    public function usesNativeSentinelValidation(): bool
    {
        return $this->usesNativeValidation() && $this->usesSentinelPresence();
    }

    public function rejectsUnknownEnums(): bool
    {
        return $this->config->enumUnknownDefault === EnumUnknownDefault::Throw;
    }
}

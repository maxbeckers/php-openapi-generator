<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

final class ValidationConfig
{
    public bool $strictSpecValidation = false;
    public bool $allowNullableObjectIntersection = false;
    public bool $assumeJsonMultipartNullableScalars = false;
    public bool $assumeJsonMultipartNullableUnions = false;
    public bool $assumeBracketedMultipartObjects = false;
    public bool $symfonyRawMultipart = false;
    public int $symfonyRawMultipartMaxBytes = 67108864;
    public int $symfonyRawMultipartMaxFileBytes = 52428800;
    public bool $autoEnableSymfonyCompatibility = false;
    public bool $autoEnableClientCompatibility = false;
    public bool $autoEnableServerCompatibility = false;
    public ValidationStrategy $validationStrategy = ValidationStrategy::None;
    public bool $validateServerRequest = false;
    public bool $validateClientRequest = false;
    public bool $validateClientResponse = false;
    public bool $validateServerResponse = false;

    public function __clone()
    {
        $strictSpecValidation = $this->strictSpecValidation;
        $allowNullableObjectIntersection = $this->allowNullableObjectIntersection;
        $assumeJsonMultipartNullableScalars = $this->assumeJsonMultipartNullableScalars;
        $assumeJsonMultipartNullableUnions = $this->assumeJsonMultipartNullableUnions;
        $assumeBracketedMultipartObjects = $this->assumeBracketedMultipartObjects;
        $symfonyRawMultipart = $this->symfonyRawMultipart;
        $symfonyRawMultipartMaxBytes = $this->symfonyRawMultipartMaxBytes;
        $symfonyRawMultipartMaxFileBytes = $this->symfonyRawMultipartMaxFileBytes;
        $autoEnableSymfonyCompatibility = $this->autoEnableSymfonyCompatibility;
        $autoEnableClientCompatibility = $this->autoEnableClientCompatibility;
        $autoEnableServerCompatibility = $this->autoEnableServerCompatibility;
        $validationStrategy = $this->validationStrategy;
        $validateServerRequest = $this->validateServerRequest;
        $validateClientRequest = $this->validateClientRequest;
        $validateClientResponse = $this->validateClientResponse;
        $validateServerResponse = $this->validateServerResponse;

        unset(
            $this->strictSpecValidation,
            $this->allowNullableObjectIntersection,
            $this->assumeJsonMultipartNullableScalars,
            $this->assumeJsonMultipartNullableUnions,
            $this->assumeBracketedMultipartObjects,
            $this->symfonyRawMultipart,
            $this->symfonyRawMultipartMaxBytes,
            $this->symfonyRawMultipartMaxFileBytes,
            $this->autoEnableSymfonyCompatibility,
            $this->autoEnableClientCompatibility,
            $this->autoEnableServerCompatibility,
            $this->validationStrategy,
            $this->validateServerRequest,
            $this->validateClientRequest,
            $this->validateClientResponse,
            $this->validateServerResponse,
        );

        $this->strictSpecValidation = $strictSpecValidation;
        $this->allowNullableObjectIntersection = $allowNullableObjectIntersection;
        $this->assumeJsonMultipartNullableScalars = $assumeJsonMultipartNullableScalars;
        $this->assumeJsonMultipartNullableUnions = $assumeJsonMultipartNullableUnions;
        $this->assumeBracketedMultipartObjects = $assumeBracketedMultipartObjects;
        $this->symfonyRawMultipart = $symfonyRawMultipart;
        $this->symfonyRawMultipartMaxBytes = $symfonyRawMultipartMaxBytes;
        $this->symfonyRawMultipartMaxFileBytes = $symfonyRawMultipartMaxFileBytes;
        $this->autoEnableSymfonyCompatibility = $autoEnableSymfonyCompatibility;
        $this->autoEnableClientCompatibility = $autoEnableClientCompatibility;
        $this->autoEnableServerCompatibility = $autoEnableServerCompatibility;
        $this->validationStrategy = $validationStrategy;
        $this->validateServerRequest = $validateServerRequest;
        $this->validateClientRequest = $validateClientRequest;
        $this->validateClientResponse = $validateClientResponse;
        $this->validateServerResponse = $validateServerResponse;
    }
}

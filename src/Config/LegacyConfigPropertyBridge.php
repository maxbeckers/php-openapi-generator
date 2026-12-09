<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

trait LegacyConfigPropertyBridge
{
    private function rebindLegacyConfigProperties(): void
    {
        $this->rebindOutputProperties();
        $this->rebindFilterProperties();
        $this->rebindApiProperties();
        $this->rebindContractTestProperties();
        $this->rebindNamingProperties();
        $this->rebindModelProperties();
        $this->rebindValidationProperties();
    }

    private function rebindOutputProperties(): void
    {
        unset($this->outputDir, $this->phpVersion, $this->modelOutputDir);

        $this->outputDir = & $this->output->outputDir;
        $this->phpVersion = & $this->output->phpVersion;
        $this->modelOutputDir = & $this->output->modelOutputDir;
    }

    private function rebindFilterProperties(): void
    {
        unset(
            $this->includeTags,
            $this->excludeTags,
            $this->includeOperationIds,
            $this->excludeOperationIds,
            $this->includePaths,
            $this->excludePaths,
        );

        $this->includeTags = & $this->filter->includeTags;
        $this->excludeTags = & $this->filter->excludeTags;
        $this->includeOperationIds = & $this->filter->includeOperationIds;
        $this->excludeOperationIds = & $this->filter->excludeOperationIds;
        $this->includePaths = & $this->filter->includePaths;
        $this->excludePaths = & $this->filter->excludePaths;
    }

    private function rebindApiProperties(): void
    {
        unset(
            $this->jsonResponseMediaTypes,
            $this->generationTarget,
            $this->httpClient,
            $this->frameworkTarget,
            $this->apiNamespace,
            $this->apiOutputDir,
            $this->typedErrorResponses,
            $this->typedResponses,
            $this->generateSecuritySchemes,
        );

        $this->jsonResponseMediaTypes = & $this->api->jsonResponseMediaTypes;
        $this->generationTarget = & $this->api->generationTarget;
        $this->httpClient = & $this->api->httpClient;
        $this->frameworkTarget = & $this->api->frameworkTarget;
        $this->apiNamespace = & $this->api->apiNamespace;
        $this->apiOutputDir = & $this->api->apiOutputDir;
        $this->typedErrorResponses = & $this->api->typedErrorResponses;
        $this->typedResponses = & $this->api->typedResponses;
        $this->generateSecuritySchemes = & $this->api->generateSecuritySchemes;
    }

    private function rebindContractTestProperties(): void
    {
        unset(
            $this->generateContractTests,
            $this->contractTestOutputDir,
            $this->contractTestNamespace,
        );

        $this->generateContractTests = & $this->contractTests->generateContractTests;
        $this->contractTestOutputDir = & $this->contractTests->contractTestOutputDir;
        $this->contractTestNamespace = & $this->contractTests->contractTestNamespace;
    }

    private function rebindNamingProperties(): void
    {
        unset(
            $this->modelNamespace,
            $this->classSuffix,
            $this->interfaceSuffix,
            $this->enumSuffix,
            $this->classPrefix,
            $this->propertyNaming,
            $this->reservedWordSuffix,
        );

        $this->modelNamespace = & $this->naming->modelNamespace;
        $this->classSuffix = & $this->naming->classSuffix;
        $this->interfaceSuffix = & $this->naming->interfaceSuffix;
        $this->enumSuffix = & $this->naming->enumSuffix;
        $this->classPrefix = & $this->naming->classPrefix;
        $this->propertyNaming = & $this->naming->propertyNaming;
        $this->reservedWordSuffix = & $this->naming->reservedWordSuffix;
    }

    private function rebindModelProperties(): void
    {
        unset(
            $this->generateConstructor,
            $this->phpReadonly,
            $this->generatePhpDoc,
            $this->generateFromArray,
            $this->generateToArray,
            $this->omitNullsInToArray,
            $this->propertyPresenceMode,
            $this->dateTimeClass,
            $this->dateClass,
            $this->typeMapping,
            $this->splitReadWriteDtos,
            $this->enumUnknownDefault,
            $this->sortPropertiesByRequired,
            $this->disableBuiltinPlugins,
        );

        $this->generateConstructor = & $this->model->generateConstructor;
        $this->phpReadonly = & $this->model->phpReadonly;
        $this->generatePhpDoc = & $this->model->generatePhpDoc;
        $this->generateFromArray = & $this->model->generateFromArray;
        $this->generateToArray = & $this->model->generateToArray;
        $this->omitNullsInToArray = & $this->model->omitNullsInToArray;
        $this->propertyPresenceMode = & $this->model->propertyPresenceMode;
        $this->dateTimeClass = & $this->model->dateTimeClass;
        $this->dateClass = & $this->model->dateClass;
        $this->typeMapping = & $this->model->typeMapping;
        $this->splitReadWriteDtos = & $this->model->splitReadWriteDtos;
        $this->enumUnknownDefault = & $this->model->enumUnknownDefault;
        $this->sortPropertiesByRequired = & $this->model->sortPropertiesByRequired;
        $this->disableBuiltinPlugins = & $this->model->disableBuiltinPlugins;
    }

    private function rebindValidationProperties(): void
    {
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

        $this->strictSpecValidation = & $this->validation->strictSpecValidation;
        $this->allowNullableObjectIntersection = & $this->validation->allowNullableObjectIntersection;
        $this->assumeJsonMultipartNullableScalars = & $this->validation->assumeJsonMultipartNullableScalars;
        $this->assumeJsonMultipartNullableUnions = & $this->validation->assumeJsonMultipartNullableUnions;
        $this->assumeBracketedMultipartObjects = & $this->validation->assumeBracketedMultipartObjects;
        $this->symfonyRawMultipart = & $this->validation->symfonyRawMultipart;
        $this->symfonyRawMultipartMaxBytes = & $this->validation->symfonyRawMultipartMaxBytes;
        $this->symfonyRawMultipartMaxFileBytes = & $this->validation->symfonyRawMultipartMaxFileBytes;
        $this->autoEnableSymfonyCompatibility = & $this->validation->autoEnableSymfonyCompatibility;
        $this->autoEnableClientCompatibility = & $this->validation->autoEnableClientCompatibility;
        $this->autoEnableServerCompatibility = & $this->validation->autoEnableServerCompatibility;
        $this->validationStrategy = & $this->validation->validationStrategy;
        $this->validateServerRequest = & $this->validation->validateServerRequest;
        $this->validateClientRequest = & $this->validation->validateClientRequest;
        $this->validateClientResponse = & $this->validation->validateClientResponse;
        $this->validateServerResponse = & $this->validation->validateServerResponse;
    }
}

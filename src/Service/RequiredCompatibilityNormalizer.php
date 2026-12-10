<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Service;

use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;

final class RequiredCompatibilityNormalizer
{
    public function normalize(OpenApiSpec $spec, GeneratorConfig $config): void
    {
        $isSymfonyClient = $config->generationTarget === GenerationTarget::Client
            && $config->httpClient === HttpClientAdapter::SymfonyHttpClient;
        $isSymfonyServer = $config->generationTarget === GenerationTarget::Server
            && $config->frameworkTarget === FrameworkTarget::Symfony;
        $enabled = ($config->generationTarget === GenerationTarget::Client && $config->validation->autoEnableClientCompatibility)
            || ($config->generationTarget === GenerationTarget::Server && $config->validation->autoEnableServerCompatibility
                && in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15], true))
            || ($config->validation->autoEnableSymfonyCompatibility && ($isSymfonyClient || $isSymfonyServer));
        if (!$enabled) {
            return;
        }

        [$hasMultipart, $needsTypedResponses, $inferredJsonMediaTypes] = $this->requiredFeatures($spec, $config);
        foreach (array_keys($inferredJsonMediaTypes) as $mediaType) {
            if (!in_array($mediaType, $config->jsonResponseMediaTypes, true)) {
                $config->jsonResponseMediaTypes[] = $mediaType;
            }
        }
        if ($hasMultipart) {
            $this->enableMultipartCompatibility($config);
        }
        if ($needsTypedResponses && !$config->typedResponses) {
            $config->typedResponses = true;
        }
    }

    /**
     * @return array{bool, bool, array<string, true>}
     */
    private function requiredFeatures(OpenApiSpec $spec, GeneratorConfig $config): array
    {
        $hasMultipart = false;
        $needsTypedResponses = false;
        $inferredJsonMediaTypes = [];
        $responseRules = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                $hasMultipart = $hasMultipart
                    || isset($operation->requestBody?->content['multipart/form-data']);
                foreach ($operation->responses as $status => $response) {
                    $needsTypedResponses = $needsTypedResponses
                        || count($response->content) > 1
                        || ($response->headers !== []);
                    foreach ($response->content as $mediaType => $_) {
                        if ($responseRules->isInferredObjectJson((string) $mediaType)) {
                            $normalizedType = $responseRules->normalize((string) $mediaType);
                            $inferredJsonMediaTypes[$normalizedType] = true;
                        }
                        $needsTypedResponses = $needsTypedResponses
                            || $responseRules->kind((string) $mediaType) === 'stream'
                            || ($config->generationTarget === GenerationTarget::Server
                                && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                                && $responseRules->kind((string) $mediaType) !== 'json')
                            || ($config->generationTarget === GenerationTarget::Server
                                && preg_match('/^2[0-9]{2}$/', (string) $status) === 1
                                && $responseRules->kind((string) $mediaType) !== 'json');
                    }
                }
            }
        }

        return [$hasMultipart, $needsTypedResponses, $inferredJsonMediaTypes];
    }

    private function enableMultipartCompatibility(GeneratorConfig $config): void
    {
        $config->model->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $config->validation->validationStrategy = ValidationStrategy::NativeMethod;
        $config->model->enumUnknownDefault = EnumUnknownDefault::Throw;
        $config->validation->assumeJsonMultipartNullableScalars = true;
        $config->validation->assumeJsonMultipartNullableUnions = true;
        $config->validation->assumeBracketedMultipartObjects = true;
        if ($config->generationTarget === GenerationTarget::Client
            || in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)
        ) {
            $config->validation->symfonyRawMultipart = true;
        }
        if ($config->generationTarget === GenerationTarget::Client) {
            $config->validation->validateClientRequest = true;
            $config->validation->validateClientResponse = true;

            return;
        }

        $config->validation->validateServerRequest = true;
        $config->validation->validateServerResponse = true;
    }
}

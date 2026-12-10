<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

final class ApiConfig
{
    /** @var list<string> */
    public array $jsonResponseMediaTypes = [];

    public GenerationTarget $generationTarget = GenerationTarget::Server;
    public HttpClientAdapter $httpClient = HttpClientAdapter::SymfonyHttpClient;
    public FrameworkTarget $frameworkTarget = FrameworkTarget::None;
    public string $apiNamespace = '';
    public string $apiOutputDir = '';
    public bool $typedErrorResponses = false;
    public bool $typedResponses = false;
    public bool $generateSecuritySchemes = true;

    public function __clone()
    {
        $jsonResponseMediaTypes = $this->jsonResponseMediaTypes;
        $generationTarget = $this->generationTarget;
        $httpClient = $this->httpClient;
        $frameworkTarget = $this->frameworkTarget;
        $apiNamespace = $this->apiNamespace;
        $apiOutputDir = $this->apiOutputDir;
        $typedErrorResponses = $this->typedErrorResponses;
        $typedResponses = $this->typedResponses;
        $generateSecuritySchemes = $this->generateSecuritySchemes;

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

        $this->jsonResponseMediaTypes = $jsonResponseMediaTypes;
        $this->generationTarget = $generationTarget;
        $this->httpClient = $httpClient;
        $this->frameworkTarget = $frameworkTarget;
        $this->apiNamespace = $apiNamespace;
        $this->apiOutputDir = $apiOutputDir;
        $this->typedErrorResponses = $typedErrorResponses;
        $this->typedResponses = $typedResponses;
        $this->generateSecuritySchemes = $generateSecuritySchemes;
    }
}

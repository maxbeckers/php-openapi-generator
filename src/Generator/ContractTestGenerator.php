<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\Context\ApiGroupContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\OperationContext;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

/**
 * Generates offline PHPUnit scaffolds containing the OpenAPI contract metadata.
 */
readonly class ContractTestGenerator
{
    public function __construct(
        private GeneratorConfig $config,
        private TemplateEngine $templateEngine,
    ) {
    }

    /**
     * @param list<ApiGroupContext> $groups
     *
     * @return array<string, string>
     */
    public function generate(array $groups): array
    {
        if (!$this->config->generateContractTests) {
            return [];
        }

        $files = [];
        foreach ($groups as $group) {
            $contracts = array_map($this->contract(...), $group->operations);
            $content = $this->templateEngine->render('contract/operation-contract-test.php.twig', [
                'namespace' => $this->config->contractTestNamespace,
                'className' => $group->className . 'ContractTest',
                'contracts' => $contracts,
                'validationStrategy' => $this->config->validationStrategy->name,
            ]);
            $files[rtrim($this->config->contractTestOutputDir, '/\\') . DIRECTORY_SEPARATOR . $group->className . 'ContractTest.php'] = $content;
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private function contract(OperationContext $operation): array
    {
        $parameters = [];
        foreach ($operation->parameters->allParams() as $parameter) {
            $parameters[] = [
                OpenApi::NAME => $parameter->identity->wireName,
                OpenApi::IN => $parameter->identity->in,
                OpenApi::TYPE => $parameter->type->phpType,
                OpenApi::REQUIRED => $parameter->constraints->required,
                OpenApi::STYLE => $parameter->serialization->style,
                OpenApi::EXPLODE => $parameter->serialization->explode,
            ];
        }

        $responses = [];
        foreach ($operation->response->operation->responses as $status => $response) {
            $status = (string) $status;
            $responses[] = [
                'status' => $status,
                'category' => $this->statusCategory($status),
                'bodyType' => $operation->response->successResponses[$status]
                    ?? $operation->response->errorResponses[$status]
                    ?? null,
                'contentTypes' => array_keys($response->content),
            ];
        }

        $requestBody = $operation->response->operation->requestBody;

        return [
            OpenApi::OPERATION_ID => $operation->identity->operationId,
            'method' => strtoupper($operation->identity->httpMethod),
            'path' => $operation->identity->path,
            OpenApi::PARAMETERS => $parameters,
            OpenApi::REQUEST_BODY => $requestBody === null ? null : [
                OpenApi::TYPE => $operation->request->type,
                OpenApi::REQUIRED => $operation->request->required,
                'contentTypes' => array_keys($requestBody->content),
            ],
            OpenApi::RESPONSES => $responses,
        ];
    }

    private function statusCategory(string $status): string
    {
        if (preg_match('/^2[0-9]{2}$/', $status) === 1) {
            return 'success';
        }
        if (preg_match('/^[45][0-9]{2}$/', $status) === 1) {
            return 'error';
        }
        if (preg_match('/^1[0-9]{2}$/', $status) === 1) {
            return 'informational';
        }
        if (preg_match('/^3[0-9]{2}$/', $status) === 1) {
            return 'redirect';
        }
        if (preg_match('/^[1-5]XX$/i', $status) === 1) {
            return 'range';
        }
        if ($status === OpenApi::DEFAULT) {
            return OpenApi::DEFAULT;
        }

        return 'other';
    }
}

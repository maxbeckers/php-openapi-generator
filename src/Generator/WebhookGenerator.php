<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\Context\WebhookGroupContext;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

/**
 * Generates typed contracts for publishing and handling top-level webhooks.
 */
readonly class WebhookGenerator
{
    public function __construct(
        private GeneratorConfig $config,
        private TemplateEngine $templateEngine,
    ) {
    }

    /**
     * @return array<string, string> relative-path → content
     */
    public function generate(WebhookGroupContext $context): array
    {
        $isServer = $this->config->generationTarget === GenerationTarget::Server;
        $template = $isServer ? 'server/webhook-provider.php.twig' : 'client/webhook-handler.php.twig';
        $interfaceName = $isServer ? $context->providerInterfaceName : $context->handlerInterfaceName;
        $subDir = $this->config->apiOutputDir !== ''
            ? $this->config->apiOutputDir
            : ($isServer ? 'Server' : 'Client');

        return [
            $subDir . DIRECTORY_SEPARATOR . $interfaceName . '.php' => $this->templateEngine->render($template, [
                'config'        => $this->config,
                OpenApi::WEBHOOKS      => $context,
                'useStatements' => $context->imports->getUseStatements(),
            ]),
        ];
    }
}

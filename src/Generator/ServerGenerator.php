<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Generator\Context\ApiGroupContext;

/**
 * Generates server-side API interfaces and framework-specific helpers.
 */
readonly class ServerGenerator
{
    public function __construct(
        private GeneratorConfig $config,
        private TemplateEngine $templateEngine,
    ) {
    }

    /**
     * @param list<ApiGroupContext> $groups
     *
     * @return array<string, string>  relative-path → content
     */
    public function generate(array $groups): array
    {
        $files = [];

        foreach ($groups as $group) {
            // Interface
            $interfaceContent = $this->templateEngine->render('server/interface.php.twig', [
                'config'        => $this->config,
                'group'         => $group,
                'useStatements' => $group->imports->getUseStatements(),
            ]);
            $interfaceFile = $this->outputPath($group->className . 'Interface.php');
            $files[$interfaceFile] = $interfaceContent;

            // Abstract controller (only when frameworkTarget != None)
            if (in_array($this->config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)) {
                $controllerContent = $this->templateEngine->render('server/controller.php.twig', [
                    'config'        => $this->config,
                    'group'         => $group,
                    'useStatements' => $group->imports->getUseStatements(),
                ]);
                $controllerFile = $this->outputPath($group->className . 'Controller.php');
                $files[$controllerFile] = $controllerContent;
            }

            if ($this->config->frameworkTarget->value === 'laravel') {
                $routesContent = $this->templateEngine->render('server/laravel-routes.php.twig', [
                    'group' => $group,
                ]);
                $routesFile = $this->outputPath($group->className . 'Routes.php');
                $files[$routesFile] = $routesContent;
            }
        }

        if ($this->config->typedResponses && $groups !== []) {
            $files[$this->outputPath('ApiResponse.php')] = $this->templateEngine->render(
                'api/api-response.php.twig',
                ['namespace' => $groups[0]->namespace],
            );
        }

        if ($this->config->typedResponses && $this->config->frameworkTarget !== FrameworkTarget::None) {
            foreach ($groups as $group) {
                foreach ($group->operations as $operation) {
                    if ($operation->response->hasServerSentEventSuccessResponse()) {
                        $files[$this->outputPath('ServerSentEvent.php')] = $this->templateEngine->render(
                            'client/ServerSentEvent.php.twig',
                            ['namespace' => $groups[0]->namespace],
                        );
                        $files[$this->outputPath('ServerSentEventEncoder.php')] = $this->templateEngine->render(
                            'server/ServerSentEventEncoder.php.twig',
                            ['namespace' => $groups[0]->namespace],
                        );
                        if ($this->config->frameworkTarget === FrameworkTarget::Psr15) {
                            $files[$this->outputPath('ServerSentEventBody.php')] = $this->templateEngine->render(
                                'server/ServerSentEventBody.php.twig',
                                ['namespace' => $groups[0]->namespace],
                            );
                        }
                        break 2;
                    }
                }
            }
        }

        if ($this->config->frameworkTarget === FrameworkTarget::Psr15 && $groups !== []) {
            $files[$this->outputPath('Psr15Router.php')] = (new Psr15ServerGenerator($this->config, $this->templateEngine))->generate($groups);
        }

        return $files;
    }

    private function outputPath(string $filename): string
    {
        $subDir = $this->config->apiOutputDir !== ''
            ? $this->config->apiOutputDir
            : 'Server';

        return $subDir . DIRECTORY_SEPARATOR . $filename;
    }
}

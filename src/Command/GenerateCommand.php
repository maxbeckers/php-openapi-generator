<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Command;

use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\ConfigFileLoader;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'generate', description: 'Generate PHP model classes from an OpenAPI spec')]
class GenerateCommand extends Command
{
    public function __construct(private readonly bool $validationOnly = false)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('strict', null, InputOption::VALUE_NONE, 'Treat preflight compatibility warnings as errors');
        $this->addOption('adopt', null, InputOption::VALUE_NONE, 'Adopt and overwrite existing unowned files at generated paths');
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Compare generated output without writing files');
        $this->addOption(
            'config',
            'c',
            InputOption::VALUE_OPTIONAL,
            'Path to the php-openapi-generator.php config file',
        );
        $this->addOption(
            'target',
            't',
            InputOption::VALUE_OPTIONAL,
            'Generation target: server or client (overrides config)',
        );
        $this->addOption(
            'http-client',
            null,
            InputOption::VALUE_OPTIONAL,
            'HTTP client adapter for client target: symfony, guzzle, psr18 (overrides config)',
        );
        $this->addOption(
            'framework',
            null,
            InputOption::VALUE_OPTIONAL,
            'Framework target for server: none, symfony, laravel, psr15 (overrides config)',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $configLoader = new ConfigFileLoader();

        $configOption = $input->getOption('config');
        if ($configOption !== null) {
            $configFile = $configOption;
        } else {
            $cwd = (string) getcwd();
            $configFile = $configLoader->findConfigFile($cwd);
            if ($configFile === null) {
                $output->writeln('<error>No php-openapi-generator.php config file found in ' . $cwd . '</error>');

                return Command::FAILURE;
            }
        }

        try {
            $config = $configLoader->load($configFile);
        } catch (Throwable $e) {
            $output->writeln('<error>Failed to load config: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $optionError = (new CommandOptionsMapper())->apply($config, $input);
        if ($optionError !== null) {
            $output->writeln('<error>' . $optionError . '</error>');

            return Command::INVALID;
        }

        $validating = $this->validationOnly;
        $checking = (bool) $input->getOption('check');
        if (($validating && ($checking || $input->getOption('adopt'))) || ($checking && $input->getOption('adopt'))) {
            $output->writeln('<error>--check and --adopt cannot be combined, and neither is available for validate.</error>');

            return Command::INVALID;
        }
        $output->writeln($validating ? '<info>Validating OpenAPI input...</info>' : ($checking ? '<info>Checking generated files...</info>' : '<info>Generating OpenAPI models...</info>'));

        try {
            $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
            $differences = [];
            if ($checking) {
                [$diagnostics, $differences] = $service->check($config, dirname($configFile));
            } else {
                $diagnostics = $validating
                    ? $service->validate($config, dirname($configFile))
                    : $service->generate($config, dirname($configFile), (bool) $input->getOption('adopt'));
            }
            $printer = new DiagnosticPrinter();
            $printer->writeDiagnostics($diagnostics, $output);
            if ($diagnostics->hasErrors()) {
                $output->writeln('<error>Validation failed.</error>');

                return Command::FAILURE;
            }
            $printer->writeDifferences($differences, $output);
            if ($differences !== []) {
                $output->writeln('<error>Generated output differs.</error>');

                return Command::FAILURE;
            }
            $output->writeln($validating ? '<info>Validation passed.</info>' : ($checking ? '<info>Generated output is up to date.</info>' : '<info>Done.</info>'));
        } catch (Throwable $e) {
            $output->writeln('<error>' . ($validating ? 'Validation' : 'Generation') . ' failed: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            if ($output->isVerbose()) {
                $output->writeln($e->getTraceAsString());
            }

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

final class ContractTestConfig
{
    public bool $generateContractTests = false;
    public string $contractTestOutputDir = 'ContractTests';
    public string $contractTestNamespace = 'Generated\\ContractTests';

    public function __clone()
    {
        $generateContractTests = $this->generateContractTests;
        $contractTestOutputDir = $this->contractTestOutputDir;
        $contractTestNamespace = $this->contractTestNamespace;

        unset(
            $this->generateContractTests,
            $this->contractTestOutputDir,
            $this->contractTestNamespace,
        );

        $this->generateContractTests = $generateContractTests;
        $this->contractTestOutputDir = $contractTestOutputDir;
        $this->contractTestNamespace = $contractTestNamespace;
    }
}

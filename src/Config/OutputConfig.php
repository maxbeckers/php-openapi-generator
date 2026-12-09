<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

final class OutputConfig
{
    public string $outputDir = 'generated';
    public string $phpVersion = PHP_VERSION;
    public string $modelOutputDir = 'Model';

    public function __clone()
    {
        $outputDir = $this->outputDir;
        $phpVersion = $this->phpVersion;
        $modelOutputDir = $this->modelOutputDir;

        unset($this->outputDir, $this->phpVersion, $this->modelOutputDir);

        $this->outputDir = $outputDir;
        $this->phpVersion = $phpVersion;
        $this->modelOutputDir = $modelOutputDir;
    }
}

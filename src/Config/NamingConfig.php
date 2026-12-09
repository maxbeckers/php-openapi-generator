<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

final class NamingConfig
{
    public string $modelNamespace = 'Generated\\Model';
    public string $classSuffix = '';
    public string $interfaceSuffix = 'Interface';
    public string $enumSuffix = '';
    public string $classPrefix = '';
    public PropertyNaming $propertyNaming = PropertyNaming::CamelCase;
    public string $reservedWordSuffix = '_';

    public function __clone()
    {
        $modelNamespace = $this->modelNamespace;
        $classSuffix = $this->classSuffix;
        $interfaceSuffix = $this->interfaceSuffix;
        $enumSuffix = $this->enumSuffix;
        $classPrefix = $this->classPrefix;
        $propertyNaming = $this->propertyNaming;
        $reservedWordSuffix = $this->reservedWordSuffix;

        unset(
            $this->modelNamespace,
            $this->classSuffix,
            $this->interfaceSuffix,
            $this->enumSuffix,
            $this->classPrefix,
            $this->propertyNaming,
            $this->reservedWordSuffix,
        );

        $this->modelNamespace = $modelNamespace;
        $this->classSuffix = $classSuffix;
        $this->interfaceSuffix = $interfaceSuffix;
        $this->enumSuffix = $enumSuffix;
        $this->classPrefix = $classPrefix;
        $this->propertyNaming = $propertyNaming;
        $this->reservedWordSuffix = $reservedWordSuffix;
    }
}

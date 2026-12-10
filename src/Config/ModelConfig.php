<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Config;

use DateTimeImmutable;

final class ModelConfig
{
    public bool $generateConstructor = true;
    public bool $phpReadonly = true;
    public bool $generatePhpDoc = true;
    public bool $generateFromArray = true;
    public bool $generateToArray = true;
    public bool $omitNullsInToArray = true;
    public PropertyPresenceMode $propertyPresenceMode = PropertyPresenceMode::Null;
    public string $dateTimeClass = DateTimeImmutable::class;
    public string $dateClass = DateTimeImmutable::class;

    /** @var array<string, string> */
    public array $typeMapping = [];

    public bool $splitReadWriteDtos = false;
    public EnumUnknownDefault $enumUnknownDefault = EnumUnknownDefault::Null;
    public bool $sortPropertiesByRequired = true;
    public bool $disableBuiltinPlugins = false;

    public function __clone()
    {
        $generateConstructor = $this->generateConstructor;
        $phpReadonly = $this->phpReadonly;
        $generatePhpDoc = $this->generatePhpDoc;
        $generateFromArray = $this->generateFromArray;
        $generateToArray = $this->generateToArray;
        $omitNullsInToArray = $this->omitNullsInToArray;
        $propertyPresenceMode = $this->propertyPresenceMode;
        $dateTimeClass = $this->dateTimeClass;
        $dateClass = $this->dateClass;
        $typeMapping = $this->typeMapping;
        $splitReadWriteDtos = $this->splitReadWriteDtos;
        $enumUnknownDefault = $this->enumUnknownDefault;
        $sortPropertiesByRequired = $this->sortPropertiesByRequired;
        $disableBuiltinPlugins = $this->disableBuiltinPlugins;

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

        $this->generateConstructor = $generateConstructor;
        $this->phpReadonly = $phpReadonly;
        $this->generatePhpDoc = $generatePhpDoc;
        $this->generateFromArray = $generateFromArray;
        $this->generateToArray = $generateToArray;
        $this->omitNullsInToArray = $omitNullsInToArray;
        $this->propertyPresenceMode = $propertyPresenceMode;
        $this->dateTimeClass = $dateTimeClass;
        $this->dateClass = $dateClass;
        $this->typeMapping = $typeMapping;
        $this->splitReadWriteDtos = $splitReadWriteDtos;
        $this->enumUnknownDefault = $enumUnknownDefault;
        $this->sortPropertiesByRequired = $sortPropertiesByRequired;
        $this->disableBuiltinPlugins = $disableBuiltinPlugins;
    }
}

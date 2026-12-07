<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use PHPUnit\Framework\TestCase;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class UnionHydrationCompatibilityTest extends TestCase
{
    private string $outputDir;

    /** @var callable(string): void */
    private $autoload;

    protected function setUp(): void
    {
        $this->outputDir = sys_get_temp_dir() . '/openapi-gen-union-' . uniqid('', true);
        $config = new GeneratorConfig();
        $config->specFile = 'union-array-alias-discriminator.yaml';
        $config->outputDir = $this->outputDir;
        $config->modelNamespace = 'Generated\\UnionCompatibility\\Model';
        $config->modelOutputDir = 'Model';
        $config->phpVersion = '8.2';
        $config->generateFromArray = true;
        $config->generateToArray = true;
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $config->phpReadonly = true;

        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, __DIR__ . '/../Fixtures');

        $prefix = 'Generated\\UnionCompatibility\\';
        $output = $this->outputDir;
        $this->autoload = static function (string $class) use ($prefix, $output): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $path = $output . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        };
        spl_autoload_register($this->autoload);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        if (!is_dir($this->outputDir)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->outputDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
        }
        rmdir($this->outputDir);
    }

    public function testArrayAliasUnionPreservesShapeDefaultsAndDirectionalFields(): void
    {
        $class = 'Generated\\UnionCompatibility\\Model\\EvalItemContent';
        $input = [
            ['text' => 'hello', 'requestOnly' => 'request', 'responseOnly' => 'response'],
            'plain text',
        ];

        $value = $class::fromArrayWithDefaults($input);
        self::assertSame(
            [
                ['text' => 'hello', 'requestOnly' => 'request', 'state' => 'ready'],
                'plain text',
            ],
            $value->toRequestArray(),
        );
        self::assertSame(
            [
                ['text' => 'hello', 'responseOnly' => 'response', 'state' => 'ready'],
                'plain text',
            ],
            $value->toResponseArray(),
        );

        $json = json_decode(json_encode($value->toRequestJsonValue(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                ['text' => 'hello', 'requestOnly' => 'request', 'state' => 'ready'],
                'plain text',
            ],
            $json,
        );
    }

    public function testNestedDiscriminatorBranchesKeepSharedFieldsAndOuterFactoryType(): void
    {
        $class = 'Generated\\UnionCompatibility\\Model\\InputItem';
        $value = $class::fromArrayWithDefaults([
            'type' => 'message',
            'role' => 'assistant',
            'content' => ['hello'],
            'assistantField' => 'specific',
        ]);

        self::assertInstanceOf('Generated\\UnionCompatibility\\Model\\Message', $value);
        self::assertInstanceOf('Generated\\UnionCompatibility\\Model\\MessageAssistant', $value);
        self::assertSame('message', $value->type);
        self::assertSame('assistant', $value->role);
        self::assertSame(['hello'], $value->content);
        self::assertSame('specific', $value->assistantField);
        self::assertSame('ready', $value->state);
    }
}

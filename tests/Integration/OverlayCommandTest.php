<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiTools\Command\OverlayCommand;
use MaxBeckers\OpenApiTools\Command\BundleCommand;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class OverlayCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openapi-overlay-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory));
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testOverlayOutputCanBeGeneratedAndIsRepeatable(): void
    {
        $input = $this->put('api.yaml', <<<'YAML'
openapi: 3.0.0
info: {title: Test, version: "1"}
paths: {}
components:
  schemas:
    Widget:
      type: object
      properties:
        name: {type: string}
YAML);
        $overlay = $this->put('overlay.json', '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$.components.schemas.Widget.properties","update":{"id":{"type":"integer"}}}]}');
        $first = $this->directory . DIRECTORY_SEPARATOR . 'first.json';
        $second = $this->directory . DIRECTORY_SEPARATOR . 'second.json';
        $tester = new CommandTester(new OverlayCommand());
        foreach ([$first, $second] as $output) {
            self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $output, '--overlay' => [$overlay]]), $tester->getDisplay());
        }
        self::assertSame(file_get_contents($first), file_get_contents($second));
        $config = new GeneratorConfig();
        $config->specFile = $first;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('$id', (string) file_get_contents($model));
    }

    public function testOverlay11CopyOutputCanBeGenerated(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"Test","version":"1"},"paths":{},"components":{"schemas":{"Widget":{"type":"object","properties":{"name":{"type":"string"},"title":{"type":"integer"}}}}}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.1.0","info":{"title":"x","version":"1"},"actions":[{"target":"$.components.schemas.Widget.properties.title.type","copy":"$.components.schemas.Widget.properties.name.type"}]}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?string $title', (string) file_get_contents($model));
    }

    public function testOverlay12ReusableActionOutputCanBeGenerated(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"Test","version":"1"},"paths":{},"components":{"schemas":{"Widget":{"type":"object","properties":{}}}}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.2.0","info":{"title":"x","version":"1"},"components":{"actions":{"field":{"fields":{"update":{"name":{"type":"string"}}}}}},"actions":[{"target":"$.components.schemas.Widget.properties","$ref":"#/components/actions/field"}]}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?string $name', (string) file_get_contents($model));
    }

    public function testMergedYamlCanBeOverlaidBundledAndGenerated(): void
    {
        $input = $this->put('api.yaml', <<<'YAML'
openapi: 3.0.0
info: {title: Test, version: "1"}
paths: {}
x-base: &base
  type: object
  properties: {name: {type: string}}
x-other: &other {type: array, items: {type: integer}}
components:
  schemas:
    Widget: {<<: [*base, *other]}
YAML);
        $overlay = $this->put('overlay.yaml', <<<'YAML'
overlay: 1.1.0
info: {title: Test, version: "1"}
x-fields: &fields {id: {type: integer}}
actions:
  - target: $.components.schemas.Widget.properties
    update: {<<: *fields}
YAML);
        $overlaid = $this->directory . DIRECTORY_SEPARATOR . 'overlaid.json';
        $bundle = $this->directory . DIRECTORY_SEPARATOR . 'bundle.json';
        $overlayTester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $overlayTester->execute(['input' => $input, 'output' => $overlaid, '--overlay' => [$overlay]]), $overlayTester->getDisplay());
        $bundleTester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $bundleTester->execute(['input' => $overlaid, 'output' => $bundle]), $bundleTester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $bundle;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        $contents = (string) file_get_contents($model);
        self::assertStringContainsString('?string $name', $contents);
        self::assertStringContainsString('?int $id', $contents);
    }

    public function testInputSelfIdentityCanBeOverlaidAndGenerated(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","$self":"identity/spec.json","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Widget":{"type":"object","properties":{}}}}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.2.0","$self":"virtual/overlay.json","info":{"title":"t","version":"1"},"extends":"../identity/spec.json","actions":[{"target":"$.components.schemas.Widget.properties","update":{"name":{"type":"string"}}}]}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?string $name', (string) file_get_contents($model));
    }

    public function testAbsoluteInputIdentityCanBeOverlaidAndGenerated(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","$self":"https://example.invalid/openapi/spec.json","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Widget":{"type":"object","properties":{}}}}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.2.0","$self":"https://example.invalid/overlays/change.json","info":{"title":"t","version":"1"},"extends":"../openapi/spec.json","actions":[{"target":"$.components.schemas.Widget.properties","update":{"name":{"type":"string"}}}]}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?string $name', (string) file_get_contents($model));
    }

    public function testIpv6InputIdentityCanBeOverlaidAndGenerated(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","$self":"https://[2001:db8::1]/openapi/spec.json","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Widget":{"type":"object","properties":{}}}}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.2.0","$self":"https://[2001:0db8:0:0:0:0:0:1]/overlays/change.json","info":{"title":"t","version":"1"},"extends":"/openapi/spec.json","actions":[{"target":"$.components.schemas.Widget.properties","update":{"name":{"type":"string"}}}]}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?string $name', (string) file_get_contents($model));
    }

    public function testNetworkPathInputIdentityCanBeOverlaidAndGenerated(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","$self":"https://example.invalid/openapi/spec.json","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Widget":{"type":"object","properties":{}}}}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.2.0","$self":"https://other.invalid/change.json","info":{"title":"t","version":"1"},"extends":"//EXAMPLE.INVALID:443/openapi/spec.json","actions":[{"target":"$.components.schemas.Widget.properties","update":{"name":{"type":"string"}}}]}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?string $name', (string) file_get_contents($model));
    }

    private function put(string $name, string $contents): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $contents);

        return $path;
    }
}

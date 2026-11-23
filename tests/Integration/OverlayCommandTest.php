<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Command\OverlayCommand;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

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
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testOrderedYamlOverlayActionsPreserveCollectionShapes(): void
    {
        $input = $this->put('api.yaml', <<<'YAML'
openapi: 3.1.0
info:
  title: Original
  version: "1"
paths:
  /one:
    get: {summary: First}
  /two:
    get: {summary: Second}
emptyObject: {}
emptyArray: []
items:
  - {name: first}
  - {name: second}
YAML);
        $overlay = $this->put('overlay.yaml', <<<'YAML'
overlay: 1.0.0
info: {title: Test, version: "1"}
extends: api.yaml
actions:
  - target: $.paths.*.get
    update: {description: changed}
  - target: $.emptyObject
    update: {added: true}
  - target: $.emptyArray
    update: {name: appended}
  - target: $.items[*]
    remove: true
  - target: $.items
    update: {name: final}
YAML);
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]), $tester->getDisplay());
        $data = json_decode((string) file_get_contents($result), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('changed', $data->paths->{'/one'}->get->description);
        self::assertSame('changed', $data->paths->{'/two'}->get->description);
        self::assertTrue($data->emptyObject->added);
        self::assertSame('appended', $data->emptyArray[0]->name);
        self::assertCount(1, $data->items);
        self::assertSame('final', $data->items[0]->name);
        self::assertSame(Command::FAILURE, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]));
        self::assertStringContainsString('must not already exist', $tester->getDisplay());
    }

    public function testSequentialOverlaysAndJsonPathBracketMembers(): void
    {
        $input = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"Before"},"paths":{"/pets":{"get":{}}}}');
        $first = $this->put('first.json', '{"overlay":"1.0.0","info":{"title":"one","version":"1"},"actions":[{"target":"$.info","update":{"title":"First"}}]}');
        $second = $this->put('second.json', '{"overlay":"1.0.0","info":{"title":"two","version":"1"},"actions":[{"target":"$.info","update":{"title":"Second"}},{"target":"$.paths[\'/pets\'].get","update":{"operationId":"list"}}]}');
        $output = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $output, '--overlay' => [$first, $second]]), $tester->getDisplay());
        $data = json_decode((string) file_get_contents($output), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Second', $data->info->title);
        self::assertSame('list', $data->paths->{'/pets'}->get->operationId);
    }

    public function testInvalidOverlayNeverWritesOutput(): void
    {
        $input = $this->put('api.json', '{"info":{"title":"x"}}');
        $invalid = [
            '{"overlay":"1.1.0","info":{"title":"x","version":"1"},"actions":[{"target":"$","update":{}}]}',
            '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$..info","update":{}}]}',
            '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$.info.title","remove":true}]}',
            '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$","copy":"$.info"}]}',
        ];
        $tester = new CommandTester(new OverlayCommand());
        foreach ($invalid as $i => $contents) {
            $overlay = $this->put('invalid' . $i . '.json', $contents);
            $output = $this->directory . DIRECTORY_SEPARATOR . 'output' . $i . '.json';
            self::assertSame(Command::FAILURE, $tester->execute(['input' => $input, 'output' => $output, '--overlay' => [$overlay]]));
            self::assertFileDoesNotExist($output);
        }

    }

    public function testZeroMatchesAndRecursiveArrayMerge(): void
    {
        $input = $this->put('api.json', '{"info":{"tags":["old"],"title":"x"}}');
        $overlay = $this->put('overlay.json', '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$.missing","remove":true},{"target":"$","update":{"info":{"tags":["new"]}}}]}');
        $output = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $output, '--overlay' => [$overlay]]), $tester->getDisplay());
        $data = json_decode((string) file_get_contents($output), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['old', 'new'], $data->info->tags);
    }

    public function testYamlAliasesAreRejectedRatherThanMisidentified(): void
    {
        $input = $this->put('api.yaml', "openapi: 3.1.0\ninfo: &meta {title: Test}\ncopy: *meta\n");
        $overlay = $this->put('overlay.json', '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$","update":{}}]}');
        $output = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new OverlayCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['input' => $input, 'output' => $output, '--overlay' => [$overlay]]));
        self::assertStringContainsString('aliases and merged nodes are not supported', $tester->getDisplay());
        self::assertFileDoesNotExist($output);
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

    public function testIncompatibleUpdatesAndIncorrectExtendsFailWithoutWriting(): void
    {
        $input = $this->put('api.json', '{"info":{"tags":[]}}');
        $tester = new CommandTester(new OverlayCommand());
        foreach ([
            '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"actions":[{"target":"$","update":{"info":{"tags":{}}}}]}',
            '{"overlay":"1.0.0","info":{"title":"x","version":"1"},"extends":"https://example.com/api.json","actions":[{"target":"$","update":{}}]}',
        ] as $i => $contents) {
            $overlay = $this->put('error' . $i . '.json', $contents);
            $result = $this->directory . DIRECTORY_SEPARATOR . 'error-output' . $i . '.json';
            self::assertSame(Command::FAILURE, $tester->execute(['input' => $input, 'output' => $result, '--overlay' => [$overlay]]));
            self::assertFileDoesNotExist($result);
        }
    }

    private function put(string $name, string $contents): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $contents);

        return $path;
    }
}

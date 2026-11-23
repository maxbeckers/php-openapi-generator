<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Command\BundleCommand;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\LocalReferenceResolver;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Loader\ReferenceResolutionException;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BundleCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openapi-bundle-' . bin2hex(random_bytes(8));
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

    public function testBundlePreservesIdentityCyclesDataAndProvenance(): void
    {
        $root = $this->put('api.json', <<<'JSON'
{"openapi":"3.1.0","info":{"title":"Test","version":"1"},"paths":{},"components":{"schemas":{"First":{"$ref":"one/models.json#/$defs/Node"},"Second":{"$ref":"two/models.json#/$defs/Node"}}},"x-data":{"$ref":"https://example.test/not-a-reference"}}
JSON);
        $this->put('one/models.json', <<<'JSON'
{"$defs":{"Node":{"type":"object","properties":{"next":{"$ref":"#/$defs/Node"},"other":{"$ref":"../two/models.json#/$defs/Node"}},"example":{"$ref":"literal"}}}}
JSON);
        $this->put('two/models.json', <<<'JSON'
{"$defs":{"Node":{"type":"object","properties":{"back":{"$ref":"../one/models.json#/$defs/Node"}}}}}
JSON);
        $tester = new CommandTester(new BundleCommand());
        $first = $this->directory . DIRECTORY_SEPARATOR . 'bundle1.json';
        $second = $this->directory . DIRECTORY_SEPARATOR . 'bundle2.json';
        foreach ([$first, $second] as $output) {
            self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $output]), $tester->getDisplay());
        }
        self::assertSame(file_get_contents($first), file_get_contents($second));
        $bundle = json_decode((string) file_get_contents($first), false, 512, JSON_THROW_ON_ERROR);
        $one = $bundle->{'x-openapi-generator-bundle'}->documents->{'one/models.json'}->{'$defs'}->Node;
        $two = $bundle->{'x-openapi-generator-bundle'}->documents->{'two/models.json'}->{'$defs'}->Node;
        self::assertSame('#/x-openapi-generator-bundle/documents/one~1models.json/%24defs/Node', $bundle->components->schemas->First->{'$ref'});
        self::assertSame($bundle->components->schemas->First->{'$ref'}, $one->properties->next->{'$ref'});
        self::assertSame($bundle->components->schemas->Second->{'$ref'}, $one->properties->other->{'$ref'});
        self::assertSame($bundle->components->schemas->First->{'$ref'}, $two->properties->back->{'$ref'});
        self::assertSame('literal', $one->example->{'$ref'});
        self::assertSame('https://example.test/not-a-reference', $bundle->{'x-data'}->{'$ref'});
        self::assertSame(Command::FAILURE, $tester->execute(['input' => $root, 'output' => $root]));
    }

    public function testYamlAndEscapedPointerAreBundled(): void
    {
        $root = $this->put('api.yaml', <<<'YAML'
openapi: 3.0.0
info: {title: Test, version: "1"}
paths: {}
components:
  schemas:
    Escaped:
      $ref: './models.json#/$defs/a~1b~0c'
YAML);
        $this->put('models.json', '{"$defs":{"a/b~c":{"type":"object","properties":{"empty":{"type":"object","properties":{}}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'result.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $bundle = json_decode((string) file_get_contents($result), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('#/x-openapi-generator-bundle/documents/models.json/%24defs/a~1b~0c', $bundle->components->schemas->Escaped->{'$ref'});
        self::assertInstanceOf(\stdClass::class, $bundle->{'x-openapi-generator-bundle'}->documents->{'models.json'}->{'$defs'}->{'a/b~c'}->properties->empty->properties);
    }

    public function testUnsupportedAndUnsafeReferencesFailWithoutOutput(): void
    {
        $tester = new CommandTester(new BundleCommand());
        $cases = [
            '{"$ref":"https://example.test/schema.json"}',
            '{"$ref":"../outside.json"}',
            '{"$ref":"missing.json"}',
            '{"$ref":"#/missing"}',
            '{"$ref":"#anchor"}',
            '{"$ref":"%68ttps%3A%2F%2Fexample.test/schema.json"}',
            '{"$id":"relative","type":"object"}',
            '{"discriminator":{"propertyName":"kind","mapping":{"a":"other.json"}}}',
        ];
        foreach ($cases as $index => $schema) {
            $root = $this->put('input' . $index . '.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":' . $schema . '}}}');
            $result = $this->directory . DIRECTORY_SEPARATOR . 'out' . $index . '.json';
            self::assertSame(Command::FAILURE, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
            self::assertFileDoesNotExist($result);
        }
    }

    public function testBundlesExistingSplitSpecificationWithoutExternalPointers(): void
    {
        $input = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'split-spec' . DIRECTORY_SEPARATOR . 'openapi.yaml';
        $result = $this->directory . DIRECTORY_SEPARATOR . 'split.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $input, 'output' => $result]), $tester->getDisplay());
        $bundle = json_decode((string) file_get_contents($result), false, 512, JSON_THROW_ON_ERROR);
        $docs = get_object_vars($bundle->{'x-openapi-generator-bundle'}->documents);
        self::assertArrayHasKey('paths/user.yaml', $docs);
        self::assertArrayHasKey('components/models.json', $docs);
        self::assertArrayHasKey('components/responses.yaml', $docs);
        self::assertStringStartsWith('#/x-openapi-generator-bundle/', $bundle->paths->{'/users/{userId}'}->{'$ref'});
        self::assertStringStartsWith('#/x-openapi-generator-bundle/', $docs['paths/user.yaml']->get->responses->{'200'}->{'$ref'});
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        $config->apiNamespace = 'Generated\\Api';
        $config->apiOutputDir = 'Api';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        self::assertFileExists($config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'User.php');
        self::assertFileExists($config->outputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'UsersApiInterface.php');
        $originalConfig = clone $config;
        $originalConfig->specFile = $input;
        $originalConfig->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'original';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($originalConfig, $this->directory);
        foreach (['Model/User.php', 'Model/Address.php', 'Api/UsersApiInterface.php'] as $file) {
            $file = str_replace('/', DIRECTORY_SEPARATOR, $file);
            $generated = (string) file_get_contents($config->outputDir . DIRECTORY_SEPARATOR . $file);
            $original = (string) file_get_contents($originalConfig->outputDir . DIRECTORY_SEPARATOR . $file);
            self::assertSame(
                preg_replace('/^ \\* @generated by .*$/m', '', $original),
                preg_replace('/^ \\* @generated by .*$/m', '', $generated),
                $file,
            );
        }
    }

    public function testExternalReferenceToRootIsPreserved(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"model.json#/$defs/A"},"B":{"type":"string"}}}}');
        $this->put('model.json', '{"$defs":{"A":{"type":"object","properties":{"b":{"$ref":"api.json#/components/schemas/B"}}}}}');
        $result = dirname($root) . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $bundle = json_decode((string) file_get_contents($result), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('#/components/schemas/B', $bundle->{'x-openapi-generator-bundle'}->documents->{'model.json'}->{'$defs'}->A->properties->b->{'$ref'});
    }

    public function testReferenceUnderNestedIdScopeFails(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"model.json#/$defs/A"}}}}');
        $this->put('model.json', '{"$id":"other.json","$defs":{"A":{"type":"string"}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['input' => $root, 'output' => $result]));
        self::assertStringContainsString('unsupported identity scope', $tester->getDisplay());
        self::assertFileDoesNotExist($result);
    }

    public function testRecursiveComponentBundleGeneratesModels(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Node":{"$ref":"model.json#/components/schemas/Node"}}}}');
        $this->put('model.json', '{"components":{"schemas":{"Node":{"type":"object","properties":{"next":{"$ref":"#/components/schemas/Node"}}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        $model = $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Node.php';
        self::assertFileExists($model);
        self::assertStringContainsString('?Node $next', (string) file_get_contents($model));
    }

    public function testBundlePreservesCollidingComponentIdentitiesAndSourceLocations(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Holder":{"type":"object","properties":{"a":{"$ref":"one/models.json#/components/schemas/User"},"b":{"$ref":"two/models.json#/components/schemas/User"}}}}}}');
        $this->put('one/models.json', '{"components":{"schemas":{"User":{"type":"object","properties":{"first":{"type":"string"}}}}}}');
        $this->put('two/models.json', '{"components":{"schemas":{"User":{"type":"object","properties":{"second":{"type":"integer"}}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());

        $resolver = new LocalReferenceResolver();
        $original = $resolver->resolve($root);
        $bundled = $resolver->resolve($result);
        self::assertSame($original['components'], $bundled['components']);
        self::assertSame(
            [realpath($result), '/x-openapi-generator-bundle/documents/one~1models.json/components/schemas/User/properties/first'],
            $resolver->sourceLocation('/components/schemas/OneModelsUser/properties/first'),
        );
        self::assertSame($original['components'], $resolver->resolve($root)['components']);
    }

    public function testExternalReferenceToRootResolvesWhenGenerating(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"model.json#/$defs/A"},"B":{"type":"string"}}}}');
        $this->put('model.json', '{"$defs":{"A":{"type":"object","properties":{"b":{"$ref":"api.json#/components/schemas/B"}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $resolved = (new LocalReferenceResolver())->resolve($result);
        self::assertSame('#/components/schemas/B', $resolved['components']['schemas']['A']['properties']['b']['$ref']);
    }

    public function testMalformedBundleReferencesAndEntriesFailExplicitly(): void
    {
        $document = ['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => (object) [],
            'components' => ['schemas' => ['A' => ['$ref' => '#/x-openapi-generator-bundle/documents/model.json']]]];
        $cases = [
            [['model.json' => ['$ref' => '#anchor']], 'Invalid JSON Pointer'],
            [['model.json' => ['$ref' => '#/%zz']], 'Invalid percent-encoding'],
            [['model.json' => ['$ref' => '#/x-openapi-generator-bundle/documents/model.json/bad~2escape']], 'JSON Pointer escape'],
            [['model.json' => ['$ref' => 'outside.json']], 'External references'],
            [['model.json' => ['$ref' => '#/x-openapi-generator-bundle/documents/unknown']], 'Unknown bundle document'],
            [['../outside.json' => []], 'Invalid x-openapi-generator-bundle document entry'],
            [['model.json' => true], 'Invalid x-openapi-generator-bundle document entry'],
            [[], 'Invalid x-openapi-generator-bundle documents'],
        ];
        foreach ($cases as $index => [$documents, $message]) {
            $document['x-openapi-generator-bundle'] = ['documents' => (object) $documents];
            $input = $this->put('bad' . $index . '.json', json_encode($document, JSON_THROW_ON_ERROR));
            try {
                (new LocalReferenceResolver())->resolve($input);
                self::fail('Expected invalid bundle to be rejected: ' . $index);
            } catch (ReferenceResolutionException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testRecursiveNonComponentBundleWithRootAliasGeneratesUsableModel(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Node":{"$ref":"model.json#/$defs/Node"}}}}');
        $this->put('model.json', '{"$defs":{"Node":{"type":"object","properties":{"value":{"type":"string"},"next":{"$ref":"#/$defs/Node"}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $resolved = (new LocalReferenceResolver())->resolve($result);
        self::assertSame('#/components/schemas/Node', $resolved['components']['schemas']['Node']['properties']['next']['$ref']);
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        $config->modelNamespace = 'BundledRecursive' . bin2hex(random_bytes(6));
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        require $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Node.php';
        $class = $config->modelNamespace . '\\Node';
        $input = ['value' => 'first', 'next' => ['value' => 'second']];
        $node = $class::fromArray($input);
        self::assertInstanceOf($class, $node->next);
        self::assertSame($input, $node->toArray());
    }

    public function testRecursiveNonComponentWithoutRootAliasFailsExplicitly(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Holder":{"type":"object","properties":{"node":{"$ref":"model.json#/$defs/Node"}}}}}}');
        $this->put('model.json', '{"$defs":{"Node":{"type":"object","properties":{"next":{"$ref":"#/$defs/Node"}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Circular');
        (new LocalReferenceResolver())->resolve($result);
    }

    public function testMutuallyRecursiveNonComponentRootAliasesResolve(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"model.json#/$defs/A"},"B":{"$ref":"model.json#/$defs/B"}}}}');
        $this->put('model.json', '{"$defs":{"A":{"type":"object","properties":{"b":{"$ref":"#/$defs/B"}}},"B":{"type":"object","properties":{"a":{"$ref":"#/$defs/A"}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $resolved = (new LocalReferenceResolver())->resolve($result);
        self::assertSame('#/components/schemas/B', $resolved['components']['schemas']['A']['properties']['b']['$ref']);
        self::assertSame('#/components/schemas/A', $resolved['components']['schemas']['B']['properties']['a']['$ref']);
        $config = new GeneratorConfig();
        $config->specFile = $result;
        $config->outputDir = $this->directory . DIRECTORY_SEPARATOR . 'generated';
        $config->modelNamespace = 'BundledMutual' . bin2hex(random_bytes(6));
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, $this->directory);
        require $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'A.php';
        require $config->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'B.php';
        $classA = $config->modelNamespace . '\\A';
        $classB = $config->modelNamespace . '\\B';
        $input = ['b' => ['a' => []]];
        $model = $classA::fromArray($input);
        self::assertInstanceOf($classB, $model->b);
        self::assertInstanceOf($classA, $model->b->a);
        self::assertSame($input, $model->toArray());
    }

    public function testDuplicateNonComponentAliasesUseDeterministicName(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"Z":{"$ref":"model.json#/$defs/Node"},"A":{"$ref":"model.json#/$defs/Node"}}}}');
        $this->put('model.json', '{"$defs":{"Node":{"type":"object","properties":{"next":{"$ref":"#/$defs/Node"}}}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $resolved = (new LocalReferenceResolver())->resolve($result);
        foreach (['A', 'Z'] as $name) {
            self::assertSame('#/components/schemas/A', $resolved['components']['schemas'][$name]['properties']['next']['$ref']);
        }
    }

    public function testNonComponentAliasCyclesWithoutSchemasFail(): void
    {
        $root = $this->put('api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"model.json#/$defs/A"},"B":{"$ref":"model.json#/$defs/B"}}}}');
        $this->put('model.json', '{"$defs":{"A":{"$ref":"#/$defs/B"},"B":{"$ref":"#/$defs/A"}}}');
        $result = $this->directory . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('Circular');
        (new LocalReferenceResolver())->resolve($result);
    }

    public function testEncodedRootComponentReferenceAndPercentDirectory(): void
    {
        $root = $this->put('%20dir/api.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"123#/$defs/A"},"B%20":{"type":"string"}}}}');
        $this->put('%20dir/123', '{"$defs":{"A":{"type":"object","properties":{"b":{"$ref":"api.json#/components/schemas/B%2520"}}}}}');
        $result = dirname($root) . DIRECTORY_SEPARATOR . 'out.json';
        $tester = new CommandTester(new BundleCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['input' => $root, 'output' => $result]), $tester->getDisplay());
        $resolved = (new LocalReferenceResolver())->resolve($result);
        self::assertSame('#/components/schemas/B%2520', $resolved['components']['schemas']['A']['properties']['b']['$ref']);
    }

    public function testInvalidEmbeddedReferenceReportsBundleLocation(): void
    {
        $input = $this->put('bad.json', '{"openapi":"3.1.0","info":{"title":"t","version":"1"},"paths":{},"components":{"schemas":{"A":{"$ref":"#/x-openapi-generator-bundle/documents/models.json/%24defs/A"}}},"x-openapi-generator-bundle":{"documents":{"models.json":{"$defs":{"A":{"type":"object","properties":{"bad":{"$ref":"#/%zz"}}}}}}}}');
        $diagnostics = new DiagnosticBag();
        self::assertNull((new OpenApiLoader())->inspectFile($input, $diagnostics));
        $errors = $diagnostics->all();
        self::assertNotEmpty($errors);
        self::assertSame(realpath($input), $errors[0]->document);
        self::assertSame('/x-openapi-generator-bundle/documents/models.json/$defs/A/properties/bad/$ref', $errors[0]->pointer);
        self::assertStringContainsString('Invalid percent-encoding', $errors[0]->message);
    }

    private function put(string $name, string $contents): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
        if (!is_dir(dirname($path))) {
            self::assertTrue(mkdir(dirname($path), 0777, true));
        }
        self::assertNotFalse(file_put_contents($path, $contents));

        return $path;
    }
}

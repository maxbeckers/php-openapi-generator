<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class OpenApi32GenerationTest extends TestCase
{
    use GeneratedCodeTestSupport;

    protected function setUp(): void
    {
        $this->initializeGeneratedCodeTestSupport();
    }

    protected function tearDown(): void
    {
        $this->removeGeneratedCodeOutput();
    }

    public static function serverTargets(): iterable
    {
        yield 'plain' => [FrameworkTarget::None, null, null];
        yield 'symfony' => [FrameworkTarget::Symfony, 'WidgetsApiController.php', "methods: ['QUERY']"];
        yield 'laravel' => [FrameworkTarget::Laravel, 'WidgetsApiRoutes.php', "Route::match(['QUERY'], '/search'"];
    }

    public static function frameworkTargets(): iterable
    {
        yield 'symfony' => [FrameworkTarget::Symfony];
        yield 'laravel' => [FrameworkTarget::Laravel];
    }

    #[DataProvider('frameworkTargets')]
    public function testGitHubMultiSegmentFrameworkRoutes(FrameworkTarget $target): void
    {
        $namespace = 'Generated\\MultiSegment' . bin2hex(random_bytes(5));
        $config = new GeneratorConfig();
        $config->specFile = 'github-multi-segment-paths.yaml';
        $config->modelNamespace = $namespace . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = $namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->frameworkTarget = $target;
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures', false);
        $this->assertAllGeneratedFilesLint($output);
        $loader = static function (string $class) use ($namespace, $output): void {
            if (str_starts_with($class, $namespace . '\\')) {
                $path = $output . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($namespace) + 1)) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        };
        spl_autoload_register($loader);
        try {
            $controller = $namespace . '\\Api\\RepositoriesApiController';
            $handler = $this->getMockBuilder($controller)->onlyMethods(['getContent', 'getStorageRecords'])->getMockForAbstractClass();
            $handler->expects(self::once())->method('getContent')->with('acme', 'dir/a b/file.txt');
            $handler->expects(self::once())->method('getStorageRecords')->with('sha256:abc/part');
            $cases = [
                ['getContentAction', '/repos/acme/contents/dir/a%20b/file.txt', 'path', 'dir/a b/file.txt'],
                ['getStorageRecordsAction', '/artifacts/sha256%3Aabc/part/metadata/storage-records', 'digest', 'sha256:abc/part'],
            ];
            if ($target === FrameworkTarget::Symfony) {
                $routes = new \Symfony\Component\Routing\RouteCollection();
                foreach ($cases as [$action]) {
                    $attribute = (new ReflectionMethod($controller, $action))
                        ->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
                    $routes->add($action, new \Symfony\Component\Routing\Route($attribute->path, requirements: $attribute->requirements, methods: $attribute->methods));
                }
                $matcher = new \Symfony\Component\Routing\Matcher\UrlMatcher($routes, new \Symfony\Component\Routing\RequestContext(method: 'GET'));
                foreach ($cases as [$action, $url, $name, $value]) {
                    $match = $matcher->match($url);
                    self::assertSame($action, $match['_route']);
                    self::assertSame($value, $match[$name]);
                    $request = \Symfony\Component\HttpFoundation\Request::create($url, 'GET');
                    $request->attributes->add($match);
                    self::assertSame(204, $handler->$action($request)->getStatusCode());
                }
            } else {
                $container = new \Illuminate\Container\Container();
                $router = new \Illuminate\Routing\Router($this->createMock(\Illuminate\Contracts\Events\Dispatcher::class), $container);
                $container->instance('router', $router);
                $previous = \Illuminate\Support\Facades\Facade::getFacadeApplication();
                \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
                try {
                    ($namespace . '\\Api\\RepositoriesApiRoutes')::register();
                } finally {
                    \Illuminate\Support\Facades\Facade::clearResolvedInstance('router');
                    \Illuminate\Support\Facades\Facade::setFacadeApplication($previous);
                }
                foreach ($cases as [$action, $url, $name, $value]) {
                    $route = $router->getRoutes()->match(\Illuminate\Http\Request::create($url, 'GET'));
                    self::assertSame($controller . '@' . $action, $route->getActionName());
                    self::assertSame($value, $route->parameter($name));
                    $request = \Illuminate\Http\Request::create($url, 'GET');
                    $request->setRouteResolver(static fn () => $route);
                    self::assertSame(204, $handler->$action($request)->getStatusCode());
                }
            }
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    #[DataProvider('serverTargets')]
    public function testQueryOperationIsGeneratedForServerTargets(FrameworkTarget $target, ?string $file, ?string $expected): void
    {
        $config = new GeneratorConfig();
        $config->specFile = 'openapi-32-query.yaml';
        $config->modelNamespace = 'Generated\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = 'Generated\\Api';
        $config->apiOutputDir = 'Api';
        $config->frameworkTarget = $target;
        $config->strictSpecValidation = true;
        $config->includeOperationIds = ['search'];
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures', false);
        $this->assertAllGeneratedFilesLint($output);

        $interface = file_get_contents($output . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'WidgetsApiInterface.php');
        self::assertIsString($interface);
        self::assertStringContainsString('function search(', $interface);
        if ($file !== null && $expected !== null) {
            $generated = file_get_contents($output . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . $file);
            self::assertIsString($generated);
            self::assertStringContainsString($expected, $generated);
        }
    }

    #[DataProvider('frameworkTargets')]
    public function testQueryFrameworkRouteAndControllerMapBody(FrameworkTarget $target): void
    {
        $namespace = 'Generated\\Query' . bin2hex(random_bytes(5));
        $config = new GeneratorConfig();
        $config->specFile = 'openapi-32-query.yaml';
        $config->modelNamespace = $namespace . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = $namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->frameworkTarget = $target;
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures', false);
        $loader = static function (string $class) use ($namespace, $output): void {
            if (str_starts_with($class, $namespace . '\\')) {
                $path = $output . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($namespace) + 1)) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        };
        spl_autoload_register($loader);
        try {
            $controllerClass = $namespace . '\\Api\\WidgetsApiController';
            $resultClass = $namespace . '\\Model\\SearchResult';
            $controller = $this->getMockBuilder($controllerClass)->onlyMethods(['search'])->getMockForAbstractClass();
            $controller->expects(self::once())->method('search')
                ->with(self::callback(static fn ($body): bool => $body->term === 'example'))
                ->willReturn($resultClass::fromArray(['value' => 'matched']));

            if ($target === FrameworkTarget::Symfony) {
                $attribute = (new ReflectionMethod($controllerClass, 'searchAction'))
                    ->getAttributes(\Symfony\Component\Routing\Attribute\Route::class)[0]->newInstance();
                $routes = new \Symfony\Component\Routing\RouteCollection();
                $routes->add('search', new \Symfony\Component\Routing\Route($attribute->path, methods: $attribute->methods));
                $context = new \Symfony\Component\Routing\RequestContext(method: 'QUERY');
                self::assertSame('search', (new \Symfony\Component\Routing\Matcher\UrlMatcher($routes, $context))->match('/search')['_route']);
                $request = \Symfony\Component\HttpFoundation\Request::create('/search', 'QUERY', server: ['CONTENT_TYPE' => 'application/json'], content: '{"term":"example"}');
            } else {
                $container = new \Illuminate\Container\Container();
                $router = new \Illuminate\Routing\Router($this->createMock(\Illuminate\Contracts\Events\Dispatcher::class), $container);
                $container->instance('router', $router);
                $previous = \Illuminate\Support\Facades\Facade::getFacadeApplication();
                \Illuminate\Support\Facades\Facade::setFacadeApplication($container);
                try {
                    ($namespace . '\\Api\\WidgetsApiRoutes')::register();
                } finally {
                    \Illuminate\Support\Facades\Facade::clearResolvedInstance('router');
                    \Illuminate\Support\Facades\Facade::setFacadeApplication($previous);
                }
                $request = \Illuminate\Http\Request::create('/search', 'QUERY', server: ['CONTENT_TYPE' => 'application/json'], content: '{"term":"example"}');
                self::assertSame($controllerClass . '@searchAction', $router->getRoutes()->match($request)->getActionName());
            }
            $response = $controller->searchAction($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['value' => 'matched'], json_decode($response->getContent(), true));
        } finally {
            spl_autoload_unregister($loader);
        }
    }
}

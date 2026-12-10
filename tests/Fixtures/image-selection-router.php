<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$namespace = getenv('RAW_MULTIPART_NAMESPACE');
$root = getenv('RAW_MULTIPART_OUTPUT');
if (!is_string($namespace) || !is_string($root)) {
    throw new RuntimeException('Missing generated code configuration.');
}
spl_autoload_register(static function (string $class) use ($namespace, $root): void {
    $prefix = $namespace . '\\';
    if (str_starts_with($class, $prefix)) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});
eval(sprintf(
    'namespace %s\\Server\\Api; final class HttpImageSelectionController extends ImagesApiController {
        public function editImages(\\%s\\Server\\Model\\ImageEditUpload|\\%s\\Server\\Model\\ImageEditJson $body): void {
            header("Content-Type: application/json");
            echo json_encode($body->toRequestArray(), JSON_THROW_ON_ERROR);
        }
    }',
    $namespace,
    $namespace,
    $namespace,
));
$class = $namespace . '\\Server\\Api\\HttpImageSelectionController';
(new $class())->editImagesAction(Request::createFromGlobals());

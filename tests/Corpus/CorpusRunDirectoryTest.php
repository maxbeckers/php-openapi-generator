<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Corpus;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class CorpusRunDirectoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'corpus-retention-test-' . bin2hex(random_bytes(8));
        if (!mkdir($this->root)) {
            throw new RuntimeException('Unable to create test directory.');
        }
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isLink() || !$item->isDir() ? unlink($item->getPathname()) : rmdir($item->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{bool, int, int}> */
    public static function retentionCases(): iterable
    {
        yield 'success cleans' => [false, 0, 0];
        yield 'failure cleans' => [false, 7, 7];
        yield 'fatal error cleans' => [false, -1, 255];
        yield 'success retains' => [true, 0, 0];
        yield 'failure retains' => [true, 7, 7];
        yield 'fatal error retains' => [true, -1, 255];
    }

    #[DataProvider('retentionCases')]
    public function testOnlyCurrentInvocationIsCleanedOnExit(bool $retain, int $exitCode, int $expectedStatus): void
    {
        $runs = $this->root . DIRECTORY_SEPARATOR . 'runs';
        $old = $runs . DIRECTORY_SEPARATOR . 'preexisting';
        CorpusSupport::makeDirectory($old);
        file_put_contents($old . DIRECTORY_SEPARATOR . 'keep.txt', 'old output');
        $report = $this->root . DIRECTORY_SEPARATOR . 'report.json';
        file_put_contents($report, 'report');
        $script = <<<'PHP'
            require $argv[1];
            $run = new \MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusRunDirectory($argv[2], $argv[3] === 'yes');
            register_shutdown_function(static function () use ($run): void { $run->cleanup(); });
            $case = $run->newCasePath('sample');
            mkdir($case);
            mkdir($case . DIRECTORY_SEPARATOR . 'Model');
            file_put_contents($case . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Example.php', 'output');
            file_put_contents($argv[4], $case);
            if ($argv[5] === '-1') {
                throw new \RuntimeException('simulated fatal failure');
            }
            exit((int) $argv[5]);
            PHP;
        $pathFile = $this->root . DIRECTORY_SEPARATOR . 'created.txt';
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        try {
            $process = proc_open([
                PHP_BINARY, '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php',
                $runs, $retain ? 'yes' : 'no', $pathFile, (string) $exitCode,
            ], [STDIN, $stdout, $stderr], $pipes);
            self::assertIsResource($process);
            $status = proc_close($process);
            rewind($stderr);
            self::assertSame($expectedStatus, $status, (string) stream_get_contents($stderr));
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
        $case = file_get_contents($pathFile);
        self::assertIsString($case);
        if ($retain) {
            self::assertFileExists($case . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Example.php');
        } else {
            self::assertDirectoryDoesNotExist(dirname($case));
        }
        self::assertSame('old output', file_get_contents($old . DIRECTORY_SEPARATOR . 'keep.txt'));
        self::assertSame('report', file_get_contents($report));
    }

    public function testCleanupDoesNotFollowLinksOutsideTheRun(): void
    {
        $external = $this->root . DIRECTORY_SEPARATOR . 'external';
        mkdir($external);
        file_put_contents($external . DIRECTORY_SEPARATOR . 'keep.txt', 'untouched');
        $run = new CorpusRunDirectory($this->root . DIRECTORY_SEPARATOR . 'runs', false);
        $case = $run->newCasePath('links');
        mkdir($case);
        $link = $case . DIRECTORY_SEPARATOR . 'external-link';
        if (!@symlink($external, $link)) {
            $run->cleanup();
            self::markTestSkipped('Creating directory symlinks is not permitted.');
        }
        $run->cleanup();
        self::assertDirectoryDoesNotExist(dirname($case));
        self::assertSame('untouched', file_get_contents($external . DIRECTORY_SEPARATOR . 'keep.txt'));
    }

    public function testReplacedRunDirectoryIsNeverDeleted(): void
    {
        $run = new CorpusRunDirectory($this->root . DIRECTORY_SEPARATOR . 'runs', false);
        $case = $run->newCasePath('sample');
        $directory = dirname($case);
        self::assertTrue(rename($directory, $directory . '-moved'));
        self::assertTrue(mkdir($directory));
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'keep.txt', 'replacement');
        try {
            $run->cleanup();
            self::fail('Cleanup must reject a replaced directory.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Refusing to clean', $exception->getMessage());
        }
        self::assertSame('replacement', file_get_contents($directory . DIRECTORY_SEPARATOR . 'keep.txt'));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidOptions(): iterable
    {
        yield 'duplicate retention flag' => [['check', '--retain-output', '--retain-output']];
        yield 'retention for download' => [['download', '--retain-output']];
        yield 'too many arguments' => [['check', 'openai', 'extra']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidOptions')]
    public function testRunnerRejectsInvalidOptions(array $arguments): void
    {
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        try {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . DIRECTORY_SEPARATOR . 'run.php', ...$arguments],
                [STDIN, $stdout, $stderr],
                $pipes,
            );
            self::assertIsResource($process);
            self::assertSame(1, proc_close($process));
            rewind($stderr);
            self::assertStringContainsString('Usage:', (string) stream_get_contents($stderr));
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }
}

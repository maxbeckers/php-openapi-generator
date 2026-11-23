<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Corpus;

use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;

final class CorpusSupport
{
    public static function verifyInput(string $file, string $sha256): void
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Missing corpus input: ' . $file . '. Run composer corpus:download first.');
        }
        if (hash_file('sha256', $file) !== $sha256) {
            throw new \RuntimeException('Checksum mismatch for corpus input: ' . $file . '. Remove this cached file and download it again.');
        }
    }

    public static function download(string $url, string $file, string $sha256): void
    {
        if (is_file($file)) {
            self::verifyInput($file, $sha256);

            return;
        }
        self::makeDirectory(dirname($file));
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            self::run([
                'curl', '--fail', '--location', '--silent', '--show-error',
                '--proto', '=https', '--proto-redir', '=https',
                '--retry', '3', '--connect-timeout', '30', '--max-time', '300',
                '--output', $temporary, $url,
            ], 'Downloading ' . $url);
            self::verifyInput($temporary, $sha256);
            if (!rename($temporary, $file)) {
                throw new \RuntimeException('Unable to install corpus input: ' . $file);
            }
        } catch (\Throwable $exception) {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new \RuntimeException('Unable to remove incomplete download: ' . $temporary, 0, $exception);
            }
            throw $exception;
        }
    }

    /** @return list<string> */
    public static function snapshot(DiagnosticBag $diagnostics): array
    {
        $rows = [];
        foreach ($diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === 'document.unreadable') {
                throw new \RuntimeException('Corpus documents must parse successfully: ' . $diagnostic);
            }
            $rows[] = $diagnostic->severity . ' ' . $diagnostic->code . ' ' . $diagnostic->pointer;
        }
        sort($rows, SORT_STRING);

        return $rows;
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     */
    public static function assertSnapshot(array $expected, array $actual): void
    {
        if ($expected !== $actual) {
            $removed = array_diff($expected, $actual);
            $added = array_diff($actual, $expected);
            throw new \RuntimeException(
                "Corpus diagnostics changed; review support improvements as well as regressions.\n"
                . 'Missing (' . count($removed) . "):\n" . implode("\n", $removed)
                . "\nUnexpected (" . count($added) . "):\n" . implode("\n", $added),
            );
        }
    }

    public static function makeDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create corpus directory: ' . $directory);
        }
    }

    public static function writeJson(string $file, mixed $value): void
    {
        self::makeDirectory(dirname($file));
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($file, $json) === false) {
            throw new \RuntimeException('Unable to write corpus report: ' . $file);
        }
    }

    /** @param list<string> $command */
    public static function run(array $command, string $label): void
    {
        fwrite(STDOUT, $label . "\n");
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to start: ' . $label);
        }
        $status = proc_close($process);
        if ($status !== 0) {
            throw new \RuntimeException($label . ' failed with exit code ' . $status . '.');
        }
    }
}

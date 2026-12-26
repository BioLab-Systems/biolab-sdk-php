<?php

declare(strict_types=1);

namespace BioLabRun\Sdk\Tests;

/** Starts the shared stand-in API (testserver/server.py) once for the test run. */
final class TestServer
{
    public const KEY = 'blr_test_key';

    /** @var resource|null */
    private static $proc = null;
    /** @var array<int, resource> */
    private static array $pipes = [];
    private static ?string $base = null;

    /** The folder holding testserver/ and testdata/: this repository's root, or the one above it. */
    public static function sharedRoot(): string
    {
        foreach ([dirname(__DIR__), dirname(__DIR__, 2)] as $dir) {
            if (is_file($dir . '/testserver/server.py')) {
                return $dir;
            }
        }
        throw new \RuntimeException('testserver/server.py not found');
    }

    public static function start(): string
    {
        if (self::$base !== null) {
            return self::$base;
        }
        $cmd = ['python3', self::sharedRoot() . '/testserver/server.py', '0'];
        self::$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], self::$pipes);
        $line = trim((string) fgets(self::$pipes[1]));
        if (!str_starts_with($line, 'listening on ')) {
            throw new \RuntimeException("test server did not start: {$line}");
        }
        $port = (int) substr($line, strrpos($line, ' ') + 1);
        self::$base = "http://127.0.0.1:{$port}";
        register_shutdown_function(static function (): void {
            if (self::$proc !== null) {
                proc_terminate(self::$proc);
            }
        });
        return self::$base;
    }

    public static function control(string $path, string $method = 'POST'): mixed
    {
        $ch = curl_init(self::start() . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $method === 'POST' ? '' : null]);
        $body = (string) curl_exec($ch);
        curl_close($ch);
        return $body === '' ? null : json_decode($body, true);
    }

    /** @return list<array<string, mixed>> What the server received since the last reset. */
    public static function log(): array
    {
        return self::control('/__log', 'GET');
    }
}

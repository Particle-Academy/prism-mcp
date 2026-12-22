<?php

declare(strict_types=1);

/**
 * A real HTTP server on a loopback address, for redirect tests.
 *
 * Fakes cannot answer the question these tests ask — what the HTTP client does
 * on the wire when a server answers with a redirect — so this runs `php -S` on
 * a 127.x address and records every request it receives.
 */
final class RedirectLoopback
{
    /** @var resource */
    private $process;

    private function __construct(
        public readonly string $host,
        public readonly int $port,
        private readonly string $log,
        private readonly string $config,
        mixed $process,
    ) {
        $this->process = $process;
    }

    /**
     * The server takes a free port itself and says which, and is returned only
     * once it has answered a value made for this start and that request is in
     * its own log. A listener answering on the port is not enough: on Windows
     * the server starts on a port that is already taken, and the other
     * listener gets the requests.
     *
     * @param  int  $port  0 for any free port; a test names one to say what happens when it is taken.
     */
    public static function start(string $host, int $port = 0): self
    {
        $nonce = bin2hex(random_bytes(16));
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'redirect-loopback-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $log = $dir.DIRECTORY_SEPARATOR.'requests.log';
        $config = $dir.DIRECTORY_SEPARATOR.'rules.json';
        $errors = $dir.DIRECTORY_SEPARATOR.'err.txt';
        touch($log);
        file_put_contents($config, (string) json_encode(['body' => $nonce]));

        $env = getenv();
        $env['REDIRECT_LOOPBACK_LOG'] = $log;
        $env['REDIRECT_LOOPBACK_CONFIG'] = $config;

        $process = proc_open(
            [PHP_BINARY, '-S', "{$host}:{$port}", __DIR__.DIRECTORY_SEPARATOR.'redirect-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $dir.DIRECTORY_SEPARATOR.'out.txt', 'w'], 2 => ['file', $errors, 'w']],
            $pipes,
            $dir,
            $env,
        );
        if (! is_resource($process)) {
            throw new RuntimeException("Cannot start a server on {$host}:{$port}");
        }

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline && proc_get_status($process)['running']) {
            $said = (string) file_get_contents($errors);
            if (preg_match('~Development Server \(http://[^)]*:([1-9]\d*)\) started~', $said, $started) !== 1) {
                usleep(20_000);

                continue;
            }

            $port = (int) $started[1];
            if (self::answers($host, $port, $nonce) && str_contains((string) file_get_contents($log), "/{$nonce}")) {
                file_put_contents($log, '');
                file_put_contents($config, '{}');

                return new self($host, $port, $log, $config, $process);
            }

            break;
        }

        $said = trim((string) file_get_contents($errors));
        proc_terminate($process);
        proc_close($process);

        throw new RuntimeException("The server on {$host}:{$port} did not answer as the one this test started. Its files are in {$dir}. It said: {$said}");
    }

    /** Whether the listener on the port gives the value back within two seconds. */
    private static function answers(string $host, int $port, string $nonce): bool
    {
        // A listener that is not ours may refuse, hang or answer something
        // else; the test runner's error handler would report the first two.
        set_error_handler(static fn (): bool => true);
        try {
            return file_get_contents("http://{$host}:{$port}/{$nonce}", false, stream_context_create([
                'http' => ['timeout' => 2, 'follow_location' => 0, 'ignore_errors' => true],
            ])) === $nonce;
        } finally {
            restore_error_handler();
        }
    }

    public function origin(): string
    {
        return "http://{$this->host}:{$this->port}";
    }

    /**
     * @param  list<array{match: string, status: int, location: string, body?: string}>  $redirects
     */
    public function answer(array $redirects = [], string $body = '{}', string $contentType = 'application/json'): void
    {
        file_put_contents($this->config, json_encode([
            'redirects' => $redirects,
            'body' => $body,
            'contentType' => $contentType,
        ], JSON_UNESCAPED_SLASHES));
    }

    /** Answer every request with this many megabytes of spaces, sent in pieces. */
    public function answerRepeated(int $megabytes, bool $gzip): void
    {
        file_put_contents($this->config, json_encode(['megabytes' => $megabytes, 'gzip' => $gzip]));
    }

    /**
     * Every request this server has received, in order.
     *
     * @return list<array{method: string, uri: string, headers: array<string, string>, body: string}>
     */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->log)));

        return array_values(array_map(fn (string $line): array => json_decode($line, true), $lines));
    }

    /** Everything this server received, as one string, to search for a value. */
    public function received(): string
    {
        return (string) file_get_contents($this->log);
    }

    /** @param  bool  $keep  Leaves the request log and what the server printed, and says where. */
    public function stop(bool $keep = false): void
    {
        proc_terminate($this->process);
        proc_close($this->process);

        $dir = dirname($this->log);
        if ($keep) {
            fwrite(STDERR, "\nThe files of the server on {$this->host}:{$this->port} are in {$dir}\n");

            return;
        }
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}

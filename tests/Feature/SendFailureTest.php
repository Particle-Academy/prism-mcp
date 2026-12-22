<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\ServerTimedOut;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;

/*
 * Which failure a caller sees when sending goes wrong. A timeout can be
 * retried and the others usually can't.
 */

function sendingFailure(string $url = 'https://mcp.test/mcp'): ?Throwable
{
    try {
        (new HttpTransport(app(Factory::class), $url, 'acme'))->send('{}');
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** An exception that knows its cURL error number, as the HTTP client's own does. */
function connectionFailure(string $message, ?int $errno): ConnectionException
{
    $cause = new class($message, $errno) extends RuntimeException
    {
        public function __construct(string $message, private readonly ?int $errno)
        {
            parent::__construct($message);
        }

        /** @return array<string, int> */
        public function getHandlerContext(): array
        {
            return $this->errno === null ? [] : ['errno' => $this->errno];
        }
    };

    return new ConnectionException($message, 0, $cause);
}

it('reports anything thrown while sending as a transport failure', function (Throwable $thrown): void {
    Http::fake();
    Http::globalRequestMiddleware(fn () => throw $thrown);

    $failure = sendingFailure();

    expect($failure::class)->toBe(TransportFailure::class)
        ->and($failure->getMessage())->not->toContain('private detail')
        ->and($failure->getPrevious())->toBeNull();
})->with([
    'JsonException' => [fn () => new JsonException('private detail')],
    'ErrorException' => [fn () => new ErrorException('private detail')],
    'LogicException' => [fn () => new LogicException('private detail')],
    'TypeError' => [fn () => new TypeError('private detail')],
    'Exception' => [fn () => new Exception('private detail')],
]);

it('does not read a timeout out of a URL', function (string $message, ?int $errno): void {
    $thrown = 0;
    Http::fake(function () use ($message, $errno, &$thrown): never {
        $thrown++;

        throw connectionFailure($message, $errno);
    });

    expect(sendingFailure())->toBeInstanceOf(TransportFailure::class)
        ->and($thrown)->toBe(1);
})->with([
    'a refused connection' => ['cURL error 7: Failed to connect for https://mcp.test/mcp?timeout=30', 7],
    'a refused redirect' => ['Redirect URI, ftp://x/timeout, does not use one of the allowed redirect protocols: http, https', null],
    'error 28 in the URL' => ['cURL error 7: Failed to connect for https://mcp.test/mcp?q=cURL error 28: timed out', 7],
]);

it('reports the error number of a timeout as a timeout', function (string $message, ?int $errno): void {
    Http::fake(fn () => throw connectionFailure($message, $errno));

    expect(sendingFailure())->toBeInstanceOf(ServerTimedOut::class);
})->with([
    'by number' => ['The server was too slow', 28],
    'by the message of the client' => ['cURL error 28: Operation too slow', null],
]);

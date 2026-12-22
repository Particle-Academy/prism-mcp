<?php

declare(strict_types=1);

use GuzzleHttp\HandlerStack;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * The most a server can send is counted while it is read, after any
 * decompression, so the limit bounds what a worker holds.
 */

function boundedTransport(string $url, int $limit): HttpTransport
{
    return (new HttpTransport(app(Factory::class), $url, 'acme'))->withTimeout(20)->withMaxResponseBytes($limit);
}

/** What sending throws, and how many bytes the peak memory grew by. */
function refusedWithin(HttpTransport $transport): array
{
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $failure = null;

    try {
        $transport->send('{}');
    } catch (TransportFailure $e) {
        $failure = $e;
    }

    return [$failure, memory_get_peak_usage() - $before];
}

describe('on a real connection', function (): void {
    beforeEach(function (): void {
        $this->server = RedirectLoopback::start('127.0.0.1');
    });

    afterEach(function (): void {
        $this->server->stop($this->status()->isFailure() || $this->status()->isError());
    });

    it('stops at the limit without holding the rest', function (bool $gzip): void {
        $this->server->answerRepeated(48, $gzip);

        [$failure, $grew] = refusedWithin(boundedTransport($this->server->origin().'/mcp', 1_000_000));

        expect($failure)->toBeInstanceOf(TransportFailure::class)
            ->and($failure->getMessage())->toContain('transport limit')
            ->and($grew)->toBeLessThan(8_000_000)
            ->and($this->server->requests())->toHaveCount(1);
    })->with(['as sent' => [false], 'compressed' => [true]]);

    it('reads the answer after a redirect without the body of the redirect', function (): void {
        $this->server->answer(
            [['match' => '/mcp', 'status' => 307, 'location' => '/landed', 'body' => 'moved, see /landed']],
            '{"answer":true}',
        );

        expect(boundedTransport($this->server->origin().'/mcp', 1_000)->send('{}'))->toBe('{"answer":true}')
            ->and($this->server->requests())->toHaveCount(2);
    });

    it('reads the answer after several redirects that each have a body, and counts every body', function (): void {
        $this->server->answer([
            ['match' => '/mcp', 'status' => 307, 'location' => '/one', 'body' => str_repeat('a', 400)],
            ['match' => '/one', 'status' => 308, 'location' => '/two', 'body' => str_repeat('b', 400)],
            ['match' => '/two', 'status' => 307, 'location' => '/landed', 'body' => str_repeat('c', 400)],
        ], '{"answer":true}');
        $url = $this->server->origin().'/mcp';

        // 1,215 bytes in all.
        expect(boundedTransport($url, 1_215)->send('{}'))->toBe('{"answer":true}')
            ->and($this->server->requests())->toHaveCount(4)
            ->and(refusedWithin(boundedTransport($url, 1_214))[0]?->getMessage())->toContain('transport limit')
            ->and($this->server->requests())->toHaveCount(8);
    });

    it('reads the last answer alone when the application sends a request again, and counts both', function (): void {
        $server = $this->server;
        app(Factory::class)->globalMiddleware(static fn (callable $next): Closure => static fn (mixed $request, array $options): mixed => $next($request, $options)
            ->then(static function (mixed $first) use ($next, $request, $options, $server): mixed {
                $server->answer(body: '{"answer":"second"}');

                return $next($request, $options);
            }));
        $transport = static function (int $limit) use ($server): HttpTransport {
            $server->answer(body: '{"answer":"the first"}');

            return boundedTransport($server->origin().'/mcp', $limit);
        };

        // 22 bytes and 19.
        expect($transport(41)->send('{}'))->toBe('{"answer":"second"}')
            ->and($server->requests())->toHaveCount(2)
            ->and(refusedWithin($transport(40))[0]?->getMessage())->toContain('transport limit')
            ->and($server->requests())->toHaveCount(4);
    });

    it('stops at the limit when the application has an HTTP handler of its own', function (): void {
        app(Factory::class)->globalOptions(['handler' => HandlerStack::create()]);
        $this->server->answerRepeated(48, false);

        [$failure, $grew] = refusedWithin(boundedTransport($this->server->origin().'/mcp', 1_000_000));

        expect($failure?->getMessage())->toContain('transport limit')
            ->and($grew)->toBeLessThan(8_000_000)
            ->and($this->server->requests())->toHaveCount(1);
    });
});

it('takes a response of exactly the limit and refuses one byte more', function (): void {
    Http::fake(['https://mcp.test/exact' => Http::response(str_repeat('x', 1_000)), 'https://mcp.test/over' => Http::response(str_repeat('x', 1_001))]);

    expect(boundedTransport('https://mcp.test/exact', 1_000)->send('{}'))->toBe(str_repeat('x', 1_000))
        ->and(refusedWithin(boundedTransport('https://mcp.test/over', 1_000))[0])->toBeInstanceOf(TransportFailure::class);
});

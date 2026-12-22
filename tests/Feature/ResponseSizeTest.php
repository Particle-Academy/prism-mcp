<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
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

    it('stops reading at the limit', function (bool $gzip): void {
        $this->server->answerRepeated(48, $gzip);

        // The number in the message is what was read before the transfer was ended.
        $message = (string) refusedWithin(boundedTransport($this->server->origin().'/mcp', 1_000_000))[0]?->getMessage();

        expect(preg_match('/at least ([0-9,]+) bytes, over the 1,000,000-byte transport limit/', $message, $read))->toBe(1)
            ->and((int) str_replace(',', '', $read[1]))->toBeLessThan(1_100_000);
    })->with(['plain' => [false], 'compressed' => [true]]);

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
        $used = new ArrayObject;
        $handler = HandlerStack::create();
        $handler->push(static fn (callable $next): Closure => static function (mixed $request, array $options) use ($next, $used): mixed {
            $used->append(true);

            return $next($request, $options);
        });
        app(Factory::class)->globalOptions(['handler' => $handler]);
        $this->server->answerRepeated(48, false);

        [$failure, $grew] = refusedWithin(boundedTransport($this->server->origin().'/mcp', 1_000_000));

        // Guzzle 8 takes no handler as a request option and refuses the call
        // before anything is sent.
        $refused = version_compare((string) InstalledVersions::getVersion('guzzlehttp/guzzle'), '8.0', '>=');
        if ($refused) {
            expect($failure?->getMessage())->toBe(TransportFailure::exchange('acme')->getMessage())
                ->and($failure?->getMessage())->not->toContain($this->server->origin())
                ->and($failure?->getMessage())->not->toContain('handler')
                ->and($this->server->requests())->toHaveCount(0)
                ->and($used)->toHaveCount(0);

            // Without a handler of the application's own the limit holds.
            app(Factory::class)->globalOptions([]);
            [$failure, $grew] = refusedWithin(boundedTransport($this->server->origin().'/mcp', 1_000_000));
        }

        expect($failure?->getMessage())->toContain('transport limit')
            ->and($grew)->toBeLessThan(8_000_000)
            ->and($this->server->requests())->toHaveCount(1)
            ->and($used)->toHaveCount($refused ? 0 : 1);
    });
});

/** The application's own middleware answers every request with this response. */
function answeredWith(Response $response): void
{
    app(Factory::class)->globalMiddleware(static fn (callable $next): Closure => static fn (): mixed => Create::promiseFor($response));
}

/** A body that fails when it is read, like one the application streams and the server cuts off. Counts the attempts. */
function unreadableBody(ArrayObject $reads): FnStream
{
    $fail = static function () use ($reads): never {
        $reads->append(true);

        throw new RuntimeException('BODY-TEXT https://mcp.test/mcp?key=BODY-KEY');
    };

    return FnStream::decorate(Utils::streamFor('BODY-TEXT'), ['__toString' => $fail, 'read' => $fail, 'getContents' => $fail]);
}

it('reports the HTTP status of an answer whose body cannot be read', function (int $status): void {
    $reads = new ArrayObject;
    answeredWith(new Response($status, [], unreadableBody($reads)));

    // The status is enough: the body is not read at all.
    expect(refusedWithin(boundedTransport('https://mcp.test/mcp', 1_000))[0]?->getMessage())
        ->toBe(TransportFailure::status('acme', $status)->getMessage())
        ->and($reads)->toHaveCount(0);
})->with([401, 500]);

it('reports a body that cannot be read without the text of the error', function (): void {
    $reads = new ArrayObject;
    answeredWith(new Response(200, [], unreadableBody($reads)));

    $failure = refusedWithin(boundedTransport('https://mcp.test/mcp', 1_000))[0];

    expect($failure?->getMessage())->toBe(TransportFailure::exchange('acme')->getMessage())
        ->and($failure?->serverName())->toBe('acme')
        ->and($failure?->getPrevious())->toBeNull()
        ->and((string) $failure)->not->toContain('BODY-')
        ->and($reads)->toHaveCount(1);
});

it('reports the limit for an answer the application made itself', function (): void {
    answeredWith(new Response(200, [], str_repeat('x', 1_001)));

    expect(refusedWithin(boundedTransport('https://mcp.test/mcp', 1_000))[0]?->getMessage())
        ->toBe(TransportFailure::oversized('acme', 1_001, 1_000)->getMessage());
});

it('gives every redirect and every attempt an empty stream of its own', function (bool $twice, array $paths): void {
    $seen = $streams = $before = [];
    if ($twice) {
        app(Factory::class)->globalMiddleware(static fn (callable $next): Closure => static fn (mixed $request, array $options): mixed => $next($request, $options)
            ->then(static fn (): mixed => $next($request, $options)));
    }
    Http::fake(function (mixed $request, array $options) use (&$seen, &$streams, &$before): mixed {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $seen[] = $path;
        // Held here, so that no number is given out twice.
        $streams[] = $options['sink'];
        $before[] = stream_get_contents($options['sink'], offset: 0);

        return match ($path) {
            '/mcp' => Http::response('moved', 307, ['Location' => 'https://mcp.test/two']),
            '/two' => Http::response('moved', 307, ['Location' => 'https://mcp.test/landed']),
            default => Http::response('{"answer":true}'),
        };
    });

    expect(boundedTransport('https://mcp.test/mcp', 1_000)->send('{}'))->toBe('{"answer":true}')
        ->and($seen)->toBe($paths)
        ->and(array_unique($before))->toBe([''])
        ->and(array_unique(array_map(get_resource_id(...), $streams)))->toHaveCount(count($paths));
})->with([
    'two redirects' => [false, ['/mcp', '/two', '/landed']],
    'two redirects, every request sent twice' => [true, ['/mcp', '/mcp', '/two', '/two', '/landed', '/landed']],
]);

it('takes a response of exactly the limit and refuses one byte more', function (): void {
    Http::fake(['https://mcp.test/exact' => Http::response(str_repeat('x', 1_000)), 'https://mcp.test/over' => Http::response(str_repeat('x', 1_001))]);

    expect(boundedTransport('https://mcp.test/exact', 1_000)->send('{}'))->toBe(str_repeat('x', 1_000))
        ->and(refusedWithin(boundedTransport('https://mcp.test/over', 1_000))[0])->toBeInstanceOf(TransportFailure::class);
});

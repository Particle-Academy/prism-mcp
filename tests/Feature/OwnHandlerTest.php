<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;

require_once dirname(__DIR__).'/Support/RedirectLoopback.php';

/*
 * An application can give Laravel's HTTP client a handler of its own, which
 * replaces everything the client would put around a request. Guzzle 8 refuses
 * that setting, and nothing is sent.
 */

beforeEach(function (): void {
    $this->server = RedirectLoopback::start('127.0.0.1');
});

afterEach(function (): void {
    $this->server->stop($this->status()->isFailure() || $this->status()->isError());
});

function handledTransport(RedirectLoopback $server, callable $handler, int $limit = 1_000): HttpTransport
{
    app(Factory::class)->globalOptions(['handler' => $handler]);

    return (new HttpTransport(app(Factory::class), $server->origin().'/mcp', 'acme'))->withTimeout(20)->withMaxResponseBytes($limit);
}

/** On Guzzle 8: whether the call failed as it should, with nothing sent. On Guzzle 7: null. */
function refusedByGuzzle(HttpTransport $transport, RedirectLoopback $server): ?bool
{
    if (version_compare((string) InstalledVersions::getVersion('guzzlehttp/guzzle'), '8.0', '<')) {
        return null;
    }

    try {
        $transport->send('{}');
    } catch (TransportFailure $e) {
        return $e->getMessage() === TransportFailure::exchange('acme')->getMessage() && $server->requests() === [];
    }

    return false;
}

/** Sends every request twice; the second answer is what the server says after `$between`. */
function sendsTwice(callable $next, Closure $between, ArrayObject $kept): Closure
{
    return static function (mixed $request, array $options) use ($next, $between, $kept): mixed {
        $first = $next($request, $options)->wait();
        $kept->append($first);
        $between();
        $request->getBody()->rewind();

        return $next($request, $options);
    };
}

/** PHP streams instead of curl, counting the requests that reach them. */
function countedStreams(ArrayObject $used): Closure
{
    $streams = new StreamHandler;

    return static function (mixed $request, array $options) use ($streams, $used): mixed {
        $used->append(true);

        return $streams($request, $options);
    };
}

/** Counts its requests from the moment the stack was put together. */
function countingStack(ArrayObject $counted): HandlerStack
{
    $stack = HandlerStack::create();
    $stack->push(static function (callable $next) use ($counted): Closure {
        $count = 0;

        return static function (mixed $request, array $options) use ($next, $counted, &$count): mixed {
            $counted->append(++$count);

            return $next($request, $options);
        };
    });

    return $stack;
}

/**
 * The handler at the bottom of a stack and every middleware on it, with its name.
 *
 * @return array{mixed, mixed}|null null for a handler that is not a stack
 */
function stackParts(callable $handler): ?array
{
    return $handler instanceof HandlerStack
        ? array_map(static fn (string $part): mixed => (new ReflectionProperty(HandlerStack::class, $part))->getValue($handler), ['handler', 'stack'])
        : null;
}

it('reads the answer after a redirect and leaves the handler as it was', function (Closure $make, array $counts): void {
    $counted = new ArrayObject;
    $handler = $make($counted);
    $parts = stackParts($handler);
    $transport = handledTransport($this->server, $handler);

    if (($refused = refusedByGuzzle($transport, $this->server)) !== null) {
        expect($refused)->toBeTrue()
            ->and(stackParts($handler))->toBe($parts);

        return;
    }

    $this->server->answer([['match' => '/mcp', 'status' => 307, 'location' => '/landed', 'body' => 'moved']], '{"answer":true}');
    $other = new Client(['handler' => $handler]);

    expect($transport->send('{}'))->toBe('{"answer":true}')
        ->and((string) $other->get($this->server->origin().'/other')->getBody())->toBe('{"answer":true}')
        ->and($transport->send('{}'))->toBe('{"answer":true}')
        ->and($this->server->requests())->toHaveCount(5);

    // Outside this package nothing is limited or kept.
    $this->server->answer(body: str_repeat('x', 5_000));
    expect((string) $other->get($this->server->origin().'/other')->getBody())->toBe(str_repeat('x', 5_000))
        ->and(stackParts($handler))->toBe($parts)
        ->and($counted->getArrayCopy())->toBe($counts);
})->with([
    'a closure' => [static function (): Closure {
        $stack = HandlerStack::create();

        return static fn (mixed $request, array $options): mixed => $stack($request, $options);
    }, []],
    'a handler stack' => [static fn (): HandlerStack => HandlerStack::create(), []],
    'a handler stack that counts its requests' => [countingStack(...), [1, 2, 3, 4, 5, 6]],
    'a handler stack on PHP streams instead of curl' => [static fn (): HandlerStack => HandlerStack::create(new StreamHandler), []],
]);

it('reads the second answer alone when the handler sends a request again', function (bool $closure, bool $keep, string $second): void {
    $server = $this->server;
    $kept = new ArrayObject;
    $between = static function () use ($server, $second, $kept, $keep): void {
        $server->answer(body: $second);
        if (! $keep) {
            $kept->exchangeArray([]);
        }
    };
    $stack = HandlerStack::create();
    if (! $closure) {
        $stack->push(static fn (callable $next): Closure => sendsTwice($next, $between, $kept));
    }
    $transport = handledTransport($server, $closure ? sendsTwice($stack, $between, $kept) : $stack);

    if (($refused = refusedByGuzzle($transport, $server)) !== null) {
        expect($refused)->toBeTrue();

        return;
    }

    $server->answer(body: '{"answer":"the first and longer one"}');

    expect($transport->send('{}'))->toBe($second)
        ->and($server->requests())->toHaveCount(2)
        ->and($keep ? (string) $kept[0]->getBody() : '')->toBe($keep ? '{"answer":"the first and longer one"}' : '');
})->with(['in a closure' => [true], 'in a handler stack' => [false]])
    ->with(['the first response kept' => [true], 'the first response freed' => [false]])
    ->with(['a shorter answer' => ['{"answer":true}'], 'an empty answer' => ['']]);

it('counts every attempt of the handler against the one limit', function (): void {
    $server = $this->server;
    $transport = static function (int $limit) use ($server): HttpTransport {
        $server->answer(body: '{"answer":"the first"}');
        $stack = HandlerStack::create();
        $stack->push(static fn (callable $next): Closure => sendsTwice($next, static fn () => $server->answer(body: '{"answer":"second"}'), new ArrayObject));

        return handledTransport($server, $stack, $limit);
    };

    if (($refused = refusedByGuzzle($transport(40), $server)) !== null) {
        expect($refused)->toBeTrue();

        return;
    }

    // 22 bytes and 19.
    expect($transport(41)->send('{}'))->toBe('{"answer":"second"}')
        ->and(fn () => $transport(40)->send('{}'))->toThrow(TransportFailure::class, 'transport limit')
        ->and($server->requests())->toHaveCount(4);
});

it('reads the second answer alone and counts both on PHP streams', function (): void {
    $server = $this->server;
    $used = new ArrayObject;
    $transport = static function (int $limit) use ($server, $used): HttpTransport {
        $server->answer(body: '{"answer":"the first"}');
        $stack = HandlerStack::create(countedStreams($used));
        $stack->push(static fn (callable $next): Closure => sendsTwice($next, static fn () => $server->answer(body: '{"answer":"second"}'), new ArrayObject));

        return handledTransport($server, $stack, $limit);
    };

    if (($refused = refusedByGuzzle($transport(40), $server)) !== null) {
        expect($refused)->toBeTrue();

        return;
    }

    // 22 bytes and 19.
    expect($transport(41)->send('{}'))->toBe('{"answer":"second"}')
        ->and(fn () => $transport(40)->send('{}'))->toThrow(TransportFailure::class, 'transport limit')
        ->and($server->requests())->toHaveCount(4)
        ->and($used)->toHaveCount(4);
});

it('stops at the limit on PHP streams', function (): void {
    $used = new ArrayObject;
    $transport = handledTransport($this->server, HandlerStack::create(countedStreams($used)), 1_000_000);

    if (($refused = refusedByGuzzle($transport, $this->server)) !== null) {
        expect($refused)->toBeTrue();

        return;
    }

    $this->server->answerRepeated(48, false);
    $message = '';

    try {
        $transport->send('{}');
    } catch (TransportFailure $e) {
        $message = $e->getMessage();
    }

    // The number is what was read before the transfer was ended.
    expect(preg_match('/at least ([0-9,]+) bytes, over the 1,000,000-byte transport limit/', $message, $read))->toBe(1)
        ->and((int) str_replace(',', '', $read[1]))->toBeLessThan(1_100_000)
        ->and($used)->toHaveCount(1);
});

it('counts the answer of a mock handler once', function (): void {
    $transport = fn (int $bytes): HttpTransport => handledTransport($this->server, HandlerStack::create(new MockHandler([new Response(200, [], str_repeat('x', $bytes))])));

    if (($refused = refusedByGuzzle($transport(1_000), $this->server)) !== null) {
        expect($refused)->toBeTrue();

        return;
    }

    expect($transport(1_000)->send('{}'))->toBe(str_repeat('x', 1_000))
        ->and(fn () => $transport(1_001)->send('{}'))->toThrow(TransportFailure::class, 'transport limit');
});

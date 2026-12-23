<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\ServerNotConfigured;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Facades\PrismMcp;

/*
 * The most a server can send in one call is the application's to set. A value
 * that is not a whole number of 1 or more is refused: the limit can be changed, not
 * switched off.
 */

const UNUSABLE_LIMITS = [
    'zero' => [0],
    'a negative number' => [-1],
    'null' => [null],
    'true' => [true],
    'a number as text' => ['8'],
    'a fraction' => [1.5],
    'an empty text' => [''],
];

/** Every answer is this many spaces and then the JSON. */
function paddedMcpServer(int $spaces): void
{
    Http::fake(['https://mcp.test/mcp' => function ($request) use ($spaces) {
        $sent = json_decode($request->body(), true);

        return Http::response(str_repeat(' ', $spaces).json_encode([
            'jsonrpc' => '2.0',
            'id' => $sent['id'],
            'result' => $sent['method'] === 'tools/list' ? ['tools' => [toolPayload('search')]] : discoverResult(),
        ]), 200, ['Content-Type' => 'application/json']);
    }]);
}

function limitedServer(mixed ...$settings): void
{
    config()->set('prism-mcp.servers.acme', ['url' => 'https://mcp.test/mcp', 'trust' => ['tools' => ['search']], ...$settings]);
}

it('refuses a configured limit that cannot work, before any request', function (mixed $limit): void {
    paddedMcpServer(0);
    limitedServer(max_response_bytes: $limit);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(ServerNotConfigured::class, 'max_response_bytes');

    Http::assertNothingSent();
})->with(UNUSABLE_LIMITS);

it('refuses such a limit on a connection, before any request', function (mixed $limit): void {
    paddedMcpServer(0);
    limitedServer();

    expect(fn () => PrismMcp::server('acme')->withMaxResponseBytes($limit)->tools())->toThrow(ServerNotConfigured::class, 'max_response_bytes');

    Http::assertNothingSent();
})->with(UNUSABLE_LIMITS);

it('refuses such a limit in the defaults of the package, before any request', function (): void {
    paddedMcpServer(0);
    limitedServer();
    config()->set('prism-mcp.defaults.max_response_bytes', 0);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(ServerNotConfigured::class, 'max_response_bytes');

    Http::assertNothingSent();
});

it('ships the limit of 8 MB in its config file', function (): void {
    expect(config('prism-mcp.defaults.max_response_bytes'))->toBe(8_388_608);
});

it('stops at the limit the application set', function (string $where): void {
    paddedMcpServer(1_000);
    limitedServer(...($where === 'the server' ? ['max_response_bytes' => 1_000] : []));

    if ($where === 'the defaults') {
        config()->set('prism-mcp.defaults.max_response_bytes', 1_000);
    }

    $connection = PrismMcp::server('acme');

    if ($where === 'the connection') {
        $connection->withMaxResponseBytes(1_000);
    }

    expect(fn () => $connection->tools())->toThrow(TransportFailure::class, 'over the 1,000-byte transport limit');
})->with(['the server', 'the defaults', 'the connection']);

it('reads an answer over 8 MB when the limit is higher', function (): void {
    paddedMcpServer(8_400_000);
    limitedServer(max_response_bytes: 9_000_000);

    expect(PrismMcp::server('acme')->tools())->toHaveCount(1);
});

it('stops at 8 MB when nothing is set', function (string $where): void {
    paddedMcpServer(8_400_000);
    limitedServer();

    // As in an application that published the file before the key was there.
    if ($where === 'not in the defaults either') {
        $defaults = config('prism-mcp.defaults');
        unset($defaults['max_response_bytes']);
        config()->set('prism-mcp.defaults', $defaults);
    }

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(TransportFailure::class, 'over the 8,388,608-byte transport limit');
})->with(['not on the server', 'not in the defaults either']);

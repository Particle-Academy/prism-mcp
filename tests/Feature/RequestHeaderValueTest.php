<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Mcp\Client\PendingConnection;
use Prism\Mcp\Exceptions\InvalidRequestHeader;
use Prism\Mcp\Exceptions\McpException;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Facades\PrismMcp;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * A credential as its request header carries it: its ends are cut, and what a
 * header cannot carry is refused before a request is sent. The exception names
 * the header, and neither it nor anything it holds repeats the value.
 *
 * These cases send over a real loopback connection. Assertions read only what
 * the server received and the exception an app gets.
 */

const MCP_HEADER_VALUE = 'dummy-value';

beforeEach(function (): void {
    $this->server = RedirectLoopback::start('127.0.0.1');
});

afterEach(function (): void {
    $this->server->stop($this->status()->isFailure() || $this->status()->isError());
});

/** Where an app can put a credential: how it is set, the header it goes in, and the text before it. */
dataset('settings', [
    'withToken' => ['token', 'Authorization', 'Bearer '],
    'withHeaders' => ['headers', 'X-Api-Key', ''],
    'configuration' => ['config', 'X-Api-Key', ''],
]);

function mcpConnectionWith(string $url, string $setting, string $value): PendingConnection
{
    config()->set('prism-mcp.servers.acme', [
        'transport' => 'http',
        'url' => $url,
        'headers' => $setting === 'config' ? ['X-Api-Key' => $value] : [],
        'trust' => ['tools' => '*'],
        'timeout' => 5,
    ]);

    $connection = PrismMcp::server('acme')->withoutCache();

    return match ($setting) {
        'token' => $connection->withToken($value),
        'headers' => $connection->withHeaders(['X-Api-Key' => $value]),
        default => $connection,
    };
}

/** The exception an app gets: the server's answer is never a tool list, so there always is one. */
function mcpFailureOf(PendingConnection $connection): McpException
{
    try {
        $connection->tools();
    } catch (McpException $e) {
        return $e;
    }

    throw new RuntimeException('The call did not fail.');
}

/** Everything a logger or error tracker can read from an exception this package raised. */
function mcpShownBy(Throwable $e): string
{
    $arguments = [];
    foreach ($e->getTrace() as $frame) {
        if (str_starts_with($frame['class'] ?? '', 'Prism\\Mcp\\')) {
            $arguments[] = $frame['args'] ?? [];
        }
    }

    return $e->getMessage()."\n".print_r($arguments, true);
}

it('refuses a value a header cannot carry before it sends a request', function (string $setting, string $header, string $before, string $value): void {
    $failure = mcpFailureOf(mcpConnectionWith($this->server->origin().'/mcp', $setting, $value));

    expect($this->server->requests())->toBe([])
        ->and($failure->code())->toBe('invalid_request_header')
        ->and($failure)->toBeInstanceOf(TransportFailure::class)
        ->and($failure->getMessage())->toBe("A configured header of the MCP server contains a character that can't be sent in a request header. The request was not sent.")
        ->and($failure->serverName())->toBe('acme')
        ->and($failure->headerName())->toBe($header)
        ->and($failure->getPrevious())->toBeNull()
        ->and(mcpShownBy($failure))->not->toContain(MCP_HEADER_VALUE);

    // The same server and setting, with a value a header can carry.
    expect(mcpFailureOf(mcpConnectionWith($this->server->origin().'/mcp', $setting, MCP_HEADER_VALUE))->code())->not->toBe('invalid_request_header')
        ->and($this->server->requests())->toHaveCount(1)
        ->and($this->server->requests()[0]['headers'][$header] ?? null)->toBe($before.MCP_HEADER_VALUE);
})->with('settings')->with([
    'line feed inside' => [MCP_HEADER_VALUE."\n".MCP_HEADER_VALUE],
    'carriage return inside' => [MCP_HEADER_VALUE."\r".MCP_HEADER_VALUE],
    'folded' => [MCP_HEADER_VALUE."\r\n ".MCP_HEADER_VALUE],
    'null' => [MCP_HEADER_VALUE."\0"],
    'control after the end was cut' => [MCP_HEADER_VALUE."\x1F \r\n"],
    'vertical tab at the end' => [MCP_HEADER_VALUE."\x0B"],
    'delete' => [MCP_HEADER_VALUE."\x7F"],
]);

it('cuts white space at the ends of a value', function (string $setting, string $header, string $before, string $value): void {
    mcpFailureOf(mcpConnectionWith($this->server->origin().'/mcp', $setting, $value));

    expect($this->server->requests())->toHaveCount(1)
        ->and($this->server->requests()[0]['headers'][$header] ?? null)->toBe($before.MCP_HEADER_VALUE);
})->with('settings')->with([
    'line feed' => [MCP_HEADER_VALUE."\n"],
    'carriage return and line feed' => [MCP_HEADER_VALUE."\r\n"],
    'at both ends' => [" \t".MCP_HEADER_VALUE." \t\r\n"],
    'line feed at the start' => ["\n".MCP_HEADER_VALUE],
]);

it('sends what a header can carry as it is', function (string $setting, string $header, string $before): void {
    $value = "!a b\tc~";

    mcpFailureOf(mcpConnectionWith($this->server->origin().'/mcp', $setting, $value));

    expect($this->server->requests())->toHaveCount(1)
        ->and($this->server->requests()[0]['headers'][$header] ?? null)->toBe($before.$value);
})->with('settings');

it('refuses a token with a character outside ASCII, and still sends another header with one', function (): void {
    $value = MCP_HEADER_VALUE."\u{00E9}";
    $url = $this->server->origin().'/mcp';

    $failure = mcpFailureOf(mcpConnectionWith($url, 'token', $value));

    expect($this->server->requests())->toBe([])
        ->and($failure->code())->toBe('invalid_request_header')
        ->and(mcpShownBy($failure))->not->toContain(MCP_HEADER_VALUE);

    mcpFailureOf(mcpConnectionWith($url, 'headers', $value));

    expect($this->server->requests())->toHaveCount(1)
        ->and($this->server->requests()[0]['headers']['X-Api-Key'] ?? null)->toBe($value);
});

it('checks every request, and an Authorization header the app sets after its token as the app set it', function (): void {
    $url = $this->server->origin().'/mcp';
    $refused = mcpConnectionWith($url, 'token', MCP_HEADER_VALUE."\n".MCP_HEADER_VALUE);

    expect(mcpFailureOf($refused)->code())->toBe('invalid_request_header')
        ->and(mcpFailureOf($refused)->code())->toBe('invalid_request_header')
        ->and($this->server->requests())->toBe([]);

    $own = 'Custom '.MCP_HEADER_VALUE."\u{00E9}";
    mcpFailureOf($refused->withHeaders(['Authorization' => $own]));

    expect($this->server->requests())->toHaveCount(1)
        ->and($this->server->requests()[0]['headers']['Authorization'] ?? null)->toBe($own);
});

it('does not repeat a header name a request cannot carry', function (): void {
    $failure = mcpFailureOf(mcpConnectionWith($this->server->origin().'/mcp', 'headers', MCP_HEADER_VALUE)
        ->withHeaders(["X-Bad\n".MCP_HEADER_VALUE => "a\nb"]));

    expect($this->server->requests())->toBe([])
        ->and($failure)->toBeInstanceOf(TransportFailure::class)
        ->and(mcpShownBy($failure))->not->toContain(MCP_HEADER_VALUE);
});

it('keeps the server and the header out of the message and gives them to the application', function (): void {
    Http::fake();
    config()->set('prism-mcp.servers.server-mark', [
        'transport' => 'http',
        'url' => 'https://mcp.test/mcp',
        'headers' => ['X-Header-Mark' => "a\0b"],
        'trust' => ['tools' => '*'],
    ]);

    $failure = null;
    try {
        PrismMcp::server('server-mark')->tools();
    } catch (InvalidRequestHeader $e) {
        $failure = $e;
    }

    expect($failure)->not->toBeNull()
        ->and($failure->getMessage())->not->toContain('server-mark')
        ->and($failure->getMessage())->not->toContain('X-Header-Mark')
        ->and($failure->serverName())->toBe('server-mark')
        ->and($failure->headerName())->toBe('X-Header-Mark');
    Http::assertNothingSent();
});

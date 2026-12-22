<?php

declare(strict_types=1);

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\McpException;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Facades\PrismMcp;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * What an exception, a cache key and a label say about the URL and the headers
 * a connection was configured with. Everything an error tracker can read is
 * searched, the arguments of every frame included.
 */

const MCP_EXPOSED_PASSWORD = 'fake-exposed-password';
const MCP_EXPOSED_QUERY = 'fake-exposed-query';
const MCP_EXPOSED_TOKEN = 'fake-exposed-token';

/** Message, trace arguments and private state of an exception and all it chains. */
function mcpEverythingIn(Throwable $e): string
{
    $seen = [];
    $text = '';
    $read = function (mixed $value, int $depth) use (&$read, &$seen, &$text): void {
        if (is_string($value)) {
            $text .= $value."\n";
        } elseif (is_array($value) && $depth < 8) {
            foreach ($value as $key => $item) {
                $text .= $key."\n";
                $read($item, $depth + 1);
            }
        }
    };

    for ($link = $e; $link !== null; $link = $link->getPrevious()) {
        $text .= $link->getMessage()."\n".$link."\n";
        foreach ($link->getTrace() as $frame) {
            // This file's own frames hold the values because the test put them there.
            if (str_contains($frame['file'] ?? '', 'ConnectionBoundariesTest')) {
                continue;
            }
            $read($frame['args'] ?? [], 0);
        }
    }

    return $text;
}

/**
 * Asks for the tools from a frame of this file that holds the token inside an array argument, which
 * the trace text prints only as "Array", so only the search of frame arguments can reach it.
 */
function mcpToolsWithOptions(string $url, array $options): array
{
    return PrismMcp::client($url)->trustingEveryTool()->withoutCache()->withToken($options['token'])->tools();
}

function mcpCatch(Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('The call did not fail.');
}

beforeEach(function (): void {
    $this->server = RedirectLoopback::start('127.0.0.1');
    $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    $this->maxLength = ini_set('zend.exception_string_param_max_len', '200');
});

afterEach(function (): void {
    $this->server->stop($this->status()->isFailure() || $this->status()->isError());
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
    ini_set('zend.exception_string_param_max_len', (string) $this->maxLength);
});

it('holds neither the URL nor the token in a refused redirect', function (int $status): void {
    $this->server->answer([['match' => '/mcp', 'status' => $status, 'location' => 'http://127.0.0.2:9/landed']]);
    $url = 'http://u:'.MCP_EXPOSED_PASSWORD."@127.0.0.1:{$this->server->port}/mcp?k=".MCP_EXPOSED_QUERY;

    $failure = mcpCatch(fn () => PrismMcp::client($url, ['name' => 'acme'])->trustingEveryTool()->withoutCache()
        ->withToken(MCP_EXPOSED_TOKEN)->tools());

    expect($failure)->toBeInstanceOf(TransportFailure::class, $failure::class.': '.$failure->getMessage())
        ->and($this->server->requests())->toHaveCount(1, $failure::class.': '.$failure->getMessage())
        ->and($failure->getMessage())->toContain('redirect to a different origin')
        ->and($failure->getPrevious())->toBeNull();

    $text = mcpEverythingIn($failure);
    expect($text)->not->toContain(MCP_EXPOSED_PASSWORD)
        ->and($text)->not->toContain(MCP_EXPOSED_QUERY)
        ->and($text)->not->toContain(MCP_EXPOSED_TOKEN)
        // The search does read arguments: this one is the request's own.
        ->and($text)->toContain('"jsonrpc"');
})->with([302, 307]);

it('holds neither the URL nor the token when the HTTP client is set to throw on an error status', function (): void {
    Http::globalOptions(['http_errors' => true]);
    $this->server->answer([['match' => '/mcp', 'status' => 500, 'location' => '']]);
    $url = "http://127.0.0.1:{$this->server->port}/mcp?k=".MCP_EXPOSED_QUERY;

    $failure = mcpCatch(fn () => PrismMcp::client($url)->trustingEveryTool()->withoutCache()->withToken(MCP_EXPOSED_TOKEN)->tools());

    expect($this->server->requests())->toHaveCount(1)
        ->and($failure)->toBeInstanceOf(TransportFailure::class)
        ->and($failure->getMessage())->toBe('The MCP server answered HTTP 500.');

    $text = mcpEverythingIn($failure);
    expect($text)->not->toContain(MCP_EXPOSED_QUERY)
        ->and($text)->not->toContain(MCP_EXPOSED_TOKEN)
        // The setting was in force: the client on its own throws for this answer.
        ->and(fn () => Http::post($this->server->origin().'/mcp'))->toThrow(RequestException::class);
});

it('searches every frame but the ones of this file, which hold what the test passed in', function (): void {
    $this->server->answer([['match' => '/mcp', 'status' => 302, 'location' => 'http://127.0.0.2:9/landed']]);

    $failure = mcpCatch(fn () => mcpToolsWithOptions("http://127.0.0.1:{$this->server->port}/mcp", ['token' => MCP_EXPOSED_TOKEN]));
    $own = array_filter(
        $failure->getTrace(),
        fn (array $frame): bool => ($frame['file'] ?? '') === __FILE__ && in_array(['token' => MCP_EXPOSED_TOKEN], $frame['args'] ?? [], true),
    );

    expect($failure)->toBeInstanceOf(TransportFailure::class)
        ->and($own)->not->toBeEmpty()
        ->and(mcpEverythingIn($failure))->not->toContain(MCP_EXPOSED_TOKEN);
});

it('does not name a connection after a URL it cannot read a host from', function (string $url): void {
    $url = strtr($url, ['{PW}' => MCP_EXPOSED_PASSWORD, '{Q}' => MCP_EXPOSED_QUERY]);
    $keys = [];
    Event::listen('Illuminate\Cache\Events\*', function (string $name, array $events) use (&$keys): void {
        $keys[] = $events[0]->key ?? '';
    });

    $failure = mcpCatch(fn () => PrismMcp::client($url)->withTimeout(2)->trustingEveryTool()->tools());

    expect($failure)->toBeInstanceOf(McpException::class)
        ->and($keys)->not->toBe([]);

    foreach ([$failure->getMessage(), implode("\n", $keys)] as $text) {
        expect($text)->not->toContain(MCP_EXPOSED_PASSWORD)
            ->and($text)->not->toContain(MCP_EXPOSED_QUERY);
    }
})->with([
    'slash in the password' => ['http://u:{PW}/x@127.0.0.1/mcp?k={Q}'],
    'port out of range' => ['http://u:{PW}@127.0.0.1:99999/mcp?k={Q}'],
    'no scheme' => ['127.0.0.1/mcp?k={Q}'],
]);

it('still names a connection after its host', function (): void {
    $failure = mcpCatch(fn () => PrismMcp::client($this->server->origin().'/mcp')->trustingEveryTool()->withoutCache()->tools());

    expect($failure->serverName())->toBe('127.0.0.1');
});

it('keeps two connections it cannot name apart in the cache', function (): void {
    expect(PrismMcp::client('127.0.0.1/a')->config()->toolCacheKey())
        ->not->toBe(PrismMcp::client('127.0.0.1/b')->config()->toolCacheKey());
});

it('never serves one credential the tools of another', function (string $header, string $first, string $second): void {
    $lists = 0;
    Http::fake(function ($request) use ($header, $first, &$lists) {
        $payload = json_decode($request->body(), true);
        $lists += $payload['method'] === 'tools/list' ? 1 : 0;
        $tool = $request->header($header)[0] === $first ? 'first_tool' : 'second_tool';

        return Http::response(['jsonrpc' => '2.0', 'id' => $payload['id'], 'result' => $payload['method'] === 'tools/list'
            ? ['tools' => [toolPayload($tool)], 'ttlMs' => 60000]
            : discoverResult()]);
    });

    $names = fn (string $value): array => array_map(
        static fn ($tool): string => $tool->name(),
        PrismMcp::client('https://mcp.test/mcp')->withHeaders([$header => $value])->trustingEveryTool()->tools(),
    );

    expect($names($first)[0])->toContain('first_tool')
        ->and($names($second)[0])->toContain('second_tool')
        // Served from the cache the second time, so the first answer was kept.
        ->and($names($first)[0])->toContain('first_tool')
        ->and($lists)->toBe(2);

    $key = PrismMcp::client('https://mcp.test/mcp')->withHeaders([$header => $first])->config()->toolCacheKey();
    expect($key)->not->toContain($first)
        ->and(preg_match('/^[\x21-\x7E]+$/D', $key))->toBe(1);
})->with([
    'X-Api-Key, one byte outside UTF-8' => ['X-Api-Key', "a\xE9", "b\xE9"],
    'Authorization, one byte outside UTF-8' => ['Authorization', "Custom a\xE9", "Custom b\xE9"],
    'Cookie, one byte outside UTF-8' => ['Cookie', "s=a\xE9", "s=b\xE9"],
    'only the byte outside UTF-8 differs' => ['X-Api-Key', "a\xE9", "a\xE8"],
    'a header with a name of its own' => ['X-Tenant-Secret', 'fake-first', 'fake-second'],
    'both are UTF-8' => ['X-Api-Key', 'fake-first', 'fake-second'],
]);

it('tells two connections apart when a header name is given twice in different case', function (): void {
    $key = fn (string $first): string => PrismMcp::client('https://mcp.test/mcp')
        ->withHeaders(['authorization' => $first, 'Authorization' => 'same'])->config()->toolCacheKey();

    expect($key('fake-first'))->not->toBe($key('fake-second'))
        ->and($key('fake-first'))->toBe($key('fake-first'));
});

it('still uses the cache when a changing header is added by the HTTP client', function (): void {
    $sent = [];
    Http::globalRequestMiddleware(fn ($request) => $request->withHeader('X-Request-Id', bin2hex(random_bytes(8))));
    Http::fake(function ($request) use (&$sent) {
        $payload = json_decode($request->body(), true);
        $sent[] = [$payload['method'], $request->header('X-Request-Id')[0] ?? null];

        return Http::response(['jsonrpc' => '2.0', 'id' => $payload['id'], 'result' => $payload['method'] === 'tools/list'
            ? ['tools' => [toolPayload('search')], 'ttlMs' => 60000]
            : discoverResult()]);
    });

    foreach ([1, 2] as $_) {
        expect(PrismMcp::client('https://mcp.test/mcp')->withToken('fake')->trustingEveryTool()->tools())->toHaveCount(1);
    }

    $lists = array_values(array_filter($sent, static fn (array $one): bool => $one[0] === 'tools/list'));
    expect($lists)->toHaveCount(1)
        ->and($lists[0][1])->toBeString();
});

it('does not name a connection after its URL when the name given is not a string', function (): void {
    $config = PrismMcp::client('https://mcp.test/mcp?k='.MCP_EXPOSED_QUERY, ['name' => 7])->config();

    expect($config->name)->not->toContain(MCP_EXPOSED_QUERY);
});

it('reports what the application throws while sending as a transport failure', function (string $where): void {
    $throw = fn () => throw new RuntimeException('from the application, '.MCP_EXPOSED_QUERY);
    if ($where === 'middleware') {
        Http::globalRequestMiddleware($throw);
    } else {
        Http::globalOptions(['allow_redirects' => ['max' => 5, 'on_redirect' => $throw]]);
        $this->server->answer([['match' => '/mcp', 'status' => 307, 'location' => '/landed']]);
    }

    $failure = mcpCatch(fn () => PrismMcp::client($this->server->origin().'/mcp')->trustingEveryTool()->withoutCache()->tools());

    expect($failure::class)->toBe(TransportFailure::class)
        ->and($failure->getMessage())->toBe('The MCP server could not be read: the HTTP exchange failed.')
        ->and($failure->getPrevious())->toBeNull()
        ->and($this->server->requests())->toHaveCount($where === 'middleware' ? 0 : 1);
})->with(['middleware', 'redirect hook']);

it('lets the exception for a request a test did not expect through', function (): void {
    Http::preventStrayRequests();

    expect(mcpCatch(fn () => PrismMcp::client('https://mcp.test/mcp')->trustingEveryTool()->withoutCache()->tools()))
        ->toBeInstanceOf(StrayRequestException::class);
});

it('still loads an application class that overrides a failure with the parameters of 0.3.0', function (): void {
    // In its own process: PHP ends the whole run when a declaration does not fit.
    $code = 'require $argv[1]; class Own extends Prism\Mcp\Exceptions\TransportFailure {'
        .'public static function unreachable(string $server, string $detail, ?Throwable $previous = null): Prism\Mcp\Exceptions\TransportFailure'
        .'{ return parent::unreachable(server: $server, detail: $detail, previous: $previous); } }'
        .'echo Own::unreachable("acme", $argv[2], new RuntimeException($argv[2]))->getMessage();';
    $process = proc_open(
        [PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2).'/vendor/autoload.php', MCP_EXPOSED_QUERY],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $output = stream_get_contents($pipes[1]);
    proc_close($process);

    expect($output)->toContain('The MCP server could not be reached')
        ->and($output)->not->toContain(MCP_EXPOSED_QUERY);
});

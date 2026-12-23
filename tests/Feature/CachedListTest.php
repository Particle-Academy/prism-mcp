<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Mcp\Client\Client;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Support\ToolDefinition;

require_once __DIR__.'/../Support/raw-mcp-server.php';

/*
 * A tool list read from the cache is the list the server sent: the same digests,
 * the same schemas. That has to hold with `cache.serializable_classes` set to
 * false too, where a cache gives back no objects.
 */

const LIST_CACHES = [
    'array store, setting not there' => ['array', null],
    'array store, no classes' => ['array', false],
    'file store, setting not there' => ['file', null],
    'file store, no classes' => ['file', false],
];

function useListCache(string $driver, ?bool $classes): void
{
    $cache = config('cache');
    unset($cache['serializable_classes']);
    $cache['default'] = 'lists';
    $cache['stores']['lists'] = $driver === 'array'
        ? ['driver' => 'array', 'serialize' => true]
        : ['driver' => 'file', 'path' => sys_get_temp_dir().'/mcp-lists-'.bin2hex(random_bytes(6))];

    if ($classes !== null) {
        $cache['serializable_classes'] = $classes;
    }

    config()->set('cache', $cache);
}

/** @param  string  $tools  the tools as the server writes them, one after the other */
function serverListing(string $tools): void
{
    rawMcpServer(['tools/list' => '"result":{"tools":['.$tools.'],"ttlMs":60000}']);
}

function newClient(): Client
{
    return PrismMcp::client('https://mcp.test/mcp')->client();
}

/** @return list<array{0: string, 1: string}> digest and schema of each tool, as text */
function described(Client $client): array
{
    return array_map(fn (ToolDefinition $tool): array => [
        $tool->digest(),
        json_encode($tool->inputSchema, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
    ], $client->definitions());
}

afterEach(function (): void {
    if (config('cache.stores.lists.driver') === 'file') {
        app('files')->deleteDirectory(config('cache.stores.lists.path'));
    }
});

it('gives a list from the cache the digests and schemas of a fresh one', function (string $driver, ?bool $classes): void {
    useListCache($driver, $classes);
    $corpus = json_decode((string) file_get_contents(__DIR__.'/../fixtures/mcp-tool-digest.json'))->cases;
    serverListing(implode(',', [
        ...array_map(fn (stdClass $case): string => json_encode($case->payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), $corpus),
        '{"name":"none"}',
        '{"name":"empty schema","inputSchema":{}}',
        '{"name":"no parameters","inputSchema":{"type":"object","properties":{},"required":[]}}',
        '{"name":"any value","inputSchema":{"type":"object","properties":{"a":{}}}}',
        '{"name":"defaults","inputSchema":{"type":"object","properties":{"a":{"default":{},"enum":[]}}}}',
        '{"name":"numbers","inputSchema":{"a":1.0,"b":1e20,"c":-0.0,"d":12345678901234567890,"e":0.1}}',
        '{"name":"keys","inputSchema":{"1":"a","0":"b","":"c"}}',
        '{"name":"list-like keys","inputSchema":{"0":"a","1":"b"}}',
        '{"name":"text","description":"\u00e9\u2028/\ud83d\ude00","inputSchema":{"title":"a\/b"}}',
    ]));

    $fresh = described(newClient());
    $sent = count(Http::recorded());

    expect(array_column(array_slice($fresh, 0, 13), 0))->toBe(array_map(fn (stdClass $case): string => $case->digest->php, $corpus))
        ->and($fresh)->toHaveCount(22)
        ->and(described(newClient()))->toBe($fresh)
        ->and(count(Http::recorded()))->toBe($sent);
})->with(LIST_CACHES);

it('offers a pinned tool without parameters from the cache', function (string $driver, ?bool $classes): void {
    useListCache($driver, $classes);
    serverListing('{"name":"ping","description":"d","inputSchema":{"type":"object","properties":{}}}');
    $tools = fn (): array => PrismMcp::client('https://mcp.test/mcp')->trusting(['ping'])
        // As prism-mcp-ts and prism-mcp-py give it too.
        ->pinning(['ping' => 'sha256:4ca9d00689c470e7669b94906875dd28'])->tools();

    expect($tools())->toHaveCount(1);
    $sent = count(Http::recorded());

    expect($tools())->toHaveCount(1)->and(count(Http::recorded()))->toBe($sent);
})->with(LIST_CACHES);

it('fetches the list again when the cache does not hold a whole one', function (mixed $entry): void {
    useListCache('array', null);
    serverListing('{"name":"search"}');
    cache()->put(newClient()->server()->toolCacheKey(), $entry, 60);
    $names = fn (): array => array_map(fn (ToolDefinition $tool): string => $tool->name, newClient()->definitions());

    expect($names())->toBe(['search']);
    $sent = count(Http::recorded());

    // It was fetched once, and the new entry is used.
    expect($sent)->toBe(2)->and($names())->toBe(['search'])->and(count(Http::recorded()))->toBe($sent);
})->with([
    'the array of an earlier release' => [[['name' => 'earlier', 'inputSchema' => []]]],
    'text that is cut off' => ['[{"name":"earlier"},{"na'],
    'an empty text' => [''],
    'null as text' => ['null'],
    'one tool instead of a list' => ['{"name":"earlier"}'],
    'a list of names' => ['["earlier"]'],
    'a list with one tool that has no name' => ['[{"name":"earlier"},{"title":"no name"}]'],
    'a list with one malformed schema' => ['[{"name":"earlier"},{"name":"a","inputSchema":"b"}]'],
]);

it('keeps no list that has no JSON form', function (): void {
    useListCache('array', null);
    serverListing('{"name":"search"},{"name":"odd","inputSchema":{"maximum":1e999}}');
    $tools = fn (): array => PrismMcp::client('https://mcp.test/mcp')->trusting(['search'])->tools();

    expect($tools())->toHaveCount(1)->and(cache()->has(newClient()->server()->toolCacheKey()))->toBeFalse()
        ->and($tools())->toHaveCount(1)->and(count(Http::recorded()))->toBe(4);
});

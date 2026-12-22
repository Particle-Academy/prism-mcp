<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\McpException;
use Prism\Mcp\Exceptions\ProtocolFailure;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Support\ToolDefinition;

require_once __DIR__.'/../Support/raw-mcp-server.php';

/*
 * A definition that has no JSON encoding has no digest, so no pin can hold for
 * it. PHP reads the JSON number 1e999 as INF, which it cannot write back.
 */

const EMPTY_TEXT_DIGEST = 'sha256:e3b0c44298fc1c149afbf4c8996fb924';

dataset('schemas without an encoding', [
    'a number too large' => ['"maxProperties":1e999'],
    'a number too small' => ['"maxProperties":-1e999'],
    'inside a list inside a map' => ['"$defs":{"a":{"b":[{"maximum":1e999}]}}'],
]);

it('gives no digest for a definition that cannot be encoded', function (string $extra): void {
    rawMcpServer(['tools/list' => rawToolList('Search.', $extra)]);
    configureServer(['tools' => ['search']]);

    $definition = PrismMcp::server('acme')->client()->definitions()[0];

    expect(fn () => $definition->digest())->toThrow(ProtocolFailure::class, 'no digest');
})->with('schemas without an encoding');

it('does not offer a pinned tool whose definition cannot be encoded', function (string $extra, string $pin): void {
    rawMcpServer(['tools/list' => rawToolList('Another description.', $extra)]);
    configureServer(['tools' => ['search'], 'pins' => ['search' => $pin]]);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(McpException::class);
})->with('schemas without an encoding')->with([
    'the digest of the empty text' => [EMPTY_TEXT_DIGEST],
    'the digest of an ordinary definition' => [fn () => ToolDefinition::from('acme', toolPayload('search'))->digest()],
]);

it('does not offer an unpinned tool whose definition cannot be encoded', function (string $extra, array|string $tools): void {
    rawMcpServer(['tools/list' => rawToolList('Search.', $extra)]);
    configureServer(['tools' => $tools]);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(ProtocolFailure::class, 'no digest');
})->with('schemas without an encoding')->with([
    'named' => [['search']],
    'every tool trusted' => ['*'],
]);

it('offers a trusted tool beside one that is not trusted and cannot be encoded', function (): void {
    rawMcpServer(['tools/list' => '"result":{"tools":['
        .'{"name":"broken","description":"x","inputSchema":{"maxProperties":1e999}},'
        .'{"name":"search","description":"Search.","inputSchema":{"type":"object"}}]}']);
    configureServer(['tools' => ['search']]);

    expect(PrismMcp::server('acme')->tools())->toHaveCount(1);
});

it('refuses the digest of the empty text as a pin, before any request', function (): void {
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload('search')]]]]);
    configureServer(['tools' => ['search'], 'pins' => ['search' => EMPTY_TEXT_DIGEST]]);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(McpException::class, 'pin for the tool [search]');

    Http::assertNothingSent();
});

it('still lists the other digests when one definition cannot be encoded', function (): void {
    rawMcpServer(['tools/list' => '"result":{"tools":['
        .'{"name":"broken","description":"x","inputSchema":{"maxProperties":1e999}},'
        .'{"name":"search","description":"Search.","inputSchema":{"type":"object"}}]}']);
    configureServer(['tools' => '*']);

    $code = Artisan::call('prism-mcp:pins', ['server' => 'acme']);
    $output = Artisan::output();

    expect($code)->toBe(0)
        ->and($output)->toContain("'search' => 'sha256:")
        ->and($output)->not->toContain("'broken' =>")
        ->and($output)->not->toContain(EMPTY_TEXT_DIGEST)
        ->and($output)->toContain('has no digest');
});

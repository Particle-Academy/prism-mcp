<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\ServerNotConfigured;
use Prism\Mcp\Exceptions\ToolDefinitionChanged;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Gates\DenyAll;

/*
 * A pin that is null, empty or not text, and a gate that is not a name, are
 * refused before any request. A pin applies only to a tool with exactly its name;
 * one for another name is not reported.
 */

beforeEach(function (): void {
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload('search'), toolPayload('123')]]]]);
});

it('refuses a pin that is not a digest, before any request', function (mixed $pins): void {
    configureServer(['tools' => ['search'], 'pins' => $pins]);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(ServerNotConfigured::class);

    Http::assertNothingSent();
})->with([
    'an unset environment value' => [['search' => null]],
    'an empty text' => [['search' => '']],
    'a boolean' => [['search' => true]],
    'one digest instead of a list' => ['sha256:0000000000000000000000000000000f'],
]);

it('keeps a pin for a tool whose name is a number', function (): void {
    configureServer(['tools' => ['123'], 'pins' => ['search' => 'sha256:0000000000000000000000000000000f']]);

    expect(fn () => PrismMcp::server('acme')->pinning(['123' => 'sha256:0000000000000000000000000000000f'])->tools())
        ->toThrow(ToolDefinitionChanged::class);
});

it('refuses a gate that is not a name', function (mixed $gate): void {
    config()->set('prism-mcp.servers.acme', ['url' => 'https://mcp.test/mcp', 'trust' => ['tools' => ['search']], 'gate' => $gate]);

    expect(fn () => PrismMcp::server('acme')->tools())->toThrow(ServerNotConfigured::class, 'gate');

    Http::assertNothingSent();
})->with([
    'a gate object' => [fn () => new DenyAll],
    'false' => [false],
    'a list' => [['deny']],
]);

it('still takes no pins and no gate as none', function (): void {
    configureServer(['tools' => ['search'], 'pins' => []]);
    config()->set('prism-mcp.servers.acme.gate', null);

    expect(PrismMcp::server('acme')->tools())->toHaveCount(1);
});

<?php

declare(strict_types=1);

use Prism\Mcp\Exceptions\ServerNotConfigured;
use Prism\Mcp\Facades\PrismMcp;

/*
 * A model addresses a tool by its offered name alone, so two tools are never
 * offered under one.
 */

/** @param  list<array{0: string, 1: list<string>}>  $servers  a server name and its tool names */
function serversOffering(array $servers): void
{
    $configured = [];

    foreach ($servers as $index => [$name, $tools]) {
        $url = "https://mcp{$index}.test/mcp";
        $configured[$name] = ['transport' => 'http', 'url' => $url, 'trust' => ['tools' => $tools]];
        fakeMcpServer([
            'server/discover' => [discoverResult()],
            'tools/list' => [['tools' => array_map(fn (string $tool): array => toolPayload($tool), $tools)]],
        ], $url);
    }

    config()->set('prism-mcp.servers', $configured);
}

it('refuses two tools that would be offered under one name', function (array $servers): void {
    serversOffering($servers);

    expect(fn () => PrismMcp::tools())->toThrow(ServerNotConfigured::class, 'same name');
})->with([
    'the separator inside a name' => [[['x', ['y__z']], ['x__y', ['z']]]],
    'server names that differ in a replaced character' => [[['acme.io', ['search']], ['acme_io', ['search']]]],
    'one server' => [[['acme', ['a.b', 'a_b']]]],
]);

it('offers tools of two servers whose names differ', function (): void {
    serversOffering([['alpha', ['search']], ['beta', ['search']]]);

    expect(array_map(fn ($tool): string => $tool->name(), PrismMcp::tools()))
        ->toBe(['mcp__alpha__search', 'mcp__beta__search']);
});

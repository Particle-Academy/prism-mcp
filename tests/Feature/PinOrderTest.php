<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Mcp\Client\PendingConnection;
use Prism\Mcp\Exceptions\ServerNotConfigured;
use Prism\Mcp\Exceptions\ToolDefinitionChanged;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Support\ToolDefinition;

/*
 * A pin holds whatever order the connection is built in. Saying anew which tools
 * are trusted does not say that a definition may change.
 */

const PIN_ORDERS = [
    'pinning, then the named tools',
    'pinning, then every tool',
    'the configuration, then the named tools',
    'the configuration, then every tool',
    'the named tools, then pinning',
    'every tool, then pinning',
];

/** A connection with these pins, built in this order. The configuration trusts another tool. */
function pinnedInOrder(string $order, mixed $pins): PendingConnection
{
    configureServer(['tools' => ['other'], 'pins' => $pins]);
    $url = 'https://mcp.test/mcp';

    return (match ($order) {
        'pinning, then the named tools' => PrismMcp::client($url)->pinning($pins)->trusting(['search']),
        'pinning, then every tool' => PrismMcp::client($url)->pinning($pins)->trustingEveryTool(),
        'the configuration, then the named tools' => PrismMcp::server('acme')->trusting(['search']),
        'the configuration, then every tool' => PrismMcp::server('acme')->trustingEveryTool(),
        'the named tools, then pinning' => PrismMcp::client($url)->trusting(['search'])->pinning($pins),
        'every tool, then pinning' => PrismMcp::client($url)->trustingEveryTool()->pinning($pins),
    })->withoutCache();
}

function serverWithDescription(string $description): void
{
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload('search', ['description' => $description])]]]]);
}

/** The digest of the tool as it was when it was read. */
function readDigest(): string
{
    return ToolDefinition::from('acme', toolPayload('search', ['description' => 'As it was read.']))->digest();
}

it('refuses a definition that changed after it was pinned', function (string $order): void {
    serverWithDescription('Written later.');

    expect(fn () => pinnedInOrder($order, ['search' => readDigest()])->tools())->toThrow(ToolDefinitionChanged::class);
})->with(PIN_ORDERS);

it('offers the pinned definition', function (string $order): void {
    serverWithDescription('As it was read.');

    expect(pinnedInOrder($order, ['search' => readDigest()])->tools())->toHaveCount(1);
})->with(PIN_ORDERS);

it('refuses a configured pin that cannot work when trust is declared after it, before any request', function (mixed $pins, string $order): void {
    serverWithDescription('As it was read.');

    expect(fn () => pinnedInOrder($order, $pins)->tools())->toThrow(ServerNotConfigured::class);

    Http::assertNothingSent();
})->with([
    'an unset environment value' => [['search' => null]],
    'an empty text' => [['search' => '']],
    'one digest instead of a list' => ['sha256:0000000000000000000000000000000f'],
])->with(['the configuration, then the named tools', 'the configuration, then every tool']);

it('leaves a tool without a pin alone', function (string $order): void {
    serverWithDescription('Written later.');

    expect(pinnedInOrder($order, ['other' => readDigest()])->tools())->toHaveCount(1);
})->with(PIN_ORDERS);

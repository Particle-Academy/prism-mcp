<?php

declare(strict_types=1);

use Prism\Mcp\Exceptions\MirroredParameterRefused;
use Prism\Mcp\Exceptions\UnsupportedProtocolVersion;
use Prism\Mcp\Facades\PrismMcp;

/*
 * An exception raised during discovery ends up in a log. What a server chose
 * stays on one line there and is bounded.
 */

function discoveryMessage(): string
{
    try {
        PrismMcp::server('acme')->tools();
    } catch (UnsupportedProtocolVersion|MirroredParameterRefused $e) {
        return $e->getMessage();
    }

    throw new RuntimeException('Discovery did not fail.');
}

it('keeps the versions a server names on one line and bounded', function (array $answer): void {
    fakeMcpServer(['server/discover' => [$answer]]);
    configureServer(['tools' => '*']);

    $message = discoveryMessage();

    expect($message)->toContain('speaks [501 values that are not protocol revisions].')
        ->and(preg_match('/[\x00-\x1F\x7F]/', $message))->toBe(0)
        ->and(strlen($message))->toBeLessThan(3_000);
})->with([
    'in the result' => [['supportedVersions' => ["2024-01-01\nlevel=INFO forged", ...array_fill(0, 500, str_repeat('v', 500))]]],
    'in the refusal' => [['error' => ['code' => -32022, 'message' => 'no', 'data' => ['supported' => ["2024-01-01\nlevel=INFO forged", ...array_fill(0, 500, str_repeat('v', 500))]]]]],
]);

it('keeps a property name a server chose on one line and bounded', function (): void {
    $property = "query\nlevel=INFO forged".str_repeat('p', 5_000);
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload('search', [
        'inputSchema' => ['type' => 'object', 'properties' => [$property => ['type' => 'string', 'x-mcp-header' => 'not a token']]],
    ])]]]]);
    configureServer(['tools' => ['search']]);

    $message = discoveryMessage();

    expect($message)->toContain('query level=INFO forged')
        ->and($message)->not->toContain("query\n")
        ->and(strlen($message))->toBeLessThan(3_000);
});

it('bounds a header name a server annotates twice', function (): void {
    $annotated = ['type' => 'string', 'x-mcp-header' => 'Region'.str_repeat('n', 5_000)];
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload('search', [
        'inputSchema' => ['type' => 'object', 'properties' => ['from' => $annotated, 'to' => $annotated]],
    ])]]]]);
    configureServer(['tools' => ['search']]);

    $message = discoveryMessage();

    // 'Region' and 114 more characters are the 120 that a name may have.
    expect($message)->toContain('the header name [Region'.str_repeat('n', 114).'…] is annotated more than once')
        ->and(strlen($message))->toBeLessThan(3_000);
});

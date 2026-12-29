<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\ArgumentsRefused;
use Prism\Mcp\Exceptions\McpException;
use Prism\Mcp\Exceptions\MirroredArgumentRefused;
use Prism\Mcp\Exceptions\MirroredParameterRefused;
use Prism\Mcp\Exceptions\ProtocolFailure;
use Prism\Mcp\Exceptions\ResultTooLarge;
use Prism\Mcp\Exceptions\ToolCallFailed;
use Prism\Mcp\Exceptions\ToolDenied;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Gates\DenyAll;
use Prism\Mcp\Tools\RemoteTool;
use Prism\Prism\ValueObjects\ToolError;

/*
 * Which failures of a call the model reads, and which go to the application.
 * These tests enter where the model's call enters.
 */

const TEXT_OF_PRISM = 'Tool execution error: the tool failed and gave no result. It may already have done part of its work. Trying again with the same input may not help.';

/** @param array<string, mixed> $answer what the server answers to the call */
function toolThatAnswers(array $answer): RemoteTool
{
    configureServer(['tools' => ['search']]);
    config()->set('prism-mcp.servers.acme.max_result_bytes', 100);
    fakeMcpServer([
        'server/discover' => [discoverResult()],
        'tools/list' => [['tools' => [toolPayload('search', ['inputSchema' => ['type' => 'object', 'properties' => [
            'query' => ['type' => 'string'],
            'region' => ['type' => 'string', 'x-mcp-header' => 'Region'],
        ]]])]]],
        'tools/call' => [$answer],
    ]);

    return PrismMcp::server('acme')->tools()[0];
}

function textOfFailure(RemoteTool $tool, mixed ...$arguments): string
{
    $answer = $tool->handle(...$arguments);

    expect($answer)->toBeInstanceOf(ToolError::class);

    return $answer->message;
}

function callsThatWereSent(): int
{
    return Http::recorded(fn ($request): bool => (json_decode($request->body(), true)['method'] ?? null) === 'tools/call')->count();
}

beforeEach(function (): void {
    Exceptions::fake();
});

it('answers the model with the text of a failure of the call', function (array $answer, string $class, array $words): void {
    $tool = toolThatAnswers($answer);

    expect(textOfFailure($tool, query: 'q'))->toContain(...$words)
        ->and(callsThatWereSent())->toBe(1)
        ->and(fn () => $tool->__invoke(query: 'q'))->toThrow($class);
    Exceptions::assertNothingReported();
})->with([
    'an error result' => [['content' => [['type' => 'text', 'text' => 'No <such> page.']], 'isError' => true], ToolCallFailed::class, ['The MCP tool reported an error: <untrusted-tool-output source="mcp:acme" tool="search"', 'No &lt;such&gt; page.']],
    'refused parameters' => [['error' => ['code' => -32602, 'message' => 'The <query> is empty.']], ArgumentsRefused::class, ['JSON-RPC error -32602: <untrusted-tool-output source="mcp:acme" tool="search"', 'The &lt;query&gt; is empty.']],
    'a result over the limit' => [['content' => [['type' => 'text', 'text' => str_repeat('x', 101)]], 'isError' => false], ResultTooLarge::class, ['over the 100-byte limit', 'The call has already run']],
]);

it('answers the model with the text of a refusal before the call', function (): void {
    $tool = toolThatAnswers(['content' => [], 'isError' => false]);
    $denied = PrismMcp::server('acme')->usingGate(new DenyAll)->tools()[0];

    expect(textOfFailure($tool, region: 42))->toContain('A mirrored argument is not a string')
        ->and(fn () => $tool->__invoke(region: 42))->toThrow(MirroredArgumentRefused::class)
        ->and(textOfFailure($denied, query: 'q'))->toContain('The gate refused this MCP tool call.')
        ->and(fn () => $denied->__invoke(query: 'q'))->toThrow(ToolDenied::class)
        ->and(callsThatWereSent())->toBe(0);
    Exceptions::assertNothingReported();
});

it('answers the model with a fixed text and reports every other failure', function (array $answer, string $reported): void {
    $tool = toolThatAnswers($answer);

    expect(textOfFailure($tool, query: 'q'))->toBe(TEXT_OF_PRISM)
        ->and(callsThatWereSent())->toBe(1);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (ProtocolFailure $e): bool => str_contains($e->getMessage(), $reported));
})->with([
    'an internal error of the server' => [['error' => ['code' => -32603, 'message' => 'The words of the server.']], 'The words of the server.'],
    'an unknown method' => [['error' => ['code' => -32601, 'message' => 'The words of the server.']], 'The words of the server.'],
    'an error with a code of the server' => [['error' => ['code' => -32000, 'message' => 'The words of the server.']], 'The words of the server.'],
    'the code as text' => [['error' => ['code' => '-32602', 'message' => 'The words of the server.']], 'The words of the server.'],
    'an error without a code' => [['error' => ['message' => 'The words of the server.']], 'The words of the server.'],
    'a malformed result' => [['content' => 'not a list'], 'non-array `content`'],
]);

it('answers the model with a fixed text and reports a failure of the transport', function (): void {
    configureServer(['tools' => ['search']]);
    Http::fake(function ($request) {
        $frame = json_decode($request->body(), true);

        return match ($frame['method']) {
            'server/discover' => Http::response(['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => discoverResult()]),
            'tools/list' => Http::response(['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => ['tools' => [toolPayload('search')]]]),
            default => Http::response('', 503),
        };
    });

    expect(textOfFailure(PrismMcp::server('acme')->tools()[0], query: 'q'))->toBe(TEXT_OF_PRISM);
    Exceptions::assertReported(fn (TransportFailure $e): bool => str_contains($e->getMessage(), '503'));
});

it('keeps the classes and codes an application may already use', function (McpException $new, string $parent, string $code): void {
    expect($new)->toBeInstanceOf($parent)
        ->and($new->code())->toBe($code);
})->with([
    [fn () => ProtocolFailure::rpcError('acme', -32602, 'No.')->framed('framed'), ProtocolFailure::class, 'protocol_failure'],
    [fn () => MirroredParameterRefused::wrongType('search', 'string'), MirroredParameterRefused::class, 'mirrored_parameter_refused'],
]);

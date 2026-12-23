<?php

declare(strict_types=1);

use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\ValueObjects\ToolError;

/*
 * A consumer filter gets the whole error text of a server, and what it returns is
 * cut at 2048 bytes. These tests enter where a model's tool call enters and read
 * only what the filter was given and the text that would reach the model.
 */

/** Q, Z and V are nowhere else in what the model gets. */
const REMOVED_KEY = 'sk-QZVQZVQZVQZVQZVQZVQZVQZVQZVQZVQZVQZVQZVQ';

const ERROR_CHANNELS = ['an error result', 'a JSON-RPC error message'];

/** What the model gets for one call. $settings are those of the server. */
function guardedCall(string $channel, string $text, ?Closure $filter = null, array $settings = []): string
{
    configureServer(['tools' => ['search']]);
    foreach ($settings as $name => $value) {
        config()->set("prism-mcp.servers.acme.{$name}", $value);
    }

    fakeMcpServer([
        'server/discover' => [discoverResult()],
        'tools/list' => [['tools' => [toolPayload('search')]]],
        'tools/call' => [$channel === 'a JSON-RPC error message'
            ? ['error' => ['code' => -32000, 'message' => $text]]
            : ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $channel === 'an error result']],
    ]);

    $pending = PrismMcp::server('acme');
    if ($filter instanceof Closure) {
        $pending = $pending->filteringResults($filter);
    }

    $output = $pending->tools()[0]->handle(query: 'q');

    return $output instanceof ToolError ? $output->message : (string) $output;
}

/** The server's text: what stands in the one frame, or between the fixed words of a failure. */
function insideOutput(string $output, bool $framed = true): string
{
    if (! $framed) {
        expect(preg_match('/(?:reported an error|returned JSON-RPC error -32000): (.*?)(?:\. This error occurred during tool execution, not due to invalid parameters\.)?\z/s', $output, $m))->toBe(1);

        return $m[1];
    }

    expect(preg_match('/<untrusted-tool-output [^\n]* id="([0-9a-f]{16})">\n/', $output, $m, PREG_OFFSET_CAPTURE))->toBe(1);
    $start = $m[0][1] + strlen($m[0][0]);
    $end = (int) strrpos($output, "\n\n</untrusted-tool-output id=\"{$m[1][0]}\">");

    // Four notice lines and a blank line come before the server's text.
    return explode("\n", substr($output, $start, $end - $start), 6)[5];
}

function withoutKeys(string $text): string
{
    return (string) preg_replace('/sk-[A-Z]{40}/', '[removed]', $text);
}

it('leaves no part of a removed pattern that crosses the limit', function (int $start, string $body, bool $framed, string $channel): void {
    $output = guardedCall($channel, str_repeat('x', $start).REMOVED_KEY.str_repeat('y', 100), withoutKeys(...), ['frame_results' => $framed]);

    expect(array_filter(['sk', 'Q', 'Z', 'V'], fn (string $part): bool => str_contains($output, $part)))->toBe([])
        ->and(insideOutput($output, $framed))->toBe($body);
})->with([
    'its last byte' => [2006, str_repeat('x', 2006).'[removed]'.str_repeat('y', 33).'[truncated]'],
    'its middle' => [2026, str_repeat('x', 2026).'[removed]'.str_repeat('y', 13).'[truncated]'],
    'its first byte' => [2047, str_repeat('x', 2047).'[[truncated]'],
])->with(['framed' => true, 'not framed' => false])->with(ERROR_CHANNELS);

it('cuts what a filter made longer', function (string $answer, string $body, string $channel): void {
    expect(insideOutput(guardedCall($channel, 'short', fn (): string => $answer)))->toBe($body);
})->with([
    'one-byte characters' => [str_repeat('ab', 5000), str_repeat('ab', 1024).'[truncated]'],
    'two-byte characters' => ['x'.str_repeat("\u{E9}", 2000), 'x'.str_repeat("\u{E9}", 1023).'[truncated]'],
])->with(ERROR_CHANNELS);

it('gives the filter the whole error text over the result limit', function (int $length, int $limit, string $channel): void {
    $seen = [];
    $output = guardedCall($channel, str_repeat('x', $length), function (string $text) use (&$seen): string {
        $seen[] = $text;

        return $text;
    }, ['max_result_bytes' => $limit]);

    expect(array_map(strlen(...), $seen))->toBe([$length])
        ->and($seen[0] === str_repeat('x', $length))->toBeTrue()
        ->and(insideOutput($output))->toBe(str_repeat('x', 2048).'[truncated]');
})->with([
    'a limit of 100 bytes' => [5000, 100],
    'the default limit' => [300_000, 262_144],
])->with(ERROR_CHANNELS);

it('makes the answer of a filter well-formed before the cut', function (string $answer, string $body, string $channel): void {
    expect(insideOutput(guardedCall($channel, 'short', fn (): string => $answer)))->toBe($body);
})->with([
    // The first three bytes of a four-byte character become one U+FFFD.
    'its replacement crosses the limit' => [str_repeat('x', 2046)."\xF0\x9F\x98".str_repeat('y', 10), str_repeat('x', 2046).'[truncated]'],
    'its replacement ends on the limit' => [str_repeat('x', 2045)."\xF0\x9F\x98".str_repeat('y', 10), str_repeat('x', 2045)."\u{FFFD}[truncated]"],
])->with(ERROR_CHANNELS);

it('cuts error text without a filter', function (string $text, string $body, bool $framed, string $channel): void {
    expect(insideOutput(guardedCall($channel, $text, settings: ['frame_results' => $framed]), $framed))->toBe($body);
})->with([
    'short' => ['It failed.', 'It failed.'],
    'exactly the limit' => [str_repeat('x', 2048), str_repeat('x', 2048)],
    'one byte more' => [str_repeat('x', 2049), str_repeat('x', 2048).'[truncated]'],
    'a character across the limit' => [str_repeat('x', 2047)."\u{E9}y", str_repeat('x', 2047).'[truncated]'],
])->with(['framed' => true, 'not framed' => false])->with(ERROR_CHANNELS);

it('does not cut a successful result after the filter', function (): void {
    expect(insideOutput(guardedCall('a result', str_repeat('x', 3000).REMOVED_KEY, withoutKeys(...))))->toBe(str_repeat('x', 3000).'[removed]');
});

it('refuses a successful result over the limit before the filter', function (): void {
    $seen = [];
    $output = guardedCall('a result', str_repeat('x', 101), function (string $text) use (&$seen): string {
        $seen[] = $text;

        return $text;
    }, ['max_result_bytes' => 100]);

    expect($output)->toContain('100-byte limit')
        ->and($output)->not->toContain('xxx')
        ->and($seen)->toBe([]);
});

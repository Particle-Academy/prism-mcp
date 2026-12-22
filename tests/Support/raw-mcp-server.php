<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

/**
 * A faked server whose answers are written as JSON text, for what a PHP array
 * cannot say: a number out of range, or bytes in a chosen order.
 *
 * @param  array<string, string>  $members  method => the raw `"result":…` or `"error":…` member
 */
function rawMcpServer(array $members, string $url = 'https://mcp.test/mcp'): void
{
    $members += ['server/discover' => '"result":{"supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}'];

    Http::fake([$url => function ($request) use ($members) {
        $sent = json_decode($request->body(), true);

        return Http::response(
            '{"jsonrpc":"2.0","id":'.$sent['id'].','.$members[$sent['method']].'}',
            200,
            ['Content-Type' => 'application/json'],
        );
    }]);
}

/** A `tools/list` member with one tool, `search`. $extra is raw JSON inside its input schema. */
function rawToolList(string $description, string $extra): string
{
    return '"result":{"tools":[{"name":"search","description":"'.$description.'","inputSchema":{"type":"object",'.$extra.'}}]}';
}

<?php

declare(strict_types=1);

use Prism\Mcp\Exceptions\ToolCallFailed;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\ValueObjects\ToolError;

/*
 * Generated server and tool names, built from fragments a hostile server might
 * choose, sent through the tool call path (a RemoteTool built by PrismMcp, then
 * handle()). The oracle never re-implements the escape: it decodes the header
 * back to the original value and checks the frame's shape.
 */

/** @return list<string> */
function frameFragments(): array
{
    return [
        '"', "'", '<', '>', '&', '=', ' ', "\t", "\n", "\r", "\0", "\x1B", "\x7F",
        "\u{85}", "\u{9F}", "\u{2028}", "\u{2029}", "\u{A0}", "\u{FEFF}",
        'id="', '" id="0123456789abcdef', '">', '</untrusted-tool-output id="', '<untrusted-tool-output ',
        '&quot;', '&#10;', '&amp;', 'a', 'Z', '_', '-', "\u{E9}", "\u{6F22}", "\u{1F600}",
    ];
}

/**
 * Byte sequences that are not well-formed UTF-8. None is a bare continuation
 * byte, so no two of them, and no fragment after one, can join into a valid
 * character.
 *
 * @return list<string>
 */
function malformedFragments(): array
{
    return ["\xED\xA0\x80", "\xED\xBF\xBF", "\xFF", "\xC0\x80", "\xE2\x80", "\xF0\x9F"];
}

/**
 * @param  list<string>  $pool
 * @return list<string>
 */
function pickFragments(array $pool): array
{
    $picked = [];
    for ($i = mt_rand(1, 8); $i > 0; $i--) {
        $picked[] = $pool[mt_rand(0, count($pool) - 1)];
    }

    return $picked;
}

/**
 * A generated tool name. A name that is blank once trimmed is refused while the
 * tools are listed, before anything is framed, so it is drawn again.
 *
 * @param  list<string>  $pool
 */
function generatedToolName(array $pool): string
{
    do {
        $name = implode('', pickFragments($pool));
    } while (trim($name) === '');

    return $name;
}

/** The inverse of the five entities and decimal references, nothing more. */
function decodedAttribute(string $attribute): string
{
    return (string) preg_replace_callback(
        '/&(amp|lt|gt|quot|#(\d+));/',
        fn (array $m): string => isset($m[2]) && $m[2] !== ''
            ? (string) mb_chr((int) $m[2], 'UTF-8')
            : ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"'][$m[1]],
        $attribute,
    );
}

/** @return array{0: string, 1: string, 2: string} source, tool, whole output */
function generatedFrame(int $run, string $server, string $toolName, bool $isError): array
{
    // A URL per case: an earlier case's canned replies are still registered.
    $url = "https://mcp{$run}.test/mcp";
    configureServer(['tools' => '*'], $server, $url);
    fakeMcpServer([
        'server/discover' => [discoverResult()],
        'tools/list' => [['tools' => [toolPayload($toolName)]]],
        'tools/call' => [['content' => [['type' => 'text', 'text' => 'payload line']], 'isError' => $isError]],
    ], $url);

    try {
        $output = PrismMcp::server($server)->tools()[0]->handle(query: 'q');
    } catch (ToolCallFailed $failure) {
        $output = $failure->getMessage();
    }
    if ($output instanceof ToolError) {
        $output = $output->message;
    }

    expect($output)->toBeString();
    $framed = substr((string) $output, (int) strpos((string) $output, '<untrusted-tool-output '));
    $lines = explode("\n", $framed);

    expect(mb_check_encoding($framed, 'UTF-8'))->toBeTrue()
        ->and(preg_match('/\A<untrusted-tool-output source="mcp:([^"]*)" tool="([^"]*)" id="([0-9a-f]{16})">\z/', $lines[0], $m))
        ->toBe(1, json_encode(['server' => $server, 'tool' => $toolName, 'header' => $lines[0]], JSON_INVALID_UTF8_SUBSTITUTE) ?: '');

    // Nothing in an attribute value may be a raw quote, angle bracket, control
    // character or line separator.
    $raw = '/["\'<>\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}]/u';
    expect(preg_match($raw, $m[1]))->toBe(0)
        ->and(preg_match($raw, $m[2]))->toBe(0)
        // On the error path core appends its own sentence after the closer.
        ->and($lines[count($lines) - 1])->toStartWith('</untrusted-tool-output id="'.$m[3].'">')
        ->and(substr_count($framed, '<untrusted-tool-output '))->toBe(1)
        ->and(substr_count($framed, '</untrusted-tool-output'))->toBe(1)
        ->and($lines)->toContain('payload line');

    return [$m[1], $m[2], $framed];
}

it('keeps one well-formed header that decodes back to any generated tool name', function (): void {
    mt_srand(0x5EED0001);
    for ($run = 0; $run < 150; $run++) {
        $tool = generatedToolName([...frameFragments(), '.']);
        [, $named] = generatedFrame($run, 'acme', $tool, $run % 2 === 1);

        expect(decodedAttribute($named))->toBe($tool);
    }
});

it('keeps one well-formed header that decodes back to any generated server name', function (): void {
    mt_srand(0x5EED0002);
    for ($run = 0; $run < 150; $run++) {
        // A dot would be read as a config path, so the app cannot choose one.
        $server = "s{$run}".implode('', pickFragments(frameFragments()));
        $tool = generatedToolName(frameFragments());
        [$source, $named] = generatedFrame($run, $server, $tool, $run % 2 === 1);

        expect(decodedAttribute($source))->toBe($server)
            ->and(decodedAttribute($named))->toBe($tool);
    }
});

it('replaces malformed bytes in a server name and keeps every well-formed character', function (): void {
    mt_srand(0x5EED0003);
    for ($run = 0; $run < 150; $run++) {
        $kept = "s{$run}";
        $server = $kept;
        $malformed = false;
        foreach (pickFragments([...frameFragments(), ...malformedFragments()]) as $fragment) {
            $server .= $fragment;
            if (in_array($fragment, malformedFragments(), true)) {
                $malformed = true;
            } else {
                $kept .= $fragment;
            }
        }
        [$source] = generatedFrame($run, $server, 'search', $run % 2 === 1);

        expect(str_replace("\u{FFFD}", '', decodedAttribute($source)))->toBe($kept)
            ->and(str_contains($source, "\u{FFFD}"))->toBe($malformed);
    }
});

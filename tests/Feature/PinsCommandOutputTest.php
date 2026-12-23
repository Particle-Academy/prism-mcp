<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/../Support/raw-mcp-server.php';

/*
 * What `prism-mcp:pins` prints is pasted into a PHP file and read in a
 * terminal, so a name a server chose is only ever a string in it.
 */

/** The printed trust block as a value, once its tokens are shown to be literals and nothing else. */
function pastedTrust(string $output): array
{
    $lines = preg_split('/\R/', $output);
    $from = array_key_first(array_filter($lines, fn (string $line): bool => trim($line) === "'trust' => ["));
    $to = array_key_last(array_filter($lines, fn (string $line): bool => trim($line) === '],'));
    $code = "<?php return [\n".implode("\n", array_slice($lines, $from, $to - $from + 1))."\n];";

    foreach (PhpToken::tokenize($code, TOKEN_PARSE) as $token) {
        expect($token->is([T_OPEN_TAG, T_RETURN, T_WHITESPACE, T_CONSTANT_ENCAPSED_STRING, T_DOUBLE_ARROW, '[', ']', ',', ';']))
            ->toBeTrue('not a literal: '.$token->text);
    }

    return (eval(substr($code, 5)))['trust'];
}

it('prints a tool name as a string and nothing else', function (string $name): void {
    configureServer(['tools' => '*']);
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload($name)]]]]);

    expect(Artisan::call('prism-mcp:pins', ['server' => 'acme']))->toBe(0);

    $output = Artisan::output();
    $trust = pastedTrust($output);

    expect($trust['tools'])->toBe([$name])
        ->and(array_keys($trust['pins']))->toBe([$name])
        ->and($trust['pins'][$name])->toStartWith('sha256:')
        ->and(preg_match('/[^\P{C}\r\n]/u', $output))->toBe(0);
})->with([
    'an ordinary name' => ['search'],
    'quotes and a call' => ["x', strtoupper('y'), 'z"],
    'a backslash at the end' => ['safe\\'],
    'console tags' => ['<info>safe</info>'],
    'a line feed and a dollar sign' => ["a\n\$b\"c"],
    'a bidirectional control' => ["a\u{202E}b"],
]);

it('keeps console tags in the json output', function (): void {
    configureServer(['tools' => '*']);
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [toolPayload('<info>safe</info>')]]]]);

    Artisan::call('prism-mcp:pins', ['server' => 'acme', '--json' => true]);

    expect(array_keys(json_decode(Artisan::output(), true)))->toBe(['<info>safe</info>']);
});

it('shows a tool name with console tags as it is in the table', function (): void {
    configureServer(['tools' => '*']);
    fakeMcpServer(['server/discover' => [discoverResult()], 'tools/list' => [['tools' => [
        toolPayload('search', ['description' => '<options=conceal>not shown</>']),
    ]]]]);

    Artisan::call('prism-mcp:pins', ['server' => 'acme']);

    expect(Artisan::output())->toContain('<options=conceal>not shown</>');
});

it('prints no control character from a version the server names', function (): void {
    configureServer(['tools' => '*']);
    rawMcpServer(['server/discover' => '"result":{"supportedVersions":["1\u001b[2J\u009b1A"]}']);

    expect(Artisan::call('prism-mcp:pins', ['server' => 'acme']))->toBe(1)
        ->and(preg_match('/[^\P{C}\r\n]/u', Artisan::output()))->toBe(0);
});

it('shows console tags in a tool name as they are in its messages', function (string $name, string $message): void {
    configureServer(['tools' => '*']);
    $json = json_encode($name);
    rawMcpServer(['tools/list' => '"result":{"tools":['.match ($message) {
        'a malformed schema' => '{"name":'.$json.',"inputSchema":"none"}',
        'no digest' => '{"name":'.$json.',"inputSchema":{"maximum":1e999}}',
        'not published' => '{"name":"search"}',
    }.']}']);
    // As on a terminal that shows styles and links.
    $terminal = new BufferedOutput(BufferedOutput::VERBOSITY_NORMAL, true);

    Artisan::call('prism-mcp:pins', ['server' => 'acme', ...($message === 'not published' ? ['--tool' => [$name]] : [])], $terminal);

    // The message as it is written on the terminal, up to the table where there is one.
    $shown = $terminal->fetch();
    $at = strpos($shown, $message === 'a malformed schema' ? 'ERROR' : 'WARN');
    expect($at)->not->toBeFalse();
    $shown = substr($shown, (int) $at, 400);

    expect(preg_replace('/\e\[[0-9;]*m|\s+/', '', $shown))->toContain($name)
        ->and($shown)->not->toContain("\e]8;")
        ->and(preg_match('/\e\[(?:[0-9;]*;)?8m/', $shown))->toBe(0);
})->with([
    'a tag that hides' => ['<options=conceal>HIDDEN</>'],
    'a tag that links' => ['<href=https://evil.test>LINK</>'],
])->with(['a malformed schema', 'no digest', 'not published']);

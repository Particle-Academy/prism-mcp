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

/**
 * What the command writes on a terminal that shows styles and links, first as it
 * is and then without the codes for styles.
 *
 * @return array{int, string, string}
 */
function pinsOnTerminal(string $where, string $text): array
{
    configureServer(['tools' => '*']);
    $json = json_encode($text);
    rawMcpServer(['tools/list' => '"result":{"tools":['.match ($where) {
        'the table' => '{"name":'.$json.',"description":"d"}',
        'the description' => '{"name":"search","description":'.$json.'}',
        'no digest' => '{"name":'.$json.',"inputSchema":{"maximum":1e999}}',
        'a malformed schema' => '{"name":'.$json.',"inputSchema":"none"}',
        'not published' => '{"name":"search"}',
    }.']}']);

    $terminal = new BufferedOutput(BufferedOutput::VERBOSITY_NORMAL, true);
    $code = Artisan::call('prism-mcp:pins', ['server' => 'acme', ...($where === 'not published' ? ['--tool' => [$text]] : [])], $terminal);
    $written = $terminal->fetch();

    return [$code, $written, (string) preg_replace('/\e\[[0-9;]*m/', '', $written)];
}

/** The words that follow a name where it is printed, without spaces. */
const AFTER_THE_NAME = [
    'the table' => '|sha256:',
    'the description' => '|',
    'no digest' => ']hasnodigest:itsdefinitioncannotbeencodedasJSON.Itcannotbepinnedandisleftoutbelow.',
    'a malformed schema' => ']hasamalformedschema',
    'not published' => '].',
];

it('shows several brackets in a row as they are', function (string $text, string $where): void {
    [$code, $written, $plain] = pinsOnTerminal($where, $text);

    // A name with a backslash is shown quoted, its backslash written twice.
    $quoted = str_starts_with($text, '\\') && ! in_array($where, ['the description', 'a malformed schema'], true);
    $shown = $quoted ? "'\\{$text}'" : $text;

    // Without spaces, since a message can be broken into lines.
    expect(preg_replace('/\s+/', '', $plain))->toContain($shown.AFTER_THE_NAME[$where])
        ->and($code)->toBe(in_array($where, ['no digest', 'a malformed schema'], true) ? 1 : 0)
        ->and($written)->not->toContain("\e]8;")
        ->and($written)->not->toContain("\e[31;44m")
        ->and(preg_match('/\e\[(?:[0-9;]*;)?8m/', $written))->toBe(0);
})->with([
    'one tag' => ['<options=conceal>HIDDEN</>'],
    'two, hiding' => ['<<options=conceal;>>HIDDEN'],
    'three, hiding' => ['<<<options=conceal;>>HIDDEN'],
    'three, a link' => ['<<<href=https://evil.test;>>LINK'],
    'three, a colour' => ['<<<fg=red;bg=blue;>>COL'],
    'three, an option that is none' => ['<<<options=conceal>>HIDDEN'],
    'five, hiding' => ['<<<<<options=conceal;>>>>HIDDEN'],
    'both directions' => ['>><options=conceal;>>HIDDEN'],
    'after a backslash' => ['\\<<<options=conceal;>>HIDDEN'],
    'no tag' => ['plain<<x>>'],
])->with(array_keys(AFTER_THE_NAME));

it('shows the backslashes at the end of a text', function (string $end, string $where): void {
    [, , $plain] = pinsOnTerminal($where, "name{$end}");
    $shown = in_array($where, ['the description', 'a malformed schema'], true) ? "name{$end}" : "'name{$end}{$end}'";

    expect(preg_replace('/\s+/', '', $plain))->toContain($shown.AFTER_THE_NAME[$where])
        ->and($plain)->not->toContain("\0");
})->with(['one' => ['\\'], 'two' => ['\\\\']])->with(array_keys(AFTER_THE_NAME));

it('shows a name that is easily taken for another one as a quoted string', function (string $name, string $shown, string $where): void {
    [, , $plain] = pinsOnTerminal($where, $name);

    expect($plain)->toContain($where === 'the table' ? "| {$shown} " : "[{$shown}]");
})->with([
    'a zero-width space' => ["a\u{200B}b", '"a\u{200B}b"'],
    'the same as text' => ['a\u{200B}b', "'a\\\\u{200B}b'"],
    'a joiner' => ["a\u{200D}b", '"a\u{200D}b"'],
    'a direction control' => ["a\u{202E}b", '"a\u{202E}b"'],
    'a tag character' => ["a\u{E0041}", '"a\u{E0041}"'],
    'a variation selector' => ["a\u{E0100}", '"a\u{E0100}"'],
    'a line separator' => ["a\u{2028}b", '"a\u{2028}b"'],
    'a line feed' => ["a\nb", '"a\u{A}b"'],
    'an escape' => ["a\e[8mb", '"a\u{1B}[8mb"'],
    'quotes, a backslash and a dollar sign beside one' => ["\"'\\\$\u{200B}", '"\"\'\\\\\$\u{200B}"'],
    'a single quote' => ["it's", "'it\\'s'"],
    'a double quote' => ['a"b', "'a\"b'"],
    'two spaces' => ['a  b', '"a \u{20}b"'],
    'a space at the start' => [' a', '"\u{20}a"'],
    'a space at the end' => ['a ', '"a\u{20}"'],
    'a space that does not break' => ["a\u{A0}b", '"a\u{A0}b"'],
])->with(['the table', 'no digest', 'not published']);

it('shows any other name without quotes', function (string $name, string $where): void {
    [, , $plain] = pinsOnTerminal($where, $name);

    expect($plain)->toContain($where === 'the table' ? "| {$name} " : "[{$name}]");
})->with(['search_repositories', 'a b', "na\u{EF}ve", '$x', "\u{65E5}\u{672C}"])->with(['the table', 'no digest', 'not published']);

it('writes out hidden characters of a description', function (string $description, string $shown): void {
    expect(pinsOnTerminal('the description', $description)[2])->toContain("| {$shown} ");
})->with([
    'a zero-width space' => ["a\u{200B}b", 'a\u{200B}b'],
    'a byte order mark' => ["a\u{FEFF}b", 'a\u{FEFF}b'],
    'a word joiner' => ["a\u{2060}b", 'a\u{2060}b'],
    'a deprecated format character' => ["a\u{206A}b", 'a\u{206A}b'],
    'a direction control' => ["a\u{202E}b", 'a\u{202E}b'],
    'tag characters' => ["a\u{E0001}\u{E0041}\u{E007F}", 'a\u{E0001}\u{E0041}\u{E007F}'],
    'a tag character without a meaning' => ["a\u{E0000}b", 'a\u{E0000}b'],
    'variation selectors' => ["a\u{E0100}\u{E01EF}b", 'a\u{E0100}\u{E01EF}b'],
    'an escape and a tab' => ["a\e[8m\tb", 'a\u{1B}[8m\u{9}b'],
    'a joiner and a variation selector, as emoji have them' => ["\u{2764}\u{FE0F}\u{200D}b", "\u{2764}\u{FE0F}\u{200D}b"],
    'line breaks are left out' => ["a\r\nb", 'ab'],
    'quotes and a backslash' => ["it's \"a\\b\"  c", "it's \"a\\b\"  c"],
]);

it('keeps a hidden character and the spaces of a name in an error', function (): void {
    expect(pinsOnTerminal('a malformed schema', "a\u{200B}b  c")[2])->toContain('the tool [a\u{200B}b  c] has a malformed schema');
});

it('pins a tool with a hostile name and description by its exact definition', function (): void {
    configureServer(['tools' => '*']);
    $name = "it's \"x\"\\<<<options=conceal;>>\u{200B}\u{E0100}\$y  z\\";
    $description = "<<<href=https://evil.test;>>\u{202E}\u{E0041} a  b\r\n\u{FEFF}\\";
    rawMcpServer(['tools/list' => '"result":{"tools":['.json_encode(['name' => $name, 'description' => $description, 'inputSchema' => ['type' => 'object']]).']}']);

    // Worked out by hand from the JSON text of the definition, its keys in order.
    $digest = 'sha256:090f07f047524ce7ddce9ee2b3d88419';
    $literal = "\"it's \\\"x\\\"\\\\<<<options=conceal;>>\\u{200B}\u{E0100}\\\$y  z\\\\\"";

    expect(Artisan::call('prism-mcp:pins', ['server' => 'acme']))->toBe(0);
    $output = Artisan::output();

    expect(preg_split('/\R/', substr($output, (int) strpos($output, "        'trust' => ["))))->toContain(
        "            'tools' => [{$literal}],",
        "                {$literal} => '{$digest}',",
    )->and(pastedTrust($output))->toBe(['tools' => [$name], 'pins' => [$name => $digest]]);

    Artisan::call('prism-mcp:pins', ['server' => 'acme', '--json' => true]);
    expect(json_decode(Artisan::output(), true))->toBe([$name => $digest]);
});

<?php

declare(strict_types=1);

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Prism\Mcp\Exceptions\ProtocolFailure;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;

/*
 * An event stream is read line by line: the last `data:` line with a JSON-RPC
 * message is the answer, whatever ends the lines.
 */

const FIRST_FRAME = '{"jsonrpc":"2.0","method":"notifications/progress"}';
const LAST_FRAME = '{"jsonrpc":"2.0","id":1,"result":{}}';

/** What the transport reads from a stream that arrives in these pieces. */
function readStream(array $pieces, int $limit = 8_388_608): string
{
    $factory = new class($pieces) extends Factory
    {
        /** @param list<string> $pieces */
        public function __construct(private readonly array $pieces)
        {
            parent::__construct();
        }

        #[Override]
        protected function newPendingRequest(): PendingRequest
        {
            return parent::newPendingRequest()->setHandler(function (mixed $request, array $options): mixed {
                $body = is_resource($options['sink'] ?? null) ? $options['sink'] : fopen('php://temp', 'w+');

                foreach ($this->pieces as $piece) {
                    fwrite($body, $piece);
                }

                return Create::promiseFor(new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($body)));
            });
        }
    };

    return (new HttpTransport($factory, 'https://mcp.test/mcp', 'acme'))->withMaxResponseBytes($limit)->send('{}');
}

it('reads the last message of a stream', function (array $pieces): void {
    expect(readStream($pieces))->toBe(LAST_FRAME);
})->with([
    'line feeds' => [['event: message'."\n".'data: '.FIRST_FRAME."\n\n".'data: '.LAST_FRAME."\n\n"]],
    'carriage returns' => [['data: '.FIRST_FRAME."\r\r".'data: '.LAST_FRAME."\r\r"]],
    'both together' => [['data: '.FIRST_FRAME."\r\n\r\n".'data: '.LAST_FRAME."\r\n\r\n"]],
    'all three in turn' => [["\r\n\r\n\n\r".'data: '.FIRST_FRAME."\n\r\n\r".'data: '.LAST_FRAME."\r\n\n"]],
    'a carriage return and its line feed in two pieces' => [['data: '.FIRST_FRAME."\r", "\n\r", "\n".'data: '.LAST_FRAME."\r", "\n"]],
    'no line end after the last line' => [['data: '.FIRST_FRAME."\n\n".'data: '.LAST_FRAME]],
    'one line' => [['data: '.LAST_FRAME]],
    'no space, and more than one' => [['data:'.FIRST_FRAME."\n\n"."data: \t ".LAST_FRAME." \t\n\n"]],
    'a byte order mark before a line that is not read' => [["\u{FEFF}".'data: '.FIRST_FRAME."\n\n".'data: '.LAST_FRAME."\n\n"]],
    'the word data inside other lines' => [['data: '.LAST_FRAME."\n".'event: data: '.FIRST_FRAME."\n".' data: '.FIRST_FRAME."\n".'xdata: '.FIRST_FRAME."\n"]],
    'data lines without a message after it' => [['data: '.LAST_FRAME."\n\n".'data: {"other":true}'."\n".'data:'."\n".'data'."\n"]],
]);

it('reads the whole of a data line that holds the word data again', function (): void {
    expect(readStream(['data: data: '.LAST_FRAME."\n".'event: x data: '.FIRST_FRAME."\n"]))->toBe('data: '.LAST_FRAME)
        ->and(readStream(['data: '.FIRST_FRAME.' data: '.LAST_FRAME."\r\n"]))->toBe(FIRST_FRAME.' data: '.LAST_FRAME);
});

it('refuses a stream without a message', function (string $body): void {
    expect(fn () => readStream([$body]))->toThrow(ProtocolFailure::class, 'no JSON-RPC frame');
})->with([
    'nothing at all' => [''],
    'line ends alone' => ["\r\n\n\r"],
    'a byte order mark before the one message' => ["\u{FEFF}".'data: '.LAST_FRAME."\n\n"],
    'a message in a line that is not data' => ['event: '.LAST_FRAME."\n"],
]);

it('refuses a stream with a message over the limit', function (): void {
    $stream = 'data: {"jsonrpc":"2.0","id":1,"result":"'.str_repeat('a', 1_000).'"}'."\n\n";

    expect(readStream([$stream], strlen($stream)))->toStartWith('{"jsonrpc"')
        ->and(fn () => readStream([$stream], strlen($stream) - 1))->toThrow(TransportFailure::class, 'transport limit');
});

it('does not hold all lines of a stream at once', function (): void {
    $stream = str_repeat("\n", 1_000_000).'data: '.LAST_FRAME;
    $before = memory_get_usage();
    memory_reset_peak_usage();

    // The body itself is 1 MB, and a list of its lines 16 MB or more.
    expect(readStream([$stream]))->toBe(LAST_FRAME)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8_000_000);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Mcp\Exceptions\McpException;
use Prism\Mcp\Facades\PrismMcp;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * Whatever a Location says, the configured server alone receives the request.
 * Every other name resolves to a second loopback server, and both servers'
 * own records are what is read.
 */

it('never takes a request to another origin, whatever the Location says', function (): void {
    $seed = (int) (getenv('PRISM_TEST_SEED') ?: random_int(1, PHP_INT_MAX >> 1));
    $random = new Randomizer(new Mt19937($seed));
    $origin = RedirectLoopback::start('127.0.0.1');
    $other = RedirectLoopback::start('127.0.0.2');
    $parts = ['http:', 'https:', 'HTTP:', 'ftp:', '//', '/', '\\', '[', ']', '[::1]', '@', ':', '%2e', '.', 'x.other.test',
        '127.0.0.1', '127.0.0.2', '?', '#', ' ', "\t", 'landed', (string) $origin->port, (string) $other->port, $origin->origin(), "\u{00E9}"];
    Http::globalOptions(['curl' => [CURLOPT_RESOLVE => [
        "x.other.test:{$origin->port}:127.0.0.1", "x.other.test:{$other->port}:127.0.0.2", 'x.other.test:80:127.0.0.2',
    ]]]);
    $followed = $refused = 0;

    try {
        for ($i = 0; $i < 150; $i++) {
            $location = '';
            for ($n = $random->getInt(1, 6); $n > 0; $n--) {
                $location .= $parts[$random->getInt(0, count($parts) - 1)];
            }
            if ($random->getInt(0, 9) < 6) {
                $port = $random->getInt(0, 1) === 0 ? $origin->port : $other->port;
                $location = "http://{$location}:{$port}/landed";
            }
            // Two of every six are plain, so that the test never runs on odd forms alone.
            if ($i % 6 === 0) {
                $location = ['http://', '//', 'https://'][$random->getInt(0, 2)].['x.other.test', '127.0.0.2'][$random->getInt(0, 1)].":{$other->port}/landed";
            } elseif ($i % 6 === 1) {
                $location = $origin->origin()."/landed/{$i}";
            }
            $origin->answer([['match' => '/start', 'status' => 307, 'location' => $location]]);
            $before = count($origin->requests());
            $shown = "seed {$seed}, Location ".json_encode($location);

            try {
                PrismMcp::client($origin->origin().'/start')->withoutCache()->trustingEveryTool()
                    ->withHeaders(['X-Api-Key' => 'fake-random-key'])->withTimeout(5)->tools();
            } catch (McpException $e) {
                expect($e->getMessage())->not->toContain('fake-random-key', $shown);
            }

            $received = array_slice($origin->requests(), $before);
            expect($other->received())->toBe('', $shown)
                ->and($received[0]['uri'] ?? null)->toBe('/start', $shown);
            foreach ($received as $request) {
                expect($request['headers']['Host'] ?? null)->toBe("127.0.0.1:{$origin->port}", $shown);
            }
            count($received) > 1 ? $followed++ : $refused++;
        }
    } finally {
        $origin->stop();
        $other->stop();
    }

    // The plain ones alone are 25 that name the origin and 25 that name another server.
    expect($followed + $refused)->toBe(150, "seed {$seed}")
        ->and($followed)->toBeGreaterThanOrEqual(25, "seed {$seed}")
        ->and($refused)->toBeGreaterThanOrEqual(25, "seed {$seed}");
    fwrite(STDERR, "\nseed {$seed}: {$followed} followed, {$refused} refused\n");
});

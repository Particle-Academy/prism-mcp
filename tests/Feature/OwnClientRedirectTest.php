<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;

require_once dirname(__DIR__).'/Support/RedirectLoopback.php';

/*
 * `allow_redirects` in the defaults of a client of the application's own holds
 * where the request has none, as the HTTP client merges them. The server answers
 * with three redirects on its own origin, one after the other.
 */

const OWN_CLIENT_ANSWER = '{"answer":true}';

beforeEach(function (): void {
    $this->server = RedirectLoopback::start('127.0.0.1');
    $this->server->answer([
        ['match' => '/mcp', 'status' => 307, 'location' => '/one'],
        ['match' => '/one', 'status' => 307, 'location' => '/two'],
        ['match' => '/two', 'status' => 307, 'location' => '/end'],
        ['match' => '/found', 'status' => 302, 'location' => '/end'],
    ], OWN_CLIENT_ANSWER);
});

afterEach(function (): void {
    $this->server->stop($this->status()->isFailure() || $this->status()->isError());
});

/** Sends one request through this client, with these options of the request over its defaults. */
function sentThroughOwnClient(Client $own, string $url, array $options = []): string|Throwable
{
    $factory = new class($own) extends Factory
    {
        public function __construct(private readonly Client $own)
        {
            parent::__construct();
        }

        #[Override]
        protected function newPendingRequest(): PendingRequest
        {
            return parent::newPendingRequest()->setClient($this->own);
        }
    };
    $factory->globalOptions($options);

    try {
        return (new HttpTransport($factory, $url, 'acme'))->withTimeout(5)->send('{}');
    } catch (Throwable $e) {
        return $e;
    }
}

it('follows as many redirects as the client allows', function (array $defaults, array $options, int $requests): void {
    sentThroughOwnClient(new Client($defaults), $this->server->origin().'/mcp', $options);

    expect(array_column($this->server->requests(), 'uri'))->toBe(array_slice(['/mcp', '/one', '/two', '/end'], 0, $requests));
})->with([
    'off' => [['allow_redirects' => false], [], 1],
    'at most none' => [['allow_redirects' => ['max' => 0]], [], 1],
    'at most two' => [['allow_redirects' => ['max' => 2]], [], 3],
    'not set' => [[], [], 4],
    'off, and on for the request' => [['allow_redirects' => false], ['allow_redirects' => true], 4],
    'on, and off for the request' => [['allow_redirects' => true], ['allow_redirects' => false], 1],
]);

it('raises an error when the client does not allow the redirect', function (array $defaults): void {
    expect(sentThroughOwnClient(new Client($defaults), $this->server->origin().'/mcp'))->toBeInstanceOf(TransportFailure::class);
})->with([
    'off' => [['allow_redirects' => false]],
    'at most none' => [['allow_redirects' => ['max' => 0]]],
    'at most two' => [['allow_redirects' => ['max' => 2]]],
]);

it('calls the hook of the client for each redirect', function (): void {
    $followed = [];
    $hook = static function (mixed $request, mixed $response, mixed $next) use (&$followed): void {
        $followed[] = $next->getPath();
    };

    expect(sentThroughOwnClient(new Client(['allow_redirects' => ['on_redirect' => $hook]]), $this->server->origin().'/mcp'))->toBe(OWN_CLIENT_ANSWER)
        ->and($followed)->toBe(['/one', '/two', '/end']);
});

it('keeps the rest of the client\'s setting', function (): void {
    // `strict` sends a POST on as a POST after a 302.
    expect(sentThroughOwnClient(new Client(['allow_redirects' => ['strict' => true]]), $this->server->origin().'/found'))->toBe(OWN_CLIENT_ANSWER)
        ->and(array_column($this->server->requests(), 'method'))->toBe(['POST', 'POST']);
});

it('follows redirects on the origin when a client does not show its setting', function (): void {
    $silent = new class(['allow_redirects' => false]) extends Client
    {
        #[Override]
        public function getConfig(?string $option = null): mixed
        {
            throw new RuntimeException('not shown');
        }
    };

    expect(sentThroughOwnClient($silent, $this->server->origin().'/mcp'))->toBe(OWN_CLIENT_ANSWER)
        ->and($this->server->requests())->toHaveCount(4);
});

<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Prism\Mcp\Exceptions\RedirectOptionRefused;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;

require_once dirname(__DIR__).'/Support/RedirectLoopback.php';

/*
 * Two options of the HTTP client have curl or PHP's stream wrapper follow
 * redirects by itself. With Guzzle 7 the call is refused when one is on, and
 * nothing is sent; Guzzle 8 refuses the options for being there. Either way no
 * request reaches a server, which is what these tests read.
 */

const MCP_OWN_REDIRECTS = [
    'CURLOPT_FOLLOWLOCATION' => ['curl' => [52 => true]],
    'stream_context.http.follow_location' => ['stream_context' => ['http' => ['follow_location' => 1]]],
];

const MCP_ALLOWED_REDIRECT = '{"answer":true}';

beforeEach(function (): void {
    $this->origin = RedirectLoopback::start('127.0.0.1');
    $this->elsewhere = RedirectLoopback::start('127.0.0.2');
    $this->origin->answer([['match' => '/away', 'status' => 307, 'location' => $this->elsewhere->origin().'/landed'], ['match' => '/again', 'status' => 307, 'location' => $this->origin->origin().'/end']], MCP_ALLOWED_REDIRECT);
    $this->elsewhere->answer(body: MCP_ALLOWED_REDIRECT);
});

afterEach(function (): void {
    $this->origin->stop($this->status()->isFailure() || $this->status()->isError());
    $this->elsewhere->stop($this->status()->isFailure() || $this->status()->isError());
});

function onGuzzle8(): bool
{
    return version_compare((string) InstalledVersions::getVersion('guzzlehttp/guzzle'), '8.0', '>=');
}

/** Laravel's client with these options, or with a client of the application's own for every request. */
function redirectOptionFactory(string $where, array $options, ?callable $handler = null): Factory
{
    if ($where === 'global options') {
        $factory = new Factory;
        // Guzzle's default handler sends through PHP streams when asked to.
        $factory->globalOptions($options + ($handler === null ? [] : ['stream' => true]));

        return $factory;
    }

    return new class(new Client($options + ($handler === null ? [] : ['handler' => HandlerStack::create($handler)]))) extends Factory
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
}

function sentWithRedirectOption(Factory $factory, string $url): string|Throwable
{
    try {
        return (new HttpTransport($factory, $url, 'acme'))->withHeaders(['X-Api-Key' => 'fake-key-0001'])->withTimeout(5)->send('{"arguments":"fake"}');
    } catch (Throwable $e) {
        return $e;
    }
}

it('sends nothing when the HTTP client is set to follow redirects by itself', function (string $option, string $where, string $handler): void {
    $factory = redirectOptionFactory($where, MCP_OWN_REDIRECTS[$option], $handler === 'curl' ? null : new StreamHandler);

    $got = sentWithRedirectOption($factory, $this->origin->origin().'/away');

    expect($this->elsewhere->requests())->toBe([])
        ->and($this->origin->requests())->toBe([])
        ->and($got)->toBeInstanceOf(TransportFailure::class);

    // Guzzle 8 raises its own exception, which is not passed on.
    if (onGuzzle8()) {
        expect($got->getMessage())->toBe(TransportFailure::exchange('acme')->getMessage());

        return;
    }

    expect($got)->toBeInstanceOf(RedirectOptionRefused::class)
        ->and($got->code())->toBe('redirect_option_refused')
        ->and($got->serverName())->toBe('acme')
        ->and($got->getMessage())->toBe("The HTTP client is set to follow redirects by itself, with the option {$option}. Remove that option and use `allow_redirects` instead. The request was not sent.");
})->with(array_keys(MCP_OWN_REDIRECTS))->with(['global options', 'a client of its own'])->with(['curl', 'stream']);

it('checks redirects as usual when such an option is off', function (array $options, string $where, string $handler): void {
    $factory = redirectOptionFactory($where, $options, $handler === 'curl' ? null : new StreamHandler);

    $away = sentWithRedirectOption($factory, $this->origin->origin().'/away');
    $again = sentWithRedirectOption($factory, $this->origin->origin().'/again');

    expect($this->elsewhere->requests())->toBe([]);

    // Guzzle 8 refuses the option whatever its value is.
    if (onGuzzle8()) {
        expect($this->origin->requests())->toBe([])
            ->and($away)->toBeInstanceOf(TransportFailure::class)
            ->and($again)->toBeInstanceOf(TransportFailure::class);

        return;
    }

    expect($away)->toBeInstanceOf(TransportFailure::class)
        ->and($away->getMessage())->toBe(TransportFailure::redirected('acme')->getMessage())
        ->and($again)->toBe(MCP_ALLOWED_REDIRECT)
        ->and(array_column($this->origin->requests(), 'uri'))->toBe(['/away', '/again', '/end']);
})->with([
    'curl, false' => [['curl' => [52 => false]], 'global options', 'curl'],
    'curl, zero' => [['curl' => [52 => 0]], 'a client of its own', 'curl'],
    'stream, false' => [['stream_context' => ['http' => ['follow_location' => false]]], 'global options', 'stream'],
    'stream, zero' => [['stream_context' => ['http' => ['follow_location' => 0]]], 'a client of its own', 'stream'],
]);

it('gives the handler the other options as the application set them', function (string $where): void {
    $given = ['curl' => [10016 => 'http://ref.test/', 213 => 1, 10004 => ''], 'stream_context' => ['http' => ['user_agent' => 'agent'], 'ssl' => ['verify_depth' => 3]]];
    $seen = null;
    $capture = static function (mixed $request, array $options) use (&$seen): mixed {
        $seen = ['curl' => $options['curl'] ?? null, 'stream_context' => $options['stream_context'] ?? null];

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], MCP_ALLOWED_REDIRECT));
    };

    if ($where === 'a client of its own') {
        $factory = redirectOptionFactory($where, $given, $capture);
    } else {
        $factory = new class($capture) extends Factory
        {
            public function __construct(private readonly mixed $capture)
            {
                parent::__construct();
            }

            #[Override]
            protected function newPendingRequest(): PendingRequest
            {
                return parent::newPendingRequest()->setHandler($this->capture);
            }
        };
        $factory->globalOptions($given);
    }

    expect(sentWithRedirectOption($factory, $this->origin->origin().'/mcp'))->toBe(MCP_ALLOWED_REDIRECT)
        ->and($seen)->toBe($given);
})->with(['global options', 'a client of its own']);

it('sends the request when a client does not show its options', function (): void {
    $silent = new class extends Client
    {
        #[Override]
        public function getConfig(?string $option = null): mixed
        {
            throw new RuntimeException('not shown');
        }
    };
    $factory = new class($silent) extends Factory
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

    expect(sentWithRedirectOption($factory, $this->origin->origin().'/again'))->toBe(MCP_ALLOWED_REDIRECT)
        ->and(array_column($this->origin->requests(), 'uri'))->toBe(['/again', '/end']);
});

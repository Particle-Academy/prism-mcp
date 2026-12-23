<?php

declare(strict_types=1);

namespace Prism\Mcp\Transport;

use Closure;
use GuzzleHttp\ClientInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\StrayRequestException;
use Prism\Mcp\Contracts\Transport;
use Prism\Mcp\Exceptions\InvalidRequestHeader;
use Prism\Mcp\Exceptions\ProtocolFailure;
use Prism\Mcp\Exceptions\RedirectOptionRefused;
use Prism\Mcp\Exceptions\ServerTimedOut;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Support\BoundedSink;
use Prism\Mcp\Support\BoundedSinkPath;
use Throwable;

/**
 * Streamable HTTP, `2026-07-28`.
 *
 * POST-only. The GET stream endpoint, `Mcp-Session-Id` and `Last-Event-ID`
 * resumability were all removed in this revision, so there is nothing here that
 * opens a second connection or remembers anything between calls.
 *
 * A server MAY still answer a POST with `text/event-stream` when it wants to
 * emit progress before the result, so both content types are accepted and the
 * final JSON-RPC frame is what counts.
 */
class HttpTransport implements Transport
{
    protected float $timeoutSeconds = 30.0;

    protected float $connectTimeoutSeconds = 5.0;

    /**
     * The most JSON-RPC this transport will read from one response.
     *
     * A timeout bounds how LONG a server can take. Nothing otherwise bounds how
     * MUCH it can send, and the whole body is decoded into memory — so a server
     * answering with a gigabyte would exhaust the worker before any tool-level
     * size check gets a chance to run. Counted while the body is read, after
     * decompression; see BoundedSink. 8 MB is far above any legitimate tool list.
     * It does not bound the memory: decoding an answer needs more than its bytes.
     */
    protected int $maxResponseBytes = 8_388_608;

    /** @var array<string, string> */
    protected array $headers = [];

    public function __construct(
        protected readonly HttpFactory $http,
        protected readonly string $url,
        protected readonly string $serverLabel,
    ) {}

    /**
     * @param  array<string, string>  $headers
     */
    public function withHeaders(array $headers): static
    {
        $this->headers = [...$this->headers, ...$headers];

        return $this;
    }

    #[\Override]
    public function withTimeout(float $seconds): static
    {
        $this->timeoutSeconds = $seconds;

        // A connect timeout longer than the total is meaningless, and the
        // default is only a default.
        $this->connectTimeoutSeconds = min($this->connectTimeoutSeconds, $seconds);

        return $this;
    }

    #[\Override]
    public function timeout(): float
    {
        return $this->timeoutSeconds;
    }

    #[\Override]
    public function label(): string
    {
        return $this->serverLabel;
    }

    #[\Override]
    public function send(string $payload, array $headers = []): string
    {
        $sink = new BoundedSink($this->maxResponseBytes);

        try {
            $response = $this->request($sink)
                ->withHeaders($headers)
                ->withBody($payload, 'application/json')
                ->post($this->url);
        } catch (ConnectionException $e) {
            // Ended by the sink, which the client reports as a failed transfer.
            if ($sink->exceeded()) {
                throw TransportFailure::oversized($this->serverLabel, $sink->bytes(), $this->maxResponseBytes);
            }

            // Laravel folds a timeout, a refused connection, and a redirect the
            // client would not complete (too many hops, a non-http scheme) into
            // ConnectionException. A timeout is retryable and the rest usually
            // are not, so the two are separated here rather than downstream.
            //
            // Neither keeps the client's exception or its message: the message
            // ends with the configured URL, query string included, and the
            // exception holds the full request, headers included.
            throw $this->looksLikeTimeout($e)
                ? ServerTimedOut::after($this->serverLabel, $this->timeoutSeconds)
                : TransportFailure::unreachable($this->serverLabel, '');
        } catch (InvalidRequestHeader|RedirectOptionRefused|StrayRequestException $e) {
            // The first two are ours, raised before the HTTP client was called. The
            // last is Laravel telling a test about a request it did not fake.
            throw $e;
        } catch (TransportFailure) {
            // From the redirect check, which runs inside the HTTP client: the
            // frames of that exception hold the URL and the headers, so a new
            // one is raised here.
            throw TransportFailure::redirected($this->serverLabel);
        } catch (RequestException $e) {
            // The application set the HTTP client to throw on an error status.
            throw TransportFailure::status($this->serverLabel, $e->response->status());
        } catch (Throwable) {
            if ($sink->exceeded()) {
                throw TransportFailure::oversized($this->serverLabel, $sink->bytes(), $this->maxResponseBytes);
            }

            // Anything else thrown while sending: a Location or configured URL
            // the client cannot parse, a header value it will not send, an
            // application's own middleware. Callers catch McpException, and
            // the exception is not kept: its message can carry the configured
            // URL or a header value verbatim.
            throw TransportFailure::exchange($this->serverLabel);
        }

        if ($sink->exceeded()) {
            throw TransportFailure::oversized($this->serverLabel, $sink->bytes(), $this->maxResponseBytes);
        }

        // Anything but a 2xx is not an answer. A 3xx arrives here when the
        // application turned redirects off, or when it carried no Location.
        if (! $response->successful()) {
            throw TransportFailure::status($this->serverLabel, $response->status());
        }

        try {
            $body = $response->body();
        } catch (Throwable) {
            // An answer the application streams, or made itself, can fail here.
            throw TransportFailure::exchange($this->serverLabel);
        }

        // A response an application's middleware made was never written to the sink.
        if (strlen($body) > $this->maxResponseBytes) {
            throw TransportFailure::oversized($this->serverLabel, strlen($body), $this->maxResponseBytes);
        }

        return str_contains((string) $response->header('Content-Type'), 'text/event-stream')
            ? $this->lastFrameOf($body)
            : $body;
    }

    public function withMaxResponseBytes(int $bytes): static
    {
        $this->maxResponseBytes = $bytes;

        return $this;
    }

    protected function request(BoundedSink $sink): PendingRequest
    {
        $request = $this->http
            ->timeout($this->timeoutSeconds)
            ->connectTimeout($this->connectTimeoutSeconds)
            // For an HTTP handler the application set, which replaces the
            // middleware below: a path that is a new stream at every opening.
            ->sink(BoundedSinkPath::of($sink))
            // Runs for each request the client makes, a redirect's next one
            // and an application's second attempt included.
            ->withMiddleware(static fn (callable $next): Closure => static fn (mixed $request, array $options): mixed => $next($request, [...$options, 'sink' => $sink->open()]));

        // An application that turned redirects off, in the options of Laravel's
        // HTTP client or in the defaults of a client of its own, keeps them off
        // here, and one that allows fewer hops keeps its lower limit.
        // Otherwise redirects are followed only while the scheme, host and
        // port stay the same; see SameOriginRedirects for why the client's own
        // handling is not used. No setting is absent: the HTTP client's default
        // follows redirects.
        $given = $request->getOptions();
        // The request's options over the client's, as the HTTP client merges them.
        $options = $given + $this->clientDefaults($request);

        // Refused rather than changed: the options are the application's.
        $refused = SameOriginRedirects::followedByHandler($options, ClientInterface::MAJOR_VERSION);

        if ($refused !== null) {
            throw RedirectOptionRefused::named($this->serverLabel, $refused);
        }

        $setting = array_key_exists('allow_redirects', $options) ? $options['allow_redirects'] : true;
        $hops = SameOriginRedirects::hopLimit($setting);

        if (is_array($setting) && ! array_key_exists('allow_redirects', $given)) {
            // An option of the request replaces the client's whole setting, so the rest of it is passed on.
            $request->withOptions(['allow_redirects' => $setting]);
        }

        $request->withOptions($hops === null
            ? ['allow_redirects' => false]
            : SameOriginRedirects::options(
                $this->url,
                fn (): TransportFailure => TransportFailure::redirected($this->serverLabel),
                $hops,
                is_array($setting) ? ($setting['on_redirect'] ?? null) : null,
            ));

        return $request
            ->withHeaders([
                // Both, in this order. A `2026-07-28` server answers either, and
                // announcing only JSON would refuse a server that legitimately
                // wants to stream progress before the result.
                'Accept' => 'application/json, text/event-stream',
                ...$this->sendableHeaders(),
            ]);
    }

    /**
     * The defaults of the client this request goes through, which count where
     * the request has no option of that name. Empty for a client that does not
     * show them.
     *
     * @return array<array-key, mixed>
     */
    protected function clientDefaults(PendingRequest $request): array
    {
        try {
            $defaults = $request->buildClient()->getConfig();
        } catch (Throwable) {
            $defaults = null;
        }

        return is_array($defaults) ? $defaults : [];
    }

    /**
     * The configured headers without white space at the ends of their values.
     *
     * Checked here, on every request and before one is built: the HTTP
     * client's own refusal quotes the value. A name it would refuse is left to
     * it, since the exception for a value names the header.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidRequestHeader
     */
    protected function sendableHeaders(): array
    {
        $sendable = [];
        /** @var array<string, mixed> $headers What an application really passed. */
        $headers = $this->headers;

        foreach ($headers as $name => $value) {
            // Not a string: a list of values, which the HTTP client reads itself.
            if (! is_string($value)) {
                $sendable[$name] = $value;

                continue;
            }

            $sendable[$name] = trim($value, " \t\r\n");

            if (preg_match('/^[\x20-\x7E\t\x80-\xFF]*$/D', $sendable[$name]) !== 1
                && preg_match('/^[A-Za-z0-9\'`#$%&*+.^_|~!-]+$/D', (string) $name) === 1) {
                throw InvalidRequestHeader::named($this->serverLabel, (string) $name);
            }
        }

        return $sendable;
    }

    /**
     * The last `data:` frame carrying a JSON-RPC envelope.
     *
     * A streaming response interleaves progress notifications with the result.
     * Taking the FIRST frame would return a notification and call it an answer.
     *
     * One line is held at a time: a list of all lines of a body made of line ends
     * takes many times the memory of the body.
     */
    protected function lastFrameOf(string $body): string
    {
        $found = null;

        $at = strpos($body, 'data:');

        while ($at !== false) {
            // A line ends at CR, LF or CRLF, whose second half is then an empty line.
            $end = $at + strcspn($body, "\r\n", $at);

            if ($at === 0 || $body[$at - 1] === "\r" || $body[$at - 1] === "\n") {
                $data = trim(substr($body, $at + 5, $end - $at - 5));

                if ($data !== '' && str_contains($data, '"jsonrpc"')) {
                    $found = $data;
                }
            }

            $at = strpos($body, 'data:', $end);
        }

        if ($found === null) {
            throw ProtocolFailure::malformed(
                $this->serverLabel,
                'the event stream carried no JSON-RPC frame',
            );
        }

        return $found;
    }

    /**
     * Laravel reports a timeout through the same exception type as a refused
     * connection. They are told apart by the cURL error: its number where the
     * client's exception gives it, and otherwise the number its message opens
     * with. The rest of that message can quote a Location or the configured
     * URL, so it is not searched.
     */
    protected function looksLikeTimeout(ConnectionException $e): bool
    {
        $cause = $e->getPrevious();
        $context = $cause !== null && method_exists($cause, 'getHandlerContext') ? $cause->getHandlerContext() : null;

        return is_array($context) && is_int($context['errno'] ?? null)
            ? $context['errno'] === 28
            : str_starts_with($e->getMessage(), 'cURL error 28:');
    }
}

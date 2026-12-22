<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Throwable;

class TransportFailure extends McpException
{
    /**
     * The connection failed, or the HTTP client would not complete a redirect
     * (too many hops, a non-http scheme). The message is fixed and nothing is
     * chained: the client's message ends with the configured URL, query string
     * included, and its exception holds the full request, headers included.
     *
     * `$detail` and `$previous` are not used. They stay as they were for an
     * application that passes them or overrides this method: a default on
     * `$detail` would already make its declaration one PHP refuses to load.
     */
    public static function unreachable(string $server, string $detail, ?Throwable $previous = null): self
    {
        return (new self('The MCP server could not be reached, or the HTTP exchange did not complete.'))->concerning($server);
    }

    public static function status(string $server, int $status): self
    {
        return (new self(sprintf(
            'The MCP server answered HTTP %d.',
            $status,
        )))->concerning($server);
    }

    /**
     * The server answered with a redirect to a different scheme, host or port.
     * Neither URL is in the message: the configured one may carry a credential.
     */
    public static function redirected(string $server): self
    {
        return (new self('The MCP server answered with a redirect to a different origin; it was not followed.'))->concerning($server);
    }

    /**
     * The HTTP client refused the exchange: a Location it could not parse, a
     * configured URL it could not parse, a header value it would not send. The
     * message is fixed and nothing is chained: the client's message can carry
     * the configured URL with its password and query string, or a header value
     * such as a bearer token, verbatim.
     */
    public static function exchange(string $server): self
    {
        return (new self('The MCP server could not be read: the HTTP exchange failed.'))->concerning($server);
    }

    /**
     * A timeout bounds how long a server may take. This bounds how much it may
     * send — the other half, and the one nothing else covers, because the body
     * is decoded into memory before any tool-level check can look at it. `$bytes`
     * is what was read before the transfer was ended.
     */
    public static function oversized(string $server, int $bytes, int $limit): self
    {
        return (new self(sprintf(
            'The MCP server sent at least %s bytes, over the %s-byte transport limit.',
            number_format($bytes),
            number_format($limit),
        )))->concerning($server);
    }

    #[\Override]
    public function code(): string
    {
        return 'transport_failure';
    }
}

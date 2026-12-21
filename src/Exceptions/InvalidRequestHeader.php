<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

/**
 * A configured header holds a character that cannot be sent, so no request
 * was made.
 *
 * It names the header and never its value. The HTTP client's own refusal
 * quotes the value, which is usually a credential.
 */
class InvalidRequestHeader extends TransportFailure
{
    public static function named(string $server, string $header): self
    {
        return new self(sprintf(
            "The MCP server [%s] %s header contains a character that can't be sent in a request header. "
            .'The request was not sent.',
            $server,
            $header,
        ));
    }

    #[\Override]
    public function code(): string
    {
        return 'invalid_request_header';
    }
}

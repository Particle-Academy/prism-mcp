<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

/**
 * A configured header holds a character that cannot be sent, so no request
 * was made.
 *
 * The message is fixed text, because the model can read it. The names are on
 * serverName() and headerName(), for the application's own logs. The value is
 * nowhere: the HTTP client's own refusal quotes it, and it is usually a
 * credential.
 */
class InvalidRequestHeader extends TransportFailure
{
    protected ?string $headerName = null;

    public static function named(string $server, string $header): self
    {
        $failure = (new self(
            "A configured header of the MCP server contains a character that can't be sent in a request header. "
            .'The request was not sent.',
        ))->concerning($server);
        $failure->headerName = $header;

        return $failure;
    }

    /** The configured header's name, for the application's own logs. */
    public function headerName(): ?string
    {
        return $this->headerName;
    }

    #[\Override]
    public function code(): string
    {
        return 'invalid_request_header';
    }
}

<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

/**
 * The application's HTTP client is set to follow redirects below the point
 * where this package can check them, so no request was made.
 *
 * Extends TransportFailure, so code that handles a failed exchange handles
 * this one too. The message is fixed text and the option's name, because the
 * model can read it.
 */
class RedirectOptionRefused extends TransportFailure
{
    public static function named(string $server, string $option): self
    {
        return (new self(
            "The HTTP client is set to follow redirects by itself, with the option {$option}. "
            .'Remove that option and use `allow_redirects` instead. The request was not sent.',
        ))->concerning($server);
    }

    #[\Override]
    public function code(): string
    {
        return 'redirect_option_refused';
    }
}

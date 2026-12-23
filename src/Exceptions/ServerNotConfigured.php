<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Prism\Mcp\Support\Legible;

class ServerNotConfigured extends McpException
{
    public static function named(string $server): self
    {
        return new self(sprintf(
            'No MCP server named [%s] is configured. Add it under `mcp.servers` in config/prism-mcp.php, '
            .'or connect to a URL directly with PrismMcp::client(\'https://…/mcp\').',
            $server,
        ));
    }

    public static function missingUrl(string $server): self
    {
        return new self(sprintf(
            'The MCP server [%s] has no `url`. An http server needs one; there is no default worth guessing.',
            $server,
        ));
    }

    /**
     * A pin that is present but can never hold. Ignoring it would leave the
     * tool unpinned while the configuration says otherwise.
     */
    public static function unusablePin(string $server, string $tool): self
    {
        return (new self(sprintf(
            'The pin for the tool [%s] on the MCP server [%s] is not the digest of a definition. Read the '
            .'definition, then record its digest with `php artisan prism-mcp:pins`, or remove the pin.',
            Legible::name($tool),
            $server,
        )))->concerning($server, $tool);
    }

    /** Two tools a model could not tell apart. */
    public static function sameOfferedName(string $offered, string $server, string $tool, string $otherServer, string $otherTool): self
    {
        return (new self(sprintf(
            'Two MCP tools would be offered to the model under the same name [%s]: [%s] on server [%s] and [%s] '
            .'on server [%s]. Give one server another name in the configuration, or trust only one of the tools.',
            $offered,
            Legible::name($otherTool),
            $otherServer,
            Legible::name($tool),
            $server,
        )))->concerning($server, $tool);
    }

    /** A gate that is present but not a name. Ignoring it would allow every call. */
    public static function unusableGate(string $server): self
    {
        return (new self(sprintf(
            'The `gate` of the MCP server [%s] is not a gate name or a class name. Name one there, pass a gate '
            .'object to `usingGate()`, or leave it null to allow every call to a trusted tool.',
            $server,
        )))->concerning($server);
    }

    /** A limit that is present but limits nothing, or not by the number written there. */
    public static function unusableResponseLimit(string $server): self
    {
        return (new self(sprintf(
            'The response limit of the MCP server [%s] is not usable. Set `max_response_bytes` to a whole number of '
            .'bytes, 1 or more, or leave the key out for the default of 8 MB.',
            $server,
        )))->concerning($server);
    }

    #[\Override]
    public function code(): string
    {
        return 'server_not_configured';
    }
}

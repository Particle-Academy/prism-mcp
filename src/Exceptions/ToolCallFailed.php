<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

class ToolCallFailed extends McpException
{
    /**
     * The message is read by the model, so it carries no name of its own: the
     * guarded detail opens with a frame header that already names the server
     * and the tool, escaped. A name repeated here, outside that frame, would sit
     * in front of it unescaped.
     *
     * The server and tool stay in the signature for compatibility.
     */
    public static function reportedByServer(string $server, string $tool, string $detail): self
    {
        return (new self('The MCP tool reported an error: '.$detail))->concerning($server, $tool);
    }

    #[\Override]
    public function code(): string
    {
        return 'tool_call_failed';
    }
}

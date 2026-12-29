<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * The gate said no at CALL time.
 *
 * Distinct from ServerNotTrusted, which fires at discovery time. Trust decides
 * whether the model is ever told a tool exists; the gate decides whether a
 * particular actor may run it right now. A tool can be trusted and still denied,
 * and the two failures want different fixes.
 */
class ToolDenied extends McpException implements HasMessageForModel
{
    protected ?string $gateName = null;

    public static function byGate(string $server, string $tool, string $gate): self
    {
        $denied = (new self('The gate refused this MCP tool call.'))->concerning($server, $tool);
        $denied->gateName = $gate;

        return $denied;
    }

    /** The gate that refused, for the application's own logs. */
    public function gateName(): ?string
    {
        return $this->gateName;
    }

    #[\Override]
    public function code(): string
    {
        return 'tool_denied';
    }
}

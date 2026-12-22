<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use RuntimeException;

/**
 * Every failure this package raises carries a stable, machine-readable code.
 *
 * The sentence is for a human and is explicitly OUTSIDE the contract: reword it
 * freely, but never change the code without meaning to. Branch on `code()`,
 * never on `getMessage()`.
 *
 * See prism-parity `docs/decisions/0004-error-codes.md`. Prism core does not do
 * this yet — that is finding F-1, filed rather than reached in and fixed.
 */
abstract class McpException extends RuntimeException
{
    protected ?string $serverName = null;

    protected ?string $toolName = null;

    /** The stable code. Never derived from the message. */
    abstract public function code(): string;

    /**
     * The configured server this failure concerns, for the application's own
     * logs. Not in the message: a failure on the call path becomes a tool error
     * the model reads, so the message carries fixed text, the code and numbers.
     */
    public function serverName(): ?string
    {
        return $this->serverName;
    }

    /** The tool's name on the server, for the application's own logs. */
    public function toolName(): ?string
    {
        return $this->toolName;
    }

    /** @return $this */
    protected function concerning(?string $server, ?string $tool = null): static
    {
        $this->serverName = $server;
        $this->toolName = $tool;

        return $this;
    }
}

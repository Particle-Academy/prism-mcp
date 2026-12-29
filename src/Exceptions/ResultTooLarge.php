<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * A stability failure before it is a security one.
 *
 * An unbounded tool result goes straight into the model's context. One server
 * answering with 400KB evicts the system prompt, and the run then fails
 * somewhere unrelated with an error naming a token count — three layers from the
 * thing the caller can act on. It is also unbounded cost: a remote party
 * choosing how many tokens you pay for.
 *
 * Refusing at the boundary fails where the fault is (pattern 07). Truncating
 * would be worse: the model would receive a sentence cut mid-word and treat it
 * as the whole answer, with nothing anywhere saying so.
 *
 * The model reads the message, so it says that the call has already run. The
 * setting to raise for a server that is legitimately this verbose is
 * `max_result_bytes`.
 */
class ResultTooLarge extends McpException implements HasMessageForModel
{
    public static function from(string $server, string $tool, int $bytes, int $limit): self
    {
        return (new self(sprintf(
            'The MCP tool returned %s bytes, over the %s-byte limit for its server. '
            .'Refused rather than truncated: a silently cut result reads as a complete one. '
            .'The call has already run, and what it changed stays changed. '
            .'If the tool only reads, ask it for less. Otherwise do not repeat the call.',
            number_format($bytes),
            number_format($limit),
        )))->concerning($server, $tool);
    }

    #[\Override]
    public function code(): string
    {
        return 'result_too_large';
    }
}

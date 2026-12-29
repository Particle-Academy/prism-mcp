<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

class ProtocolFailure extends McpException
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        string $message,
        public readonly ?int $rpcCode = null,
        public readonly ?array $data = null,
        public readonly ?string $rpcMessage = null,
    ) {
        parent::__construct($message);
    }

    public static function malformed(string $server, string $detail): self
    {
        return (new self(sprintf(
            'The MCP server sent something that is not a JSON-RPC 2.0 response: %s',
            $detail,
        )))->concerning($server);
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function rpcError(string $server, int $rpcCode, string $message, ?array $data = null): self
    {
        return (new self(
            sprintf('The MCP server returned JSON-RPC error %d.', $rpcCode),
            $rpcCode,
            $data,
            $message,
        ))->concerning($server);
    }

    /**
     * The same error, with the server's own message carried inside the frame
     * the result guard writes. The text outside the frame names only the code.
     * The model reads it when the server refused the parameters of the call,
     * and never otherwise.
     */
    public function framed(string $guardedMessage): self
    {
        $class = $this->rpcCode === ArgumentsRefused::RPC_CODE ? ArgumentsRefused::class : self::class;

        return (new $class(
            sprintf('The MCP server returned JSON-RPC error %d: %s', (int) $this->rpcCode, $guardedMessage),
            $this->rpcCode,
            $this->data,
            $this->rpcMessage,
        ))->concerning($this->serverName, $this->toolName);
    }

    #[\Override]
    public function code(): string
    {
        return 'protocol_failure';
    }
}

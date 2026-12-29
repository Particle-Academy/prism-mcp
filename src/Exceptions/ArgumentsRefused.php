<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * The server refused a tool call for its parameters: JSON-RPC error -32602.
 *
 * The model can choose other arguments, so it reads this one. Every other
 * protocol error is a plain ProtocolFailure, which goes to the application.
 * Made by ProtocolFailure::framed(), whose text is framed and cut.
 */
class ArgumentsRefused extends ProtocolFailure implements HasMessageForModel
{
    public const RPC_CODE = -32602;
}

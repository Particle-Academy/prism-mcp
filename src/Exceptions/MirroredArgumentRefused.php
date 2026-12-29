<?php

declare(strict_types=1);

namespace Prism\Mcp\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * The model's argument for a mirrored parameter does not have the declared
 * type. Raised during the call, so the model reads it. The other refusals of
 * MirroredParameterRefused are about the server's tool list, for the
 * application.
 */
class MirroredArgumentRefused extends MirroredParameterRefused implements HasMessageForModel {}

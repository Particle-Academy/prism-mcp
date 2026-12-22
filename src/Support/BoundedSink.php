<?php

declare(strict_types=1);

namespace Prism\Mcp\Support;

use RuntimeException;
use stdClass;

/**
 * Where the HTTP client writes a response body, and where it has to stop.
 *
 * The client writes the body here after decompressing it, piece by piece. The
 * piece that passes the limit is refused, which makes the client end the
 * transfer, so neither a long body nor a small compressed one that expands
 * reaches memory whole.
 *
 * A stream resource rather than an object, because Laravel's faked responses
 * write to the sink with fwrite().
 */
final class BoundedSink
{
    private const FILTER = 'prism-mcp.bounded-sink';

    /** @var resource */
    private $stream;

    /** Shared with the filter: `limit`, and the `bytes` offered so far. */
    private readonly stdClass $state;

    public function __construct(int $limit)
    {
        if (! in_array(self::FILTER, stream_get_filters(), true)) {
            stream_filter_register(self::FILTER, BoundedSinkFilter::class);
        }

        $stream = fopen('php://temp', 'w+');

        if ($stream === false) {
            throw new RuntimeException('No temporary stream could be opened.');
        }

        $this->stream = $stream;
        $this->state = (object) ['limit' => $limit, 'bytes' => 0];
        stream_filter_append($stream, self::FILTER, STREAM_FILTER_WRITE, $this->state);
    }

    /** @return resource */
    public function stream()
    {
        return $this->stream;
    }

    /** Bytes offered so far, the refused piece included. */
    public function bytes(): int
    {
        return $this->state->bytes;
    }

    public function exceeded(): bool
    {
        return $this->state->bytes > $this->state->limit;
    }

    /** Forget the body of a redirect. What it sent still counts. */
    public function discard(): void
    {
        ftruncate($this->stream, 0);
        rewind($this->stream);
    }
}

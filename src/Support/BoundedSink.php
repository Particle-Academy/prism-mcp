<?php

declare(strict_types=1);

namespace Prism\Mcp\Support;

use RuntimeException;
use stdClass;

/**
 * Where the HTTP client writes the response bodies of one call, and where it
 * has to stop.
 *
 * The client writes the body here after decompressing it, piece by piece. The
 * piece that passes the limit is refused, which makes the client end the
 * transfer, so neither a long body nor a small compressed one that expands
 * reaches memory whole.
 *
 * Each request gets a stream of its own. The client closes a stream when the
 * response that holds it is freed, and that of a redirect is freed while the
 * next answer is still to come. All of them count against the one limit.
 *
 * A stream resource rather than an object, because Laravel's faked responses
 * write to the sink with fwrite().
 */
final class BoundedSink
{
    private const FILTER = 'prism-mcp.bounded-sink';

    /** @var resource */
    private $stream;

    /** Shared with the filters: `limit`, and the `bytes` offered so far. */
    private readonly stdClass $state;

    public function __construct(int $limit)
    {
        if (! in_array(self::FILTER, stream_get_filters(), true)) {
            stream_filter_register(self::FILTER, BoundedSinkFilter::class);
        }

        $this->state = (object) ['limit' => $limit, 'bytes' => 0];
        $this->stream = $this->open();
    }

    /** @return resource An empty stream for one response. */
    public function open()
    {
        $stream = fopen('php://temp', 'w+');

        if ($stream === false) {
            throw new RuntimeException('No temporary stream could be opened.');
        }

        stream_filter_append($stream, self::FILTER, STREAM_FILTER_WRITE, $this->state);

        return $stream;
    }

    /** @return resource The stream of a client that is given only one. */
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

    /** Forget the body of a redirect in that one stream. What it sent still counts. */
    public function discard(): void
    {
        if (is_resource($this->stream)) {
            ftruncate($this->stream, 0);
            rewind($this->stream);
        }
    }
}

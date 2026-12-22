<?php

declare(strict_types=1);

namespace Prism\Mcp\Support;

use WeakReference;

/**
 * A path at which every opening is a new, empty stream of one BoundedSink.
 *
 * An HTTP handler the application set is its own code: nothing can be put in
 * front of each request it sends. The HTTP client opens a path once for every
 * request, so a redirect the handler follows and an attempt it repeats each
 * get a stream of their own, and all of them count against the one limit.
 *
 * The method names are PHP's, see streamWrapper in its manual.
 *
 * @internal
 */
final class BoundedSinkPath
{
    private const SCHEME = 'prism-mcp-sink';

    /** @var array<string, WeakReference<BoundedSink>> */
    private static array $sinks = [];

    /** @var resource|null Set by PHP. */
    public $context;

    /** @var resource */
    private $stream;

    public static function of(BoundedSink $sink): string
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }

        $id = bin2hex(random_bytes(8));
        self::$sinks = array_filter(self::$sinks, static fn (WeakReference $held): bool => $held->get() !== null);
        self::$sinks[$id] = WeakReference::create($sink);

        return self::SCHEME."://{$id}/body";
    }

    public function stream_open(string $path): bool
    {
        $sink = (self::$sinks[explode('/', $path)[2]] ?? null)?->get();

        if ($sink === null) {
            return false;
        }

        $this->stream = $sink->open();

        return true;
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->stream, $data);
    }

    public function stream_read(int $length): string|false
    {
        return fread($this->stream, max(1, $length));
    }

    public function stream_eof(): bool
    {
        return feof($this->stream);
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->stream);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->stream, $offset, $whence) === 0;
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->stream);
    }

    /**
     * The HTTP client writes only to a path in a directory that exists.
     *
     * @return array{mode: int}
     */
    public function url_stat(): array
    {
        return ['mode' => 0040755];
    }
}

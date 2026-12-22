<?php

declare(strict_types=1);

namespace Prism\Mcp\Support;

use php_user_filter;

/**
 * Counts what is written to a BoundedSink and refuses the piece that passes
 * its limit. `$params` is the state it shares with the sink.
 *
 * @internal
 */
final class BoundedSinkFilter extends php_user_filter
{
    /**
     * @param  resource  $in
     * @param  resource  $out
     * @param  int  $consumed
     */
    #[\Override]
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        $passed = PSFS_FEED_ME;

        while ($bucket = stream_bucket_make_writeable($in)) {
            $this->params->bytes += strlen($bucket->data);

            if ($this->params->bytes > $this->params->limit) {
                return PSFS_ERR_FATAL;
            }

            $consumed += strlen($bucket->data);
            stream_bucket_append($out, $bucket);
            $passed = PSFS_PASS_ON;
        }

        return $passed;
    }
}

<?php

declare(strict_types=1);

namespace Prism\Mcp\Support;

use php_user_filter;

/**
 * Counts what is written to a BoundedSink and refuses the piece that passes
 * its limit. `$params['state']` is the object it shares with the sink and with
 * the filters of the call's other streams.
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
        $state = $this->params['state'];

        while ($bucket = stream_bucket_make_writeable($in)) {
            $state->bytes += strlen($bucket->data);

            if ($state->bytes > $state->limit) {
                return PSFS_ERR_FATAL;
            }

            $consumed += strlen($bucket->data);
            stream_bucket_append($out, $bucket);
            $passed = PSFS_PASS_ON;
        }

        return $passed;
    }
}

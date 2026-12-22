<?php

declare(strict_types=1);

use Prism\Mcp\Support\BoundedSink;
use Prism\Mcp\Support\BoundedSinkPath;

/** What opening the path gives: a stream, or false. PHP's warning is not of interest here. */
function openedPath(string $path): mixed
{
    set_error_handler(static fn (): bool => true);

    try {
        return fopen($path, 'w+');
    } finally {
        restore_error_handler();
    }
}

it('opens nothing once the call it was made for has ended', function (): void {
    $sink = new BoundedSink(10);
    $path = BoundedSinkPath::of($sink);

    expect(openedPath($path))->toBeResource();

    unset($sink);

    expect(openedPath($path))->toBeFalse();
});

it('never gives one call the stream or the count of another', function (): void {
    $first = new BoundedSink(10);
    $second = new BoundedSink(10);
    $ended = new BoundedSink(10);
    [$one, $two, $gone] = array_map(BoundedSinkPath::of(...), [$first, $second, $ended]);
    unset($ended);
    // Made after another one was freed, which PHP may give the same number.
    $later = new BoundedSink(10);
    $three = BoundedSinkPath::of($later);
    [$a, $b, $c] = array_map(openedPath(...), [$one, $two, $three]);

    fwrite($a, 'first');
    fwrite($b, 'second!');
    rewind($a);
    rewind($b);

    expect(stream_get_contents($a))->toBe('first')
        ->and(stream_get_contents($b))->toBe('second!')
        ->and(stream_get_contents($c))->toBe('')
        ->and([$first->bytes(), $second->bytes(), $later->bytes()])->toBe([5, 7, 0])
        ->and(array_unique([$one, $two, $gone, $three]))->toHaveCount(4)
        ->and(openedPath($gone))->toBeFalse();
});

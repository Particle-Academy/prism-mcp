<?php

declare(strict_types=1);

namespace Prism\Mcp\Transport;

use Closure;
use Stringable;
use Throwable;

/**
 * Redirect handling for requests that carry caller-configured headers.
 *
 * A redirect is followed only when it keeps the scheme, host and effective
 * port of the URL the caller configured. Anything else is refused before the
 * next request is sent, so the other server receives nothing. The HTTP
 * client's own redirect handling drops `Authorization` and `Cookie` on a
 * cross-origin hop but re-sends every other header, and a caller's headers are
 * not a list this package can know in advance.
 *
 * Every hop is checked against the configured origin rather than the previous
 * hop, which is the same answer when each hop must match, and needs nothing
 * from the request objects.
 */
final class SameOriginRedirects
{
    /** The most hops followed, whatever the application allows. */
    public const MAX_HOPS = 5;

    /** curl's number for it, written out so that ext-curl is not required. */
    private const CURLOPT_FOLLOWLOCATION = 52;

    /**
     * @param  Closure(): Throwable  $refusal  what to throw when the origin changes
     * @param  int  $max  the most hops to follow; see hopLimit()
     * @param  mixed  $hook  the application's own on_redirect, called only for a hop that passed the origin check
     * @return array{allow_redirects: array{max: int, on_redirect: Closure}}
     */
    public static function options(string $url, Closure $refusal, int $max = self::MAX_HOPS, mixed $hook = null): array
    {
        $origin = self::origin($url);
        $max = max(1, min($max, self::MAX_HOPS));

        return ['allow_redirects' => [
            'max' => $max,
            'on_redirect' => static function (mixed $request, mixed $response, Stringable $next) use ($origin, $refusal, $hook): void {
                if ($origin === null || self::origin((string) $next) !== $origin) {
                    throw $refusal();
                }

                if (is_callable($hook)) {
                    $hook($request, $response, $next);
                }
            },
        ]];
    }

    /**
     * The option that has curl or PHP's stream wrapper follow redirects by
     * itself, or null when none does. Neither the origin nor the number of hops
     * could be checked then. Always null from Guzzle 8 on, which refuses both
     * options itself.
     *
     * Only what the options say: one that a middleware sets later is not in
     * them.
     *
     * @param  array<array-key, mixed>  $options  the request's options over the client's defaults
     * @param  int  $guzzle  the major version of Guzzle that is installed
     */
    public static function followedByHandler(array $options, int $guzzle): ?string
    {
        if ($guzzle >= 8) {
            return null;
        }

        $curl = $options['curl'] ?? null;
        if (is_array($curl) && (bool) ($curl[self::CURLOPT_FOLLOWLOCATION] ?? false)) {
            return 'CURLOPT_FOLLOWLOCATION';
        }

        $context = $options['stream_context'] ?? null;
        $http = is_array($context) ? ($context['http'] ?? null) : null;

        return is_array($http) && (bool) ($http['follow_location'] ?? false)
            ? 'stream_context.http.follow_location'
            : null;
    }

    /**
     * How many hops an `allow_redirects` setting allows, or null when it
     * allows none. One definition, kept identical in prism-mcp,
     * prism-human-plus and prism-browser.
     *
     * `true` is the default of five; any other value that is not an array is
     * off; an empty array is off; an array without `max` takes the default. A
     * `max` counts when it is a whole number of 1 or more, written as an integer
     * or as digits, and is off otherwise, also where Guzzle 7 would follow
     * (`true`, a text, a fraction such as 2.5). The result is never above five.
     */
    public static function hopLimit(mixed $setting): ?int
    {
        if ($setting === true) {
            return self::MAX_HOPS;
        }

        if (! is_array($setting) || $setting === []) {
            return null;
        }

        if (! array_key_exists('max', $setting)) {
            return self::MAX_HOPS;
        }

        $max = $setting['max'];

        if (is_string($max) && preg_match('/^[0-9]+$/D', $max) === 1) {
            $max = (int) $max;
        }

        if (! is_int($max) || $max < 1) {
            return null;
        }

        return min($max, self::MAX_HOPS);
    }

    /**
     * `scheme://host:port`, with the port made explicit, or null when one of the
     * three is not known.
     */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };

        return $port === null ? null : $scheme.'://'.strtolower($parts['host']).':'.$port;
    }
}

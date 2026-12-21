# Changelog

## 0.3.1

Changes that can affect a working application:

- **A redirect to another origin is refused.** A redirect is followed only while
  the scheme, host and port stay the same as the configured URL, for at most
  five hops. A server that answers with any other redirect now raises
  `TransportFailure`, and the other server receives nothing. Before, it received
  configured headers such as `X-Api-Key`. This includes a redirect from http to
  https on the same host: enter the https address.
- **Every configured header is part of the cache key for a tool list.** Before, a
  header such as `X-Tenant-Secret` was not, and values outside UTF-8 counted as
  equal, so a connection could be given the tool list of one with other
  credentials. Its calls still went out with its own credentials. Tool lists are
  fetched once more after the upgrade. A header whose value changes per request,
  such as a request id, means the list is fetched each time: add that one with
  Laravel's `Http::globalRequestMiddleware()` instead, which is not part of the
  key.
- Spaces, tabs and line breaks at the ends of a header value that is a string are
  cut. A value with any other character the HTTP client refuses raises
  `InvalidRequestHeader` (code `invalid_request_header`, extends
  `TransportFailure`) before a request is made. A `withToken()` token may hold
  printable ASCII and tabs only; before, one with a character such as `é` was
  sent. The message names the header, not its value.
- A connection made with `client($url)` whose host cannot be read is named after a
  hash of the URL. Before, its name was the whole URL, password and query string
  included. The name is part of messages, cache keys and tool names.
- What is thrown while a request is sent reaches the application as a
  `TransportFailure` or `ServerTimedOut` with a fixed message. That includes an
  exception from the application's own HTTP middleware or `on_redirect` hook, and
  the HTTP client's own when it is set to throw on an error status. Laravel's
  `StrayRequestException` is passed on as it is.
- `getPrevious()` on these exceptions is now null, and the message of a failed
  connection no longer gives the HTTP client's reason: that text ended with the
  configured URL. `TransportFailure::unreachable()` still takes
  `$detail` and `$previous`, and does not use them.
- A 3xx answer that is not followed raises `TransportFailure`. Before, with
  redirects turned off, its body was read as the answer.
- The application's `allow_redirects` setting is read the way the HTTP client
  reads it and never widened: any value that is not `true` or an array, an
  empty array, and a `max` that is not a positive whole number all mean no
  redirect is followed. A `max` below five is kept, and an application
  `on_redirect` hook still runs for hops that stay on the configured origin.

Documentation:

- README: credentials belong in headers, not the query string, because
  Laravel's `ConnectionFailed` event carries the URL.

## 0.3.0

- **Breaking:** an explicitly present `isError: null` now reports tool failure.
  Only an absent field or literal `false` reports success. Every other present
  value continues to fail closed. Error output still passes through all result
  guards before `RemoteTool` raises `ToolCallFailed`.
- Trust policy, result caps, omission markers, logging and diagnostics are
  unchanged. This aligns the presence-aware classification with the TypeScript
  and Python MCP ports.

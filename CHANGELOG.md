# Changelog

## 0.3.1

- **A redirect to another origin is refused.** A redirect is followed only while
  the scheme, host and port stay the same as the configured URL, for at most
  five hops. A server that answers with any other redirect now raises
  `TransportFailure`, and the other server receives nothing. If a server you use
  redirects to another host, scheme or port, configure the final URL.
- Spaces, tabs and line breaks at the ends of a header value are cut. A value
  with any other character the HTTP client refuses raises `InvalidRequestHeader`
  (code `invalid_request_header`, extends `TransportFailure`) before a request is
  made; a `withToken()` token may hold printable ASCII and tabs only. The message
  names the header, not its value.
- What the HTTP client throws while sending reaches the application as a
  `TransportFailure` or `ServerTimedOut` with a fixed message.
- `TransportFailure::exchange()` no longer chains the HTTP client's exception
  and takes only the server label. That exception's message can carry the
  configured URL with its password and query string, or a rejected header value
  such as a bearer token ending in a newline.
- The application's `allow_redirects` setting is read the way the HTTP client
  reads it and never widened: any value that is not `true` or an array, an
  empty array, and a `max` that is not a positive whole number all mean no
  redirect is followed. A `max` below five is kept, and an application
  `on_redirect` hook still runs for hops that stay on the configured origin.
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

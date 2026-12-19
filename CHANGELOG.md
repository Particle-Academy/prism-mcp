# Changelog

## Unreleased

- Server-chosen values in the result frame header are now escaped. `&`, `<`,
  `>`, `"` and `'` become entities, control and line-separator characters become
  numeric references, and text that is not well-formed UTF-8 becomes U+FFFD.
  The rule is the same, byte for byte, in prism-mcp-ts and prism-mcp-py.
  Ordinary tool and server names produce the same header as before. The
  bidirectional controls U+061C, U+200E, U+200F, U+202A-U+202E and
  U+2066-U+2069 become numeric references too, as do tab and line feed.
- **Behavior change:** the server's text in the result frame body is escaped.
  `&`, `<` and `>` become `&amp;`, `&lt;` and `&gt;`; carriage return, NUL and
  every other control character except tab and line feed, U+007F-U+009F,
  U+2028, U+2029 and the bidirectional controls become numeric references.
  Tab and line feed are kept, so multi-line text stays multi-line, and quotes
  are kept. Text that is not well-formed UTF-8 becomes U+FFFD, one per maximal
  subpart, in the body and the header alike, before error text is capped. A
  consumer filter receives the server's text unescaped, and what it returns is
  made well-formed and escaped. The rule is the same in prism-mcp-ts and
  prism-mcp-py.
- A failure during a tool call reaches the model as fixed text, its numbers and
  the frame only. The messages of `ToolCallFailed`, `ToolDenied`,
  `ResultTooLarge`, `ProtocolFailure`, `TransportFailure`, `ServerTimedOut` and
  the call-time `MirroredParameterRefused` name no server, tool, gate or
  header. A server's JSON-RPC error message on a tool call reaches the model
  inside the escaped frame, after `The MCP server returned JSON-RPC error
  <code>:`. The names are on the exception for the application's own logs:
  `serverName()` and `toolName()` on every `McpException`, `gateName()` on
  `ToolDenied`, and `rpcMessage` on `ProtocolFailure`. Codes and factory
  signatures are unchanged; code that matched message text needs updating.
- Error text a server returns from a tool call, as an error result or as a
  JSON-RPC error message, is framed with at most 2048 UTF-8 bytes of it, cut on
  a whole character and followed by `[truncated]` when longer. The bytes are
  counted after the text is made well-formed and before it is escaped.
  `ResultGuard::errorText()` applies the rule.
  An error result over `max_result_bytes` is framed under this rule; a
  successful result over the limit is refused with
  `ResultTooLarge`. `ResultGuard::guard()` takes `isError: true` for error text.
- A mirrored integer parameter accepts a finite whole number given as a float,
  within 2^53, and sends its integer text (`3.0` is sent as `3`, `-0.0` as
  `0`). Fractions, NaN, infinities, booleans and larger floats are refused.
- A server given by URL (`PrismMcp::client($url)`) is labelled with its
  `name` option when that is a non-empty string, and otherwise with the URL's
  host alone, or `mcp` when there is no host. The label never carries the
  URL's user, password, query or fragment.
- Transport errors never carry the configured URL's credentials or rejected
  header values. `TransportFailure::exchange()` takes only the server label.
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

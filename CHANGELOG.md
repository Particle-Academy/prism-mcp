# Changelog

## 0.4.0

**Breaking** changes, each of which can affect a working application:

- **Prism 0.157 or a later 0.x is required.** Update both together with
  `composer update particle-academy/prism particle-academy/prism-mcp -W`.
- **The model no longer reads every failure.** It reads the message when the gate
  refused the call, when an argument has the wrong type for a request header, when the
  server refused the parameters (JSON-RPC error -32602), when the tool answered with
  `isError`, and when a result is over `max_result_bytes`. For every other failure, such
  as a timeout, an HTTP status or another JSON-RPC error, the model reads a fixed text,
  and the exception goes to your application's exception handler. A server that wants
  the model to read a reason sends it as a result with `isError`.

Also changed:

- `ResultTooLarge` now says that the call has already run. Before, the model could take
  it for a call that did not run. The hint to raise `max_result_bytes` is no longer in
  the message; it is in the README.
- New exceptions `ArgumentsRefused`, a `ProtocolFailure`, and `MirroredArgumentRefused`,
  a `MirroredParameterRefused`, with the same codes as before. Code that catches the old
  classes still works. Code that compares the class name exactly has to know the new
  ones.
- An exception of your own gate, filter or `Transport` class reaches the model only if
  its class has Prism's `HasMessageForModel`. Before, the model read its message.

## 0.3.1

If a server you configured may have redirected to another address, replace the keys you send in its headers. 0.3.0 followed such a redirect and sent headers such as `X-Api-Key` there.

**Breaking** changes, each of which can affect a working application:

- **A pin that is null, empty, not text or the digest of the empty text is refused, and
  so is a gate that is not a name.** A pin that is null, empty or not text, as an unset
  environment value leaves it, raises `ServerNotConfigured` before any request. Spaces,
  tabs and line breaks alone count as empty. Before, a null pin, or a configured one
  that was not text, was dropped and the tool was offered unpinned. A `gate` that is
  not a name raises the same; before, every call was allowed. A pin for a tool whose
  name is a number, given to `pinning()`, now holds.
- A pin applies only to a tool with exactly that name, upper and lower case included.
  A pin whose name matches no trusted tool is not reported, so check the spelling: the
  block `prism-mcp:pins` prints for pasting holds each tool's exact name. When you
  trust every tool, a server can offer the same tool under another name, and the pin
  does not cover that one. Trust and pins are checked when `tools()` takes the tool
  list, not again when a tool is called; the gate is asked at each call.
- **A guard of your own has to accept `$isError`.** A subclass of `ResultGuard` that
  overrides `guard()` with the parameters of 0.3.0 is a fatal error when PHP loads the
  class. Write
  `public function guard(string $server, string $tool, string $text, bool $isError = false): string`
  and pass `$isError` on to `parent::guard()`. Without that, error text is not cut and
  is refused over `max_result_bytes`. A filter set with `filteringResults()` needs no
  change.
- **Pins stay when trust is declared after them.** `trusting()` and
  `trustingEveryTool()` keep the pins already set, in the configuration or with
  `pinning()`. Before, they dropped them, so a connection built in that order had no
  pin. If yours is, check its pins against the definitions the server offers now. A
  configured pin that is null, empty or not text is refused there too, with
  `ServerNotConfigured`.
- **A cached tool list gives the same definitions as a fetched one.** The list is stored
  as JSON text. Before, with `serializable_classes` set to `false` in
  `config/cache.php`, as a new Laravel 13 application has it, an empty object in a
  schema came back from the cache as another value. The tool then had another digest,
  or `tools()` raised `ProtocolFailure`. If you use that setting, take your pins again
  with `prism-mcp:pins` and read the definitions: a pin taken from a cached list no
  longer matches. Pins taken from a fetched list stay valid. A list stored by an
  earlier release is fetched again, and a list with a number that JSON cannot hold is
  fetched each time.
- **Two tools are never offered under one name.** If joining and shortening server
  and tool names gives two tools the same name, `tools()` raises
  `ServerNotConfigured`. Give one server another name, or trust only one of the tools.
- A tool whose definition cannot be encoded as JSON, such as one with a number out
  of range, is refused, pinned or not: `tools()` throws `ProtocolFailure`, which
  names the tool, and returns none of the tools. The digest of the empty text is
  refused as a pin. All other digests are unchanged.
- `prism-mcp:pins` prints each tool name as a PHP string that holds exactly that
  name. Control, format, private-use and unassigned characters, U+2028 and U+2029
  are written as escapes.
- The 8 MB response limit is counted while the response is read, after
  decompression, and the transfer ends there. The limit covers one call as a whole:
  the bodies of redirects, and of every attempt when your own HTTP middleware sends
  the request again, count together.
- **How much a server may send in one call can be set**, with `max_response_bytes` in
  the defaults or on a server, or with `withMaxResponseBytes()`. Without it, the limit
  stays 8 MB. A value that is not a whole number of 1 or more raises
  `ServerNotConfigured` before any request.
- In `$options['sink']`, a handler set in the request options and your global
  middleware find a path, as text; a handler set with `setHandler()` finds a
  stream. 0.3.0 set none. Pass the options on unchanged. If your handler does not
  write the answer there, the size limit is checked only after the whole answer has
  been read. A `sink` in `Http::globalOptions()` is replaced, so the answer is no
  longer written to it.
- Anything thrown while a request is sent, `TypeError` included, is a
  `TransportFailure`. A timeout is recognised by its cURL error, not by words in the
  message.
- **A redirect to another origin is refused.** A redirect is followed only while
  the scheme, host and port stay the same as the configured URL, for at most
  five hops. A server that answers with any other redirect now raises
  `TransportFailure`, and the other server receives nothing. Before, it received
  configured headers such as `X-Api-Key`. This includes a redirect from http to
  https on the same host: enter the https address. Redirects your own HTTP handler
  or middleware follows by itself are not checked.
- **With Guzzle 7, an HTTP client set to follow redirects by itself is refused.**
  When `CURLOPT_FOLLOWLOCATION` in the `curl` option, or `follow_location` under
  `http` in the `stream_context` option, is on, in `Http::globalOptions()` or in the
  defaults of a client of your own, every call raises `RedirectOptionRefused` (code
  `redirect_option_refused`, extends `TransportFailure`) before anything is sent.
  Before, such a redirect was followed to any address, with the headers you
  configured. Use `allow_redirects` instead, or set the option only on the requests
  that need it. An option that a middleware sets, or that a client does not show,
  can't be checked.
- **Every configured header is part of the cache key for a tool list.** Before, a
  header such as `X-Tenant-Secret` was not, and values outside UTF-8 counted as
  equal, so a connection could be given the tool list of one with other
  credentials. Its calls still went out with its own credentials. The tool lists
  of connections with headers are fetched once more after the upgrade. A header whose value changes per request,
  such as a request id, means the list is fetched each time: add that one with
  Laravel's `Http::globalRequestMiddleware()` instead, which is not part of the
  key. Never add a credential or a tenant header there.
- Spaces, tabs and line breaks at the ends of a header value that is a string are
  cut. A value with an ASCII control character other than a tab, such as a line
  break inside it, raises `InvalidRequestHeader` (code `invalid_request_header`,
  extends `TransportFailure`) before a request is made. The message names neither
  the server nor the header, which are on `serverName()` and `headerName()`; the
  value is nowhere.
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
  subpart, in the body and the header alike. A consumer
  filter receives the server's text unescaped, and what it returns is made well-formed
  and escaped. The rule is the same in prism-mcp-ts and
  prism-mcp-py.
- A failure this package raises during a tool call reaches the model as fixed text, its
  numbers and the frame only. The messages of `ToolCallFailed`, `ToolDenied`,
  `ResultTooLarge`, `ProtocolFailure`, `TransportFailure`, `ServerTimedOut` and
  the call-time `MirroredParameterRefused` name no server, tool, gate or
  header. A server's JSON-RPC error message on a tool call reaches the model
  inside the escaped frame, after `The MCP server returned JSON-RPC error
  <code>:`. The names are on the exception for the application's own logs:
  `serverName()` and `toolName()` on every `McpException`, `gateName()` on
  `ToolDenied`, and `rpcMessage` on `ProtocolFailure`. Codes and factory
  signatures are unchanged; code that matched message text needs updating.
  What your own gate, filter or `Transport` class throws is passed on unchanged, and by
  default Prism gives its message to the model.
- The client now reports version 0.3.1 to servers; 0.1.0 to 0.3.0 all reported
  0.1.0. A published config file keeps its own value.
- guzzlehttp/guzzle is a declared requirement; Laravel already installs it.
- The error for a server that speaks another protocol revision shows only values in
  the form of a revision. The server's full list is on the exception, as the server
  sent it.
- Error text a server returns from a tool call, as an error result or as a
  JSON-RPC error message, is framed with at most 2048 UTF-8 bytes of it, cut on
  a whole character and followed by `[truncated]` when longer. A consumer filter
  gets the whole error text first, also over `max_result_bytes`; what it returns is
  made well-formed, then cut, then escaped. `max_response_bytes` bounds how long the
  text is that the filter gets. With `frame_results` off, error text is cut too.
  `ResultGuard::errorText()` applies the rule.
  An error result over `max_result_bytes` is framed under this rule; a
  successful result over the limit is refused with
  `ResultTooLarge`. `ResultGuard::guard()` takes `isError: true` for error text.
- The limit for a result (`max_result_bytes`) counts the text before it is escaped, so
  the model can read more than the limit: 262,144 times `&` arrives as 1,311,189 bytes
  with its frame, when the server and the tool name have one letter each. Before, it
  was 262,613.
- A mirrored integer parameter accepts a finite whole number given as a float,
  within 2^53, and sends its integer text (`3.0` is sent as `3`, `-0.0` as
  `0`). Fractions, NaN, infinities, booleans and larger floats are refused.
- The table, the errors and the warnings of `prism-mcp:pins` show console tags in a
  server's text as text.
- The table and the warnings of `prism-mcp:pins` show a tool name with a quote, a
  backslash, a hidden character, or a space that is easily missed as a quoted string,
  with hidden characters and such spaces written as escapes. In a description,
  control and format characters, tag characters and U+E0100 to U+E01EF are written as
  escapes too, except U+200D and line breaks. Before, control and format characters
  were left out of both. This does not cover every character that can go unseen.
- A mirrored parameter whose header name is a number, such as `12`, is sent.
  Before, a call with it failed and nothing was sent.
- An event stream is read one line at a time, so one of many empty lines no longer takes
  many times its size in memory.
- A server given by URL (`PrismMcp::client($url)`) is labelled with its
  `name` option when that is a non-empty string, and otherwise with the URL's
  host alone, or `mcp` when there is no host. The label never carries the
  URL's user, password, query or fragment.
- An `allow_redirects` in `Http::globalOptions()` is kept and never widened. A value
  that is neither `true` nor an array, an empty array, and a `max` that is not a
  whole number of 1 or more, written as an integer or as digits, all mean no
  redirect is followed. Before, the HTTP client raised its own exception for some of
  these. With Guzzle 7 it followed redirects when `max` was a fraction such as 2.5,
  and without a limit when it was `true` or a text such as `'abc'`. A `max` below
  five is kept, and an `on_redirect` hook that can be called still runs for hops that
  stay on the configured origin. Without a setting there, the one of a client of your
  own is kept by the same rules, if its `getConfig()` returns it. If it does not, up to
  five redirects on the configured origin are followed, also when that client turned
  them off.

Documentation:

- README: credentials belong in headers, not the query string, because
  Laravel's `ConnectionFailed` event carries the URL.

Known limits:

- The response limit does not bound the memory: decoding an answer needs more than its
  bytes. A process with 128 MB can end on an answer that is inside the 8 MB. A lower
  `max_response_bytes` does not prevent that: a tool list can come in up to 100 pages,
  the limit counts each page by itself, and their memory adds up. The README has
  measured numbers.
- With Guzzle 8, a `handler` in the options of Laravel's HTTP client, for example in `Http::globalOptions()`, makes every call fail before anything is sent, as it did in 0.3.0: Guzzle 8 does not accept that option. With Guzzle 7 it works. On Guzzle 8, use no handler of your own, global middleware, or `setHandler()` in your own HTTP client factory.

## 0.3.0

- **Breaking:** an explicitly present `isError: null` now reports tool failure.
  Only an absent field or literal `false` reports success. Every other present
  value continues to fail closed. Error output still passes through all result
  guards before `RemoteTool` raises `ToolCallFailed`.
- Trust policy, result caps, omission markers, logging and diagnostics are
  unchanged. This aligns the presence-aware classification with the TypeScript
  and Python MCP ports.

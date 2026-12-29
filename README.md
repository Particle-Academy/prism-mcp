# prism-mcp

**Model Context Protocol for Prism.** Tools from a server you do not own, offered
to your model as ordinary Prism tools — across a trust boundary you can see.

```php
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\Prism;

$tools = PrismMcp::server('github')->tools();

Prism::text()
    ->using('anthropic', 'claude-sonnet-5-5')
    ->withTools($tools)
    ->withPrompt('Which of our open PRs touch the billing module?')
    ->asText();
```

> **Status: first slice.** The client, over Streamable HTTP, speaking MCP
> revision `2026-07-28`. What is deliberately not here yet is listed under
> [Deferred](#deferred) — as a plan, not an oversight.

This package follows the Prism model. The model is described **once**, in
[`prism-parity/docs/patterns/`](https://github.com/Particle-Academy/prism-parity/tree/main/docs/patterns),
and the decisions binding every package in the ecosystem live in
[`docs/decisions/`](https://github.com/Particle-Academy/prism-parity/tree/main/docs/decisions).
Nothing here restates them, because restated documentation drifts exactly like
restated code and nothing tests prose.

> **Working on this package?** Read **[`AGENTS.md`](AGENTS.md)** first — the boundary
> this package has to hold, the gates that must be green, and the traps that have
> already caught someone.
> `@link AGENTS.md`

---

## The trust boundary

**This is the section to read. Everything else in this package is plumbing.**

### What you are actually trusting

When you connect to an MCP server, you are not fetching data. You are letting a
third party **write into your model's instructions**, and then letting your model
**act on what they write back**.

Concretely, all of the following are authored by whoever operates that server,
and all of them reach the model as text it treats as authoritative:

| Surface | When it arrives | What it can do |
|---|---|---|
| Tool **name** | discovery | Shape what the model thinks the tool is for |
| Tool **description** | discovery | Arbitrary instructions, read every turn |
| **Parameter** names and descriptions | discovery | The same, once per parameter |
| **Enum values** in the input schema | discovery | The same again, and rarely reviewed |
| Tool **annotations** | discovery | Claims about safety that may simply be false |
| Tool **results** | every call | Instructions delivered mid-run, pre-framed as trusted output |

Two properties make this different from every other untrusted input a Laravel
application already handles well.

**It is instructions, not data.** You escape user input before it reaches HTML
and bind it before it reaches SQL. There is no equivalent escape for text that
reaches a language model, because instruction and data are the same channel.
The MCP specification says so itself: *"descriptions of tool behavior such as
annotations should be considered untrusted, unless obtained from a trusted
server."*

**It can change under you.** A tool your application wrote changes when someone
deploys. A tool a third party publishes changes whenever they like, between two
calls, with nothing on your side to notice. A server can publish a benign
`search` tool, wait to be adopted, and then rewrite its description. The MCP
security literature calls that a rug pull, and no amount of reviewing the tool
once prevents it.

And what an injected instruction can reach is not limited to that server. Once
the model is following it, every **other** tool in the same run is available —
your own database tools, your own mail tools. A compromised MCP server is a
foothold in the whole tool set, not just in its own.

### What this package does about it

Four things, in order of how much they actually buy. This ordering is deliberate,
and the honesty about the last one matters as much as the first.

#### 1. Nothing reaches the model until you say so

**A server with no trust declaration refuses**, and it refuses *before any
request is sent* — so a misconfigured application never even tells the server it
has an audience.

```php
// config/prism-mcp.php
'github' => [
    'url' => env('MCP_GITHUB_URL'),
    'trust' => [
        'tools' => ['search_repositories', 'get_file_contents'],
    ],
],
```

Or, when you genuinely accept whatever that server publishes today and publishes
next week — reasonable for a server you operate yourself:

```php
'trust' => ['tools' => '*'],
```

There is no way to skip this. `PrismMcp::client('https://…/mcp')->tools()` — the
ad-hoc form people reach for when trying a server out — refuses just as firmly,
because exempting the exploratory path puts the hole exactly where the
exploration happens.

An **empty** allowlist is a separate, louder refusal from a **missing** one. An
empty one looks configured and silently hands the model zero tools, and a run
with no tools reads as *the model choosing not to use any* — which is precisely
the failure mode Prism core's Perplexity `withTools()` incident taught this
ecosystem to refuse rather than tolerate.

#### 2. Pin a definition and a rewrite is refused, not obeyed

Opt-in, per tool. Record the digest of a definition you have actually read:

```php
'trust' => [
    'tools' => ['search_repositories'],
    'pins' => ['search_repositories' => 'sha256:…'],
],
```

```bash
php artisan prism-mcp:pins github
```

It prints a digest per tool and a `trust` block ready to paste, and it reads the
definitions **without offering anything to a model** — you run it precisely
BEFORE the tools are trusted, in order to decide what to trust. So it works
against a server with no trust declaration at all, which every other path in
this package refuses.

`--tool=name` narrows it, `--json` makes it scriptable, and a name the server
does not publish is reported rather than quietly dropped: returning fewer rows
than were asked for is how somebody pins three of four tools and believes they
pinned four.

Names and descriptions are written by the party you are inspecting, and a terminal
renders ANSI escapes — the output of a command whose whole job is *look at this
before you trust it* must not be paintable by whoever is being looked at. So console
tags in them stay text, and hidden characters are written out as escapes such as
`\u{200B}`. In the table and the warnings, a tool name with a quote, a backslash, a
hidden character, or a space that is easily missed is shown as a quoted string. In a
description, control and format characters, tag characters and U+E0100 to U+E01EF
are written out; U+200D and U+FE00 to U+FE0F, which emoji use, are printed as they
are, and line breaks are left out. This does not cover every character that can go
unseen. The table shows the first 60 columns of a description.

The digest covers name, title, description and input schema — everything the
model will read. It deliberately excludes annotations, which the spec already
tells clients to distrust, and it sorts keys recursively so a server reordering
its JSON does not read as a rewritten tool.

A pin applies only to a tool with exactly that name, upper and lower case included.
A pin whose name matches no trusted tool is not reported, so check the spelling: the
block `prism-mcp:pins` prints for pasting holds each tool's exact name. With
`trustingEveryTool()`, or `'tools' => '*'`, a server can offer the same tool under
another name, and the pin does not cover that one.

Trust and pins are checked when `tools()` takes the tool list, not again when a tool
is called; the gate is asked at each call.

A pin is refused before any request when it is null, empty or not text, as an unset
environment value leaves it, or the digest of the empty text, which earlier releases
printed for a definition they could not encode. Spaces, tabs and line breaks alone
count as empty. A definition that cannot be encoded has no digest, so a trusted tool
with one is refused, pinned or not: `tools()` raises `ProtocolFailure`. The `gate` key follows the same rule: anything but a name or
null is refused.

This is the one defence against a rug pull that actually holds, because it does
not depend on recognising malice — only on noticing change.

> **Every digest this package produces CHANGED on 2026-09-04. Recompute any pin
> recorded before that date.**
>
> An empty map inside a tool definition used to be digested as `[]`, because PHP
> has one array type and an empty JSON object decodes to the same value as an
> empty JSON array. Every other language digests it as `{}`, so a pin computed
> here refused the same tool in a TypeScript or Python client — and a pin
> refusing a tool you trust is indistinguishable from the rug pull it exists to
> catch. `tools/list` is now decoded keeping the two apart, so the digest is the
> same value in all three implementations.
>
> **What it looks like if you skip this:** `prism-mcp:pins` prints a digest that
> does not match the one in your config, and the tool is refused with
> `tool_definition_changed`. That is the safe direction — nothing reaches the
> model — but it is the same message a real rewrite produces. Re-run
> `php artisan prism-mcp:pins <server>`, **read the descriptions again**, and
> paste the new block. Do not delete the pins.

An empty `inputSchema` — absent, or sent as `{}` — digests as `{}` either way. A
server that starts emitting a field it used to leave out has not rewritten its
tool, and a pin that broke on that would teach operators to remove pins. An
empty `required` list stays a list, because it is one.

#### 3. Results are bounded, framed, and filterable

The discussion around MCP focuses on tool *descriptions*. The **result** path is
worse and gets less attention: a description is read once at discovery, while a
result arrives mid-run, already framed as the trusted output of a tool the model
itself chose to call.

- **Bounded.** Over `max_result_bytes` (256 KB by default) the call is
  **refused, not truncated**. A silently cut result reads to a model as a
  complete one. This is the piece that carries the most weight, and it is a
  stability and cost property before it is a security one — an unbounded result
  evicts your system prompt and lets a remote party choose how many tokens you
  pay for. The limit counts the text before it is escaped, so the model can read
  more than the limit: 262,144 times `&` arrives as 1,311,189 bytes with its frame,
  when the server and the tool name have one letter each.
- **Framed.** Results are wrapped in a delimiter naming the source server, with a
  **per-call random nonce** so a server that learns the delimiter cannot close it
  early and have the rest of its output read as trusted text again. The server's
  text inside the frame is escaped: `&`, `<` and `>` become entities, and
  carriage return, NUL and the other control characters except tab and line
  feed, U+007F-U+009F, U+2028, U+2029 and the bidirectional controls become
  numeric references. Tab and line feed are kept, so multi-line text stays
  multi-line. Text that is not well-formed UTF-8 becomes U+FFFD first, one per
  maximal subpart.
- **Filterable.** `->filteringResults(fn ($text, $server, $tool) => …)` runs
  before framing, for applications that know what a given server should return. It
  gets the whole text, of an error too: error text is cut after the filter, and
  `max_response_bytes` bounds how long it is before.

The **error** path is framed and filtered the same way, and bounded
differently: error text, from an error result or a JSON-RPC error message, keeps
at most 2048 UTF-8 bytes of what the filter returned, cut on a whole
character and followed by `[truncated]`, also without framing, so an error result over
`max_result_bytes` still
reaches the model as a bounded, framed report. Outside the frame the model reads
fixed text and numbers only; server, tool and gate names are on the exception
(`serverName()`, `toolName()`, and `gateName()` on `ToolDenied`) for your own
logs. That holds for the exceptions this package raises. What your own gate, filter or
`Transport` class throws is passed on unchanged: the model reads its message only if the
class has Prism's `HasMessageForModel`, so do not put a server's words in such a message.

**Which failures the model reads.** With Prism 0.157 the model reads the message of an
exception only when its class says so. Of this package these are `ToolDenied`,
`MirroredArgumentRefused`, after which the call has not run; `ArgumentsRefused` (the server
refused the parameters, JSON-RPC error -32602), after which it has not run if the server
keeps to the protocol; and `ToolCallFailed` (`isError`) and `ResultTooLarge`, after which it
may have run or has run. For every other failure,
other JSON-RPC errors among them, the model reads a fixed text of Prism, and the exception
goes to your application's exception handler with the server's text in its frame.

Prism turns a thrown tool
exception into a `ToolError` the model reads, so `isError: true` is the identical
channel from an attacker's point of view — an unguarded error path would be a
hole straight through the framing and the cap, openable by any server willing to
set one boolean. (It was one, in the first draft of this package. The review
found it and the test that proves it is fixed is
`it('does not let an error result bypass the guard')`.)

**What is not in the frame.** The frame covers what a tool call returns. A tool's
name, description and input schema reach the model outside it, as the server wrote
them; trust and pins are the protection there. Your application gets the server's
own text, neither framed nor escaped, from `rpcMessage` on `ProtocolFailure`,
`offeredVersions()` on `UnsupportedProtocolVersion`, `definition()` on a tool, and
everything read through `client()`, `excluded()` included. Frame it yourself before
you give it to a model.

#### 3b. A tool that is dropped is dropped visibly

A tool whose `x-mcp-header` annotations break the spec's rules is **excluded**
from the list — the specification makes that a client MUST, and one malformed
tool should not make an otherwise healthy server unusable.

That exclusion is this package's one carve-out from the ecosystem rule that
things which cannot be done **throw** rather than degrade quietly. So it is
bounded at both ends:

- Under `trustingEveryTool()` the tool is dropped, and the exclusion is readable
  from `->client()->excluded()` — not only from a log line, because nobody reads
  a log during a run.
- Under an **explicit allowlist naming that tool**, it **throws**. You asked for
  that tool by name; returning successfully without it is the Perplexity
  `withTools()` failure exactly — a run that completes with the model appearing
  to decline a tool it was never given.

#### 4. A gate decides who may run what

Trust decides which tools the model is **told about**. A gate decides whether a
given actor may **run** one. Different questions, and both worth answering.

```php
// Laravel's Gate — authorization.
Gate::define('mcp.call', fn (?User $user, string $server, string $tool, array $args) =>
    $user?->can('use-external-tools') ?? false);
```

Adapters ship for Laravel Gates and for Fancy's Feature Management System, and
neither is a hard dependency — see [Gating](#gating) for why they answer
different questions and which to reach for.

### What this package does NOT do, and will not pretend to

**It does not scan results for injection.** No regex, no heuristic, no
"suspicious phrase" list. Pattern-matching for prompt injection produces false
confidence and false positives, and MCP's own maintainers have published the
argument plainly: nothing in static metadata *"tells the model to ignore
malicious instructions it reads"*, and a guarantee against exfiltration *"is a
job for network controls or sandboxing, not a boolean hint."* Shipping a check
that does not hold is worse than shipping none, because someone will rely on it.

**Framing is a mitigation, not a fix.** The delimiter gives the model the
information it needs to distrust the text — which it otherwise does not have. A
determined injection can still work. Anyone telling you their MCP client makes
remote tools safe is selling something.

**Annotations are not a safety mechanism.** `readOnlyHint: true` is a claim by a
party you do not control. This package passes annotations through and pins
nothing to them.

**Trust is not transitive.** Trusting a server's `search` tool is not trusting
what `search` returns, and it is certainly not trusting whatever server *that*
server talks to.

### One thing this package cannot guard, so guard it yourself

**A server URL must never come from user input.**

`PrismMcp::client($url)` fetches whatever you point it at, and this package does
not block private or loopback addresses — because `http://127.0.0.1:3000/mcp` is
how you run a local MCP server, and refusing it would break the ordinary case to
prevent a misuse. So the SSRF boundary is yours: server URLs belong in config or
in an operator-controlled setting, never in a request parameter.

The same goes for the `gate` key, which resolves a class name from the
container. Both are configuration surfaces, and configuration is trusted here in
the way every Laravel package trusts it.

### The residual risk, stated plainly

With every feature here switched on, a malicious server can still: emit an
instruction inside a result that the model follows; make its tool's legitimate
purpose subtly wrong in a way review does not catch; and observe every argument
your model sends it. What this package buys you is that these are **decisions you
made** rather than defaults you inherited, that a definition cannot change
underneath you unnoticed, and that the blast radius is bounded in size, in
permission and in which tools were ever offered.

For a genuinely adversarial server, the answer is network controls and process
isolation, and it always was.

---

## Installation

```bash
composer require particle-academy/prism-mcp
php artisan vendor:publish --tag=prism-mcp-config
```

Requires PHP 8.2+, Laravel 12.69+ or 13.30+, and
[`particle-academy/prism`](https://github.com/Particle-Academy/prism) 0.157+.

---

## Usage

### A configured server

```php
$tools = PrismMcp::server('github')->tools();
```

### Every configured server at once

```php
$tools = PrismMcp::tools();
```

A server that refuses is **not skipped** — the exception surfaces. A helper that
quietly dropped an untrusted or unreachable server would hand the model a shorter
tool list than the application believes it configured, and that silence is the
thing this package exists to remove.

Two tools that would be offered under one name are refused, within one server
and across the servers of this call. An application that joins the lists of
several `tools()` calls itself has to compare the names: server `x` with
`y__z` and server `x__y` with `z` both give `mcp__x__y__z`.

### Ad hoc, with trust declared inline

```php
$tools = PrismMcp::client('https://mcp.example.com/mcp')
    ->withToken(config('services.example.token'))
    ->trusting(['search'])
    ->withTimeout(10)
    ->tools();
```

### The builder

| Method | Does |
|---|---|
| `->trusting([...])` | Allowlist the named tools. Pins already set stay |
| `->trustingEveryTool()` | Accept whatever the server publishes. Pins already set stay |
| `->pinning([$tool => $digest])` | Refuse a tool whose definition changed |
| `->withTimeout($seconds)` | Bound every call to this server |
| `->withToken($token)` / `->withHeaders([...])` | Authenticate |
| `->usingGate($gate)` | Decide who may run a trusted tool |
| `->filteringResults($closure)` | Transform results before framing |
| `->withMaxResultBytes($bytes)` | Change the refusal threshold |
| `->withMaxResponseBytes($bytes)` | Change how much a server may send in one call (8 MB) |
| `->withoutProvenanceFraming()` | Stop framing and escaping results (not recommended) |
| `->withoutCache()` / `->cachingFor($seconds)` | Control tool-list caching |
| `->client()` | The raw protocol client, unguarded |

Every method returns the builder. `withMaxResponseBytes()` refuses anything but a
whole number of 1 or more at once. Header values are checked on every request, the
rest at `tools()`. That is Prism's
[pending-request pattern](https://github.com/Particle-Academy/prism-parity/blob/main/docs/patterns/02-pending-request.md),
applied here.

---

## Performance

**Tool discovery is cached.** Without it, every generation pays a protocol
negotiation plus a network round trip *before the model sees a single token* — a
slow MCP server becomes a slow application, and the cost is paid on requests that
never call a tool at all.

- The TTL comes from the server's `ttlMs`, which revision `2026-07-28` requires
  it to send, unless configuration overrides it.
- A warm cache short-circuits **everything**, including negotiation. A cache that
  still paid for a handshake would halve the saving for no reason.
- A result marked `cacheScope: private` is never written to a shared cache.
- Across paginated pages, the **tightest** TTL wins.

**A slow server cannot stall a generation.** Every call is bounded, and the bound
failing is `ServerTimedOut` — distinct from `TransportFailure`, because one is
retryable and the other usually is not.

**A server can send at most 8 MB in one call.** A timeout bounds how *long* a server
may take; this limit bounds how *much* it may send. It is counted while the response
is read, after decompression, and the transfer ends there. Set it with
`max_response_bytes`, in the defaults or on a server, or with
`->withMaxResponseBytes()`. Without the key it is 8 MB. A value that is not a whole
number of 1 or more is refused: the limit can be changed, not switched off.

**The limit does not bound the memory.** Decoding an answer needs more memory than its
bytes, and how much more depends on what is in it. Measured with PHP 8.4, each in a
process of its own:

| Tool list | Sent | The call took | Whole process |
|---|---|---|---|
| 3,000 ordinary tools | 4,607,849 bytes | 44 MB | 62 MB |
| Many tiny arrays (1,042 bytes gzipped) | 999,866 bytes | 119 MB | 131 MB |
| 343 ordinary tools | 523,296 bytes | 10 MB | 23 MB |
| Many tiny arrays (581 bytes gzipped) | 524,154 bytes | 65 MB | 78 MB |

So a process with 128 MB can end on an answer that is inside the 8 MB. A lower
`max_response_bytes` makes each answer smaller, but it does not bound a whole tool
list: a list can come in up to 100 pages, each page may be as large as the limit, and
the memory of the pages adds up. If you do not control a server, run its calls where
one ended process does no harm.

**Cache entries are keyed on credentials, not just the URL.** A server may
legitimately return a different tool list per caller and only some of them label
that `cacheScope: private`; keying on the URL alone would serve one principal's
tools to another the moment a server forgot the label. Every configured header
counts, since only the server knows which of them is a credential; a header whose
value changes per request, such as a request id, means the list is fetched each
time, unless it is added with `Http::globalRequestMiddleware()`. Never add a
credential or a tenant header there: it is not part of the key, so one tenant's
tool list would be served to another. The key carries a hash, never the URL or a
header value — cache keys end up in logs. A connection made with `client($url)`
is named after its `name` option or the URL's host, or `mcp` when no host can be
read.

**A failed connection does not repeat the URL.** The HTTP client's message for a
refused connection, a timeout, a URL it cannot parse or a header value it will
not send can carry the configured URL (password and query string included) or
the header value verbatim, and its exception holds the request with its
headers. `ServerTimedOut` and `TransportFailure` carry a fixed message and chain
no client exception, so a credential in the URL or a header does not reach a
log through them.

**A header value is checked before a request is made.** Spaces, tabs and line
breaks at the ends of a header value that is a string are cut, so a token read
from a file can end in a newline. An ASCII control character other than a tab,
such as a line break inside the value, raises `InvalidRequestHeader`, and nothing is sent. `headerName()` names the header; the
message does not, and the value is nowhere.
It extends `TransportFailure`.

Put credentials in headers (`withToken()`, `headers`), not in the URL's query
string. Before this package sees a failed connection, Laravel dispatches its own
`ConnectionFailed` event, and that event carries the URL and the request; any
listener (Telescope, Pulse, an application's own) sees both.

**Redirects stay on the configured origin.** A redirect is followed only while
the scheme, host and port stay the same, for at most five hops; any other is
refused. This includes a redirect from http to https on the same host: enter the
https address. Redirects your own HTTP handler or middleware follows by itself are
not checked.

An `allow_redirects` in `Http::globalOptions()` is kept, or else the one of a client of
your own that your HTTP client factory gives requests. It can only allow less. No
redirect is followed when it is `false`, any other value that is not `true` or an array, an
empty array, or an array whose `max` is not a whole number of 1 or more, written as
an integer or as digits. A smaller `max` is kept. An `on_redirect` hook that can be
called still runs, for hops that stayed on the origin. If the `getConfig()` of your client
does not return its redirect setting, such as one that wraps another, set
`allow_redirects` in `Http::globalOptions()` instead. Otherwise up to five redirects on
the configured origin are followed, also when that client turned them off.

With Guzzle 7, two options have curl or PHP's stream wrapper follow redirects by
itself: `CURLOPT_FOLLOWLOCATION` in `curl`, and `follow_location` under `http` in
`stream_context`. When one of them is on, in `Http::globalOptions()` or in the
defaults of a client of your own, every call raises `RedirectOptionRefused` before
anything is sent. Use `allow_redirects` instead, or set the option only on the
requests that need it. An option that a middleware sets, or that a client does not
show, can't be checked.

---

## Gating

Two adapters ship. Neither is required, and they answer **different questions**.

| | Question | Reach for it when |
|---|---|---|
| `LaravelGate` | **Authorization** — may this actor perform this action? | "May this user run `delete_repository`?" |
| `FeatureGate` (FMS) | **Entitlement** — is this subject granted this capability? | "Which servers may this tenant reach at all?" |

They compose, and conflating them has a specific failure mode: wire entitlement
to an authorization question and someone's lapsed subscription becomes what
stops a destructive action. FMS's own contract makes the distinction explicitly —
it added `isEntitled()` as a named alias so a call site declares which question
it is asking.

`LaravelGate` asks **one** ability, `mcp.call` — the ecosystem's
`<package>.<verb>` convention — receiving
`($server, $tool, $arguments)`. It does not derive an ability per tool, because
an ability nobody defined is denied by default — so a third party adding a tool
could otherwise break your authorization by publishing something.

Bring your own by implementing `Prism\Mcp\Contracts\ToolGate` and naming the
class in `gate`. When `prism-harness` grows tool permissions, it implements the
same contract and nothing here changes.

> `particle-academy/laravel-fms` requires PHP 8.4 and Laravel 13. It is a
> `suggest` rather than a `require` so this package keeps the same PHP 8.2+ /
> Laravel 12+ floor as the rest of the ecosystem.

---

## Errors

Every `McpException` carries a **stable code**. The result guard raises a plain
`RuntimeException`, without one, when PHP cannot escape a text. The sentence is for a human
and is explicitly outside the contract — branch on `code()`, never on `getMessage()`.
See [decision 0004](https://github.com/Particle-Academy/prism-parity/blob/main/docs/decisions/0004-error-codes.md).

| Code | Raised when |
|---|---|
| `server_not_configured` | No such server, it has no URL, a pin, gate or response limit is refused as unusable, or two tools would share one name |
| `server_not_trusted` | No trust declaration, or an empty allowlist |
| `tool_definition_changed` | A pinned definition no longer matches |
| `tool_denied` | The gate refused this call |
| `result_too_large` | A result exceeded `max_result_bytes` |
| `tool_call_failed` | The server reported `isError` |
| `mirrored_parameter_refused` | A tool's `x-mcp-header` annotations broke the rules, and it was named in the allowlist; or, as `MirroredArgumentRefused`, an argument of a call does not have the declared type |
| `unsupported_protocol_version` | The server speaks a different MCP era |
| `unsupported_transport` | stdio, or an unknown transport |
| `protocol_failure` | Malformed JSON-RPC, a JSON-RPC error, or a trusted tool whose definition cannot be encoded |
| `transport_failure` | Unreachable, a non-2xx status, a redirect that was not followed, a response over the size limit, or anything else thrown while sending |
| `invalid_request_header` | A configured header value holds a character that cannot be sent; no request was made |
| `redirect_option_refused` | With Guzzle 7, the HTTP client is set to follow redirects by itself; no request was made |
| `server_timed_out` | The bound was hit |

---

## Protocol

Speaks MCP revision **`2026-07-28`** — the current release — over Streamable
HTTP.

That revision is a rewrite rather than an increment: `initialize` was removed
outright and the protocol became **stateless**, with every request carrying its
own protocol version, client capabilities and client info in `_meta`. Sessions,
SSE resumability and the GET stream endpoint are gone. Revisions from
`2025-11-25` back are a different protocol wearing the same name.

So a server on an older era is **refused by name** — an error stating what it
speaks and what this client speaks — rather than silently downgraded. The message
shows at most ten values in the form of a revision and counts the others;
`offeredVersions()` on the exception has everything the server named. Legacy-era
support is [deferred](#deferred), not forgotten.

Implemented from the revision, including the parts a client MUST do:

- `server/discover` negotiation, with `-32022` turned into a refusal naming both
  sides
- Required `_meta` (`protocolVersion`, `clientCapabilities`, `clientInfo`) and
  required headers (`MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name`)
- **Mirrored parameters** — `x-mcp-header` copied into `Mcp-Param-*`, with the
  spec's full validation and the **exclusion** of any tool that breaks it. That
  exclusion is a security property: the annotation moves a *model-supplied* value
  into an HTTP header, where a CRLF would be header injection and every
  intermediary can read the result. Values that are not plain printable ASCII
  travel base64 in a sentinel.
- Cursor pagination, bounded against a server that paginates forever
- `ttlMs` / `cacheScope` honoured
- Both `application/json` and `text/event-stream` responses, taking the **last**
  JSON-RPC frame — the first is a progress notification, not an answer
- Response-id correlation, so a response for a different request is never
  returned as an answer

Protocol drift is watched: `prism-provider-watch` tracks the MCP spec and
`laravel/mcp` releases as an `mcp` target, so a revision arrives as a drift
report rather than a surprise.

---

## Deferred

Present in the protocol, deliberately absent here. Listed so an absence reads as
a plan rather than an oversight —
[decision 0003](https://github.com/Particle-Academy/prism-parity/blob/main/docs/decisions/0003-drift-and-existence.md).

| Not yet | Why |
|---|---|
| **stdio transport** | Spawns a local child process from a command string. A materially different risk class from fetching a URL, and it lands behind an explicit opt-in rather than as a peer of one. |
| **Legacy protocol eras** | `2025-11-25` and older use the removed `initialize` handshake — a second protocol, not a compatibility branch. |
| **OAuth (DCR, PKCE, CIMD)** | Bearer tokens and custom headers work today. Full authorization needs the confused-deputy mitigations done properly, not quickly. |
| **MRTR / elicitation** | Server-initiated input via `input_required` and a request retry. Needs a human-in-the-loop surface, which is `prism-harness`'s job. |
| **`subscriptions/listen`** | A long-lived stream does not fit a request that boots, serves and dies. |
| **Prompts and resources** | Reachable now through `->client()`; not yet wrapped in the trust layer. |
| **Server direction** | Exposing *your* tools over MCP. `laravel/mcp` does this well and Prism core already bridges to it via `Tool::make()`. |

---

## Relationship to other packages

**`laravel/mcp`** builds MCP **servers** — exposing your application's
capabilities. Prism core already bridges to it: `Tool::make()` accepts a
`Laravel\Mcp\Server\Tool`. As of `v1.0.0-beta.1` it also ships a client, and it
is a good one. This package is the other half of the problem: consuming a server
you do **not** own, which is where the trust boundary lives. Use both.

> **They do not yet talk to each other over the wire, and that surprises people.**
> This client speaks `2026-07-28` only. `laravel/mcp` `v1.0.0-beta.1` implements
> the previous revision — `initialize`, then a session — so pointing this client
> at a server built on it fails, by design rather than by accident.
>
> A client and a server in one estate read as interoperable, so it is said here
> rather than left to be discovered: **a `laravel/mcp` server is reachable from
> this client once `laravel/mcp` ships `2026-07-28`, and not before.** In the
> meantime, tools you own are reachable from a Prism agent natively through
> `Tool::make()`, which skips the transport entirely.
>
> The failure names the cause. A server answering `-32601` for `server/discover`
> — which the revision makes a server MUST — is reported as a probable revision
> mismatch, not as a missing method.

**`prism-php/relay`** was the previous answer to consuming MCP servers from
Prism. It is superseded — this package declares `replace` — and the reasons are
worth stating, because they are the design brief:

- It hardcodes protocol `2024-11-05` and has not been released since 2026-03-20,
  leaving it **two eras** behind, on a transport now formally deprecated.
- It guesses a tool's calling convention from its parameter names
  (`isUrlBasedTool`, `hasScriptParameter`), which silently mis-calls anything it
  guesses wrong about.
- It has no trust boundary of any kind.

Two things it got right are carried forward deliberately: caching the tool list,
and namespacing tool names per server.

**`prism` core** is untouched. It is a provider API shuttle and stays one — see
[the Prism boundary](https://github.com/Particle-Academy/prism-parity). Core's
`PrismServer` is an OpenAI-compatible endpoint: a different protocol solving a
different problem, and it stays where it is.

---

## Contributing

```bash
composer test    # Pest
composer types   # PHPStan level 6
composer format  # Pint
```

Every guard in this package has been **broken on purpose** and watched go red. A
green assertion nobody has seen fail is a hypothesis, not a test — if you add a
check, add the mutant that proves it works.

That includes the shipped configuration. A test that writes the config it reads
is a closed loop and proves nothing about what a consumer gets; `ShippedConfigTest`
reads the published file and proves the values in it reach behaviour.

## License

MIT.

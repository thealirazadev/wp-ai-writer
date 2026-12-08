# API Contracts: wp-ai-writer

REST namespace: `aiwr/v1` under `/wp-json/`. This contract is agreed before any frontend or
backend code is written. The plugin exposes exactly one application route - settings, usage, and
the activity log are server-rendered admin screens (`manage_options`), not REST endpoints, and the
provider API key appears in no response of any kind.

## Authentication

- Standard WordPress cookie authentication plus the `X-WP-Nonce` header carrying a `wp_rest`
  nonce. Core REST verifies the nonce; the streaming client sends the same header on its raw
  `fetch` calls.
- Permission callback for `POST /aiwr/v1/generate`: user is logged in, has `edit_posts`, and - when
  `post_id` is present - `edit_post` for that post. Failures return core's `rest_forbidden` /
  `rest_cookie_invalid_nonce` errors (401/403).

## POST /aiwr/v1/generate

One route, five generation actions plus two confirm actions (below). Request body
(`application/json`):

```json
{
  "action": "draft",
  "stream": true,
  "post_id": 123,
  "input": { "prompt": "Outline a beginners guide to composting" },
  "options": {}
}
```

| Field | Rules |
| --- | --- |
| `action` | Required. One of `draft`, `rewrite`, `seo`, `excerpt`, `alt_text`, or a confirm action: `apply_alt_text`, `apply_seo_meta`. |
| `stream` | Optional bool, default `false`. Honored for `draft`, `rewrite`, `excerpt`. Ignored for `seo` and `alt_text` (short structured outputs - always JSON). |
| `post_id` | Optional int. When present, must be a post the user can edit. Used for logging context and the `edit_post` check. |
| `input` | Required object; shape depends on `action` (below). |
| `options` | Optional object; `draft` reads `tone`, `rewrite` reads `tone` and `length`, other actions ignore it. |

Per-action `input` (all length caps enforced server-side; content over the cap for `seo`/`excerpt`
is truncated server-side, other violations are rejected):

| Action | `input` | `options` | Result payload |
| --- | --- | --- | --- |
| `draft` | `{"prompt": string}` 1-2000 chars | `{"tone": tone}` | `{"html": string}` sanitized via `wp_kses_post` |
| `rewrite` | `{"text": string}` 1-8000 chars | `{"tone": tone, "length": "shorter"\|"same"\|"longer"}` (`length` defaults to `same`) | `{"html": string}` |
| `seo` | `{"title": string 0-300, "content": string 1-20000}` | - | `{"seo_title": string <=60, "meta_description": string <=160}` |
| `excerpt` | `{"content": string 1-20000}` | - | `{"excerpt": string}` |
| `alt_text` | `{"attachment_id": int > 0}` | - | `{"alt_text": string <=150}` |

`tone` is one of `professional`, `friendly`, `concise`, `persuasive`, `casual`, `confident`
(`AIWR_Prompts::tones()`). An unknown tone is rejected with `aiwr_invalid_input`; an omitted one
falls back to the site default tone from Settings.

### Confirm actions

These store a result the editor already previewed. They make no provider call, so they skip the
configuration, rate-limit and budget checks and write no log row; the route's permission callback
still applies.

| Action | Request | Result payload | Errors |
| --- | --- | --- | --- |
| `apply_alt_text` | `input: {"attachment_id": int > 0, "alt_text": string}`; text truncated to 150 chars | `{"saved": true}`, written to `_wp_attachment_image_alt` | 400 missing id or text, 422 not an attachment, 403 when the user cannot `edit_post` the attachment |
| `apply_seo_meta` | `post_id` (required) and `input: {"meta_description": string}`; text truncated to 160 chars | `{"saved": bool, "meta_key": string}`; `saved` is `false` when the `aiwr_seo_meta_key` filter returned `''` | 400 missing `post_id` or text |

### Non-streaming response (200, `application/json`)

```json
{
  "action": "draft",
  "result": { "html": "<p>Composting turns kitchen scraps into...</p>" },
  "usage": { "input_tokens": 812, "output_tokens": 431 },
  "cost_estimate": 0.0123
}
```

`cost_estimate` is a float in the site currency-agnostic provider unit, or `null` when the price
settings are unset. `usage` comes from the provider's reported figures.

### Streaming response (200, `text/event-stream`)

Sent when `stream` is `true`, the action supports it, and the server can stream (cURL available,
headers not sent). Headers: `Content-Type: text/event-stream`, `Cache-Control: no-cache`,
`X-Accel-Buffering: no`. The proxy parses the provider's SSE and re-emits normalized events, so
the browser contract is provider-independent:

```
event: delta
data: {"text": "Composting turns kitchen "}

event: delta
data: {"text": "scraps into rich soil..."}

event: done
data: {"usage": {"input_tokens": 812, "output_tokens": 431}, "cost_estimate": 0.0123}
```

- `delta` events carry text fragments in order; the client concatenates them.
- `done` is the terminal success event; the assembled text is authoritative only after `done`
  (the server applies `wp_kses_post` to the deltas it relays, holding back a tag or character
  reference that is split across provider fragments until it is complete, so a delta boundary
  never falls inside one). `excerpt` deltas are plain text instead: tags are stripped and nothing
  is entity-encoded, matching the JSON `excerpt` result.
- On failure after headers are sent, the terminal event is `error`; its `data` is the standard
  error object (below), and the stream closes:

```
event: error
data: {"code": "aiwr_provider_error", "message": "The writing service returned an error. Please try again.", "data": {"status": 502}}
```

- Comment lines (`: ping`) may appear as keepalive; clients must ignore them.

### Fallback negotiation

- Server side: when streaming was requested but is unavailable, the server answers the same
  request with the non-streaming JSON shape. This is a silent downgrade, not an error.
- Client side: the client branches on the response `Content-Type` header
  (`text/event-stream` -> SSE reader, `application/json` -> parse whole body). If a streaming
  request fails at the network/parse level before the first `delta`, the client retries exactly
  once with `"stream": false`.

## Error response format

Every pre-stream error uses the standard WordPress REST envelope, produced from `WP_Error` - this
is the single error format for the whole plugin:

```json
{
  "code": "aiwr_budget_exhausted",
  "message": "The monthly usage budget for this site has been reached. Ask an administrator to raise it.",
  "data": { "status": 403 }
}
```

| Code | Status | When |
| --- | --- | --- |
| `rest_forbidden` / `rest_cookie_invalid_nonce` | 401 / 403 | Core auth, capability, or nonce failure |
| `aiwr_not_configured` | 409 | No API key or model saved in settings |
| `aiwr_invalid_input` | 400 | Validation failure; `message` names the offending field |
| `aiwr_rate_limited` | 429 | Per-user per-minute limit hit; `message` says when to retry |
| `aiwr_budget_exhausted` | 403 | Monthly token budget reached; no provider call was made |
| `aiwr_image_unreadable` | 422 | `alt_text` attachment missing, unsupported type, or over 5 MB |
| `aiwr_provider_busy` | 503 | Provider kept throttling (429) or reporting overload (503, 529) after the retries; `data.retry_after` carries its Retry-After hint in seconds when it sent one |
| `aiwr_provider_error` | 502 | Provider returned an error; detail logged server-side, generic user message |
| `aiwr_provider_timeout` | 504 | Provider did not respond within the timeout |

Rules: user-facing `message` strings are friendly, translated, and never contain provider response
bodies, stack traces, or the key. Full provider detail goes to `aiwr_log()` only. Mid-stream
failures reuse the identical object as the `data` of an SSE `error` event.

## Provider-side contract (internal, server-only)

Not a public API, documented so the client class has one agreed shape: `AIWR_Provider` POSTs JSON
to the configured endpoint (`AIWR_PROVIDER_ENDPOINT`, overridable in `wp-config.php`) with the
stored key in the provider's documented auth header, a body of
`{model, max_tokens, messages: [...], stream}`, and - for `alt_text` - a base64 image content
block in the user message. Timeouts: 60s non-streaming, 15s connect / 120s total streaming. Throttling (429), overload
(503, 529), other transient 5xx and 408 responses, and connection failures are retried up to twice
(`aiwr_provider_max_retries`) with exponential backoff and jitter starting at 500ms, or after the
provider's `Retry-After` when that is 8s or less; a longer hint is returned to the editor instead
of waited out. Timeouts and other 4xx responses are not retried, no attempt starts more than 30s
after the first, and a stream is only retried while nothing has been relayed to the editor. The
provider's terminal stream events report token usage, which the relay records. Everything
provider-specific (paths, header names, event names, payload keys) is confined to
`class-aiwr-provider.php`.

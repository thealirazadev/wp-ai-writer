# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The plugin is pre-1.0 and has not yet had a tagged release. Version `0.1.0` below
describes the current development state; it will get a release date when it is
tagged.

## [Unreleased]

### Added

- Contributor documentation: `CONTRIBUTING.md` (local setup, the hand-provisioned
  `WP_TESTS_DIR` PHPUnit path, the lint/test/build commands, and PR expectations),
  `CODE_OF_CONDUCT.md` (Contributor Covenant 2.1), GitHub issue and pull-request
  templates, and an `.editorconfig` matching the PHP and JS styles.
- Accessible names for the alt-text controls: each per-image Generate and Apply
  button is now labelled with its image so screen-reader users can tell the
  repeated controls apart, and the streaming preview is exposed as a labelled
  region.
- A Stop button on the draft, rewrite and excerpt panels. Stopping (or leaving the
  panel) cancels the request, and the server stops pulling from the provider so it
  stops generating.
- Throttled and transient provider failures are retried with exponential backoff
  and jitter before the editor sees an error, honoring a short `Retry-After`
  (filters `aiwr_provider_max_retries` and `aiwr_provider_retry_delay_ms`). A
  provider that keeps throttling returns `aiwr_provider_busy` with its hint.

### Fixed

- The provider key is stored as typed, minus whitespace and control characters.
  It went through `sanitize_text_field()`, which deletes sequences such as `%41`
  and anything tag-shaped, so such a key was saved altered and every request
  failed authentication.
- Post text sent to the provider for rewrite, excerpt and SEO has its character
  references decoded after the tags are stripped, so the model no longer sees, and
  copies, a literal `&amp;` or `&#8217;` into its output.
- The activity log screen loads the authors of a page in one query instead of one
  lookup per row.
- The `aiwr_db_version` option is autoloaded, so the migration check that runs on
  every page load no longer costs an options query; older installs are switched
  over once.
- Streamed drafts and rewrites no longer lose markup when a provider fragment ends
  inside a tag or entity: the relay holds back the unfinished tail before running
  `wp_kses_post`, instead of sanitizing each fragment on its own.
- The daily log prune no longer deletes rows from the current month, which the
  usage counter is recomputed from; a short retention used to refund spent budget.
- Removed an unreachable "coming in a later phase" sidebar branch and its string.
- Wired label associations (`label_for`) and `aria-describedby` on the settings
  fields, so each control has a programmatically associated label and description.
- A streamed excerpt is relayed as plain text, like the JSON one. It went through
  `wp_kses_post`, so a bare `&` reached the post excerpt as a literal `&amp;` and
  text such as `< 20` was dropped as an unknown tag.
- Uninstalling on a multisite network now removes the log table, settings,
  usage counter, rate-limit rows and prune event from every site, not only the
  site the uninstall ran on.
- The preview pane and the rewrite source text show character references as the
  characters they stand for, so a generated "Salt & pepper" no longer reads
  "Salt &amp; pepper".
- The streaming relay no longer echoes the raw provider stream into the response.
- A stream that ends early is logged with an estimate of its prompt and output
  tokens, so it counts against the budget and the cost estimate.
- Provider and editor event streams are parsed with any line ending (CRLF, LF or
  a lone CR).

### Security

- The per-user rate limit takes its slot in one conditional database update, so
  concurrent requests can no longer slip past it.
- Editor text is fenced in named blocks in the prompts and the system prompt marks
  it as data. Fence tags inside the text are removed in any spelling, repeatedly,
  so a tag split around another one cannot reassemble and close the block early.
- Build tooling only (nothing here ships in the plugin): `package.json` overrides
  now force `glob` 14.0.8 (was 7.2.3 under Jest 29, markdownlint-cli and
  npm-packlist, and 10.5.0 under rimraf) and, under `sockjs`, `websocket-driver`
  0.8.3 (was 0.7.5), clearing their advisories. `babel-plugin-istanbul` gets
  `test-exclude` 7.0.2, since 6.x cannot load glob 14 and `--coverage` would fail.
  Known limit while the toolchain stays on Jest 29: a `coverageThreshold` keyed by
  a glob pattern (such as `"./src/**/*.js"`) throws in Jest's coverage reporter.
  The project sets no threshold; the plain `--coverage` run works.

## [0.1.0] - Initial development version

### Added

- Block-editor sidebar with five writing actions: draft from a prompt, rewrite
  the selected block with tone and length presets, generate an SEO title and meta
  description, summarize the post into an excerpt, and generate alt text for
  images missing it. Nothing is written into the post until the editor confirms.
- Secure server-side provider proxy: a single `POST /aiwr/v1/generate` REST route
  builds the provider request server-side and attaches the stored key, which never
  reaches the browser. Capability and nonce checks on every request.
- Streaming responses relayed as normalized `delta` / `done` / `error` server-sent
  events, with automatic fallback to a JSON response and a single non-streaming
  retry when the host cannot stream.
- Cost guardrails: a per-site monthly token budget and a per-user
  requests-per-minute rate limit, both enforced server-side before any provider
  call, plus a current-month usage panel on the settings page.
- Settings page: write-only masked API key, model identifier, monthly token
  budget, optional per-million-token prices, and a log-retention window.
- Activity log (Tools → AI Writer Log): one metadata-only row per request - user,
  action, model, tokens, cost estimate, status, duration - paginated for
  administrators. No prompt or response content is stored.
- Log retention with a daily WP-Cron prune, applying generated alt text back to
  the attachment's `_wp_attachment_image_alt` meta, and persisting an applied SEO
  meta description to a filterable post meta key (`aiwr_seo_meta_key` /
  `aiwr_seo_meta_saved`).
- Versioned activity-log table migration, `uninstall.php` cleanup, and a
  translation template (`languages/wp-ai-writer.pot`).

[Unreleased]: https://github.com/thealirazadev/wp-ai-writer/compare/main...HEAD

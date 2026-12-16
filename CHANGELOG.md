# Changelog

## 1.0.2 (2026-12-17)

- Manual mode: `wp bisect start` now builds the link host with a shared URL helper, so a URL with an explicit default port (`https://example.test:443/`) binds to the same `Host` header the browser sends instead of being refused by the loader.
- TTFB evidence keeps fractional milliseconds instead of truncating them; a median of 900.4 ms against a 900 ms threshold no longer prints `900 ms > 900 ms`.
- Markdown report cells and loader fatal attribution trim CRLF line endings; report evidence clipping treats a trailing newline as content and does not split UTF-8 characters.
- Loader fatal payloads use `JSON_INVALID_UTF8_SUBSTITUTE`, so a fatal message with invalid UTF-8 bytes still produces a decodable marker instead of an empty one. JSON output substitutes invalid UTF-8 too.
- Malformed session state (wrong JSON shape, wrong field types, missing required `mode`/`created`/`ttl`, or an incomplete manual session) is rejected without PHP warnings, with the CLI and loader validating the same manual/inventory/machine schema. `Session::save()` throws instead of writing an empty state file when state cannot be JSON-encoded; a failed save while advancing a manual step removes the session and loader files instead of leaving them behind.
- `Checker` appends the cache-busting query before a URL fragment, counts a 5xx response without the loader echo as a failure even when `--status` expects it, chooses the `--connect-to` default port case-insensitively for uppercase URL schemes, accepts repeated `--contains`/`--not-contains` options, and accepts uppercase URL schemes.
- Manual-mode link exchange only redirects to a local path (no protocol-relative or backslash redirect targets).
- Regression tests cover each fix; explainer text now states that a request with no header, cookie or manual link is untouched and that the 15-minute session TTL is for `wp bisect run`.

## 1.0.1 (2026-12-16)

- Security (low): the manual-mode link printed by `wp bisect start` is now single-use and bound to its URI. Before, a leaked link could be replayed until it expired (up to 15 minutes) to mint more 24-hour manual-mode cookies. Each link carries a random id; the loader claims it with an exclusive-create marker file in the session directory, which `wp bisect reset` and expiry clean-up remove. Found by an independent security review (CommandCode).

## 1.0.0 (2026-12-16)

- `wp bisect run` with status, body, PHP fatal, TTFB and WP-CLI checks; retries; theme as a candidate; `--keep` / `--only`; table, JSON and Markdown output.
- Manual mode: `start`, `good`, `bad`, `status`, `reset`.
- Must-use loader that skips plugins only for HMAC-signed, expiring requests; `active_plugins` is never written.
- Dependency-aware search (Requires Plugins, WooCommerce extensions) that minimizes pairs and three-way conflicts and finds up to three independent causes.
- Interactive explainer on GitHub Pages running the same algorithm in JavaScript, checked against the PHP vectors.

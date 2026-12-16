# Changelog

## 1.0.0 (2026-12-16)

- `wp bisect run` with status, body, PHP fatal, TTFB and WP-CLI checks; retries; theme as a candidate; `--keep` / `--only`; table, JSON and Markdown output.
- Manual mode: `start`, `good`, `bad`, `status`, `reset`.
- Must-use loader that skips plugins only for HMAC-signed, expiring requests; `active_plugins` is never written.
- Dependency-aware search (Requires Plugins, WooCommerce extensions) that minimizes pairs and three-way conflicts and finds up to three independent causes.
- Interactive explainer on GitHub Pages running the same algorithm in JavaScript, checked against the PHP vectors.

# wp-bisect

Find the plugin, plugin pair or theme behind a WordPress error by skipping plugins for signed test requests only, without deactivating anything.

[![CI](https://github.com/iammehedi1/wp-bisect/actions/workflows/ci.yml/badge.svg)](https://github.com/iammehedi1/wp-bisect/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/iammehedi1/wp-bisect)](https://github.com/iammehedi1/wp-bisect/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Interactive explainer (synthetic site, same algorithm): https://iammehedi1.github.io/wp-bisect/

![The explainer bisecting a two-plugin conflict on a synthetic 25-candidate site](docs/simulator.png)

## Why

The usual way to find a bad plugin is to deactivate half of them, check, and repeat. On a live store that breaks the site for every visitor while you search, fires deactivation hooks, and can lose settings. `wp-bisect` never writes `active_plugins`. A temporary must-use plugin removes plugins from the list in memory, and only for requests that carry a short-lived HMAC-signed header. Everyone else gets the normal site.

## Quick start

```sh
wp package install https://github.com/iammehedi1/wp-bisect.git

# Which plugin breaks checkout? Healthy = HTTP 200 and the button is present.
wp bisect run /checkout/ --status=200 --contains="Place order"

# Slow page: median TTFB of 5 samples must stay under 800 ms
wp bisect run / --max-ttfb=800 --samples=5

# Intermittent error, include the theme, JSON for a ticket
wp bisect run / --retries=2 --theme --format=json > bisect.json

# Failure only shows in WP-CLI (cron, a command): bisect with --skip-plugins
wp bisect run --cli="cron event run --due-now"

# If anything is left behind
wp bisect reset
```

Manual mode, when you need to judge each step in a browser: `wp bisect start /page/`, open the printed link (it sets an HttpOnly cookie for your browser only), then `wp bisect good` or `wp bisect bad` until it reports the cause.

## Example output

A real run from the integration suite (two fixture plugins declare the same function, so the site fatals only when both are active):

```text
Bisecting 15 candidates against: HTTP status below 500; no PHP fatal error
  1  all      active  15  FAIL  PHP fatal in plugin:fixture-pair-b at wp-content/plugins/fixture-pair-b/helper.php:2: Cannot redeclare function fixture_shared_helper() (previously declared in wp-content/plugins/fixture-pair-a/helper.php:2)
  2  none     active   0  pass  HTTP 200
  3  search   active   7  pass  HTTP 200
  ...
 12  confirm  active   2  FAIL  PHP fatal in plugin:fixture-pair-b at wp-content/plugins/fixture-pair-b/helper.php:2: Cannot redeclare function fixture_shared_helper() (...)
 13  minimize active   1  pass  HTTP 200

Found 1 cause in 13 steps (13 requests, 0.3 s).
Conflict (fails only together): fixture-pair-a 1.0.0 + fixture-pair-b 1.0.0
Verified: with only the plugins above skipped, the check passes.
```

`--report=report.md` writes the same as Markdown with every step's plugin set. Exit codes: `0` found, `2` not reproduced, `3` still fails with every candidate skipped (not a plugin), `4` inconclusive, `1` error.

## How it works

```mermaid
sequenceDiagram
    participant CLI as wp bisect run
    participant FS as wp-content/mu-plugins
    participant WP as WordPress (each request)
    CLI->>FS: write 000-wp-bisect-loader.php + session.php (256-bit key, 15 min TTL)
    loop each step
        CLI->>WP: GET /path?wp-bisect=<nonce>, X-WP-Bisect: v1.<claims>.<HMAC>
        WP->>WP: loader verifies signature, expiry, method, host, URI
        WP->>WP: filter option_active_plugins / active_sitewide_plugins in memory
        WP-->>CLI: response + X-WP-Bisect echo, fatal marker, no-store headers
        CLI->>CLI: check status, body, fatal, TTFB; pick next set
    end
    CLI->>FS: delete loader and session (also on Ctrl-C, SIGTERM; stale sessions on next run)
```

The search runs every candidate active (must fail), none active (must pass, else it is not a plugin), then binary-searches prefixes of a dependency-ordered list, confirms the suspect set alone, minimizes it to the smallest failing combination, and verifies the site passes with only those skipped. If it still fails, it searches again for an independent cause (up to three). Every tested set is closed under `Requires Plugins` and WooCommerce extension headers, so an add-on is never loaded without its base. Results are memoized, so no set is requested twice.

## Features

| Feature | Detail |
|---|---|
| Checks | `--status`, `--contains`, `--not-contains`, PHP fatal detection with file and plugin, `--max-ttfb` median of `--samples` |
| CLI checks | `--cli=<command>` runs it with `--skip-plugins` / `--skip-themes` per step |
| Interactions | Pairs and three-way conflicts are minimized, not just halved |
| Dependencies | `Requires Plugins`, `WC requires at least`, `Woo:` headers |
| Flaky failures | `--retries=N`: a step passes only if every attempt passes |
| Theme | `--theme` adds the active theme as a candidate (falls back to a default theme) |
| Scope | `--keep=<plugins>` never skips; `--only=<plugins>` limits candidates |
| Output | Table, `--format=json`, `--report=<file.md>` |
| Manual mode | `start` / `good` / `bad` / `status` / `reset` with a per-browser cookie |
| Multisite | Network-activated and site-activated plugins, `--url=` for the site |

## Compatibility and tests

| Layer | What runs | Where |
|---|---|---|
| Algorithm | PHPUnit with simulated predicates (single, pair, three-way, dependency, flaky, residual); 170 golden vectors | CI, PHP 7.4 / 8.1 / 8.3 |
| Same algorithm in JS | `node --test` replays the PHP vectors step by step | CI, Node 22 |
| Loader and tokens | PHPUnit: forged, tampered, expired, other host/URI, POST, other session | CI |
| Real WordPress | 11 scenarios with fixture plugins (fatal only with another, slow, header breaker, Woo-style extension, flaky, theme conflict, CLI check, manual mode, interrupted run) on `php -S` + MySQL 8 | CI: PHP 7.4 + WP 6.5, PHP 8.1 + latest, PHP 8.3 + latest |
| Multisite + object cache | Subdirectory multisite on nginx + PHP-FPM with Redis Object Cache; alloptions polled during the run | CI |
| Install | `wp package install https://github.com/iammehedi1/wp-bisect.git` | CI, on push to main |

PHPStan level 8 runs on `src/`, the loader and `command.php`.

## Compared with

| Tool | How it isolates | Better when |
|---|---|---|
| wp-bisect | Per-request skips through a signed token; automated checks | Production or staging where deactivating is not acceptable |
| [Objectivco/wp-cli-plugin-bisect](https://github.com/Objectivco/wp-cli-plugin-bisect) | Deactivates half the plugins for real; you judge each step | Local copies where real deactivation is harmless |
| [Health Check & Troubleshooting](https://wordpress.org/plugins/health-check/) | Troubleshooting mode for one logged-in admin; toggled by hand | Clicking through wp-admin without shell access |
| `wp --skip-plugins` | Skips plugins for one WP-CLI process | Problems that reproduce in WP-CLI; wp-bisect uses it for `--cli` |

## Limits and safety

- Needs write access to `wp-content/mu-plugins`. The loader file is never overwritten if another file has its name.
- Drop-ins (`object-cache.php`, `advanced-cache.php`), other must-use plugins and core cannot be skipped. If the failure comes from them the result is "still fails with every candidate skipped".
- A full-page cache or CDN in front of PHP may answer instead of WordPress. Signed requests use a cache-busting query string and the loader sends `no-store`, but an edge rule that ignores both will make the run abort (no echo header). Use `--connect-to=<address>` to go straight to the origin.
- A captured request token can be replayed for its remaining lifetime (at most 120 s), only for the same method, host and URI, and only while the session exists.
- The manual-mode link travels in a query string and can land in access logs. It is single use, is bound to its host and URI, expires after 10 minutes, and only works while the session exists.
- For signed requests, WordPress recovery mode is turned off so a fatal does not pause plugins or email the admin; the loader reports the fatal instead.
- The theme candidate needs an installed fallback theme (`WP_DEFAULT_THEME` or a Twenty-something theme).

## Related tools

- [wp-incident-lab](https://github.com/iammehedi1/wp-incident-lab): practice WordPress incident response on a local lab.
- [wp-hosting-doctor](https://github.com/iammehedi1/wp-hosting-doctor): hosting-level health checks for WordPress.
- [cache-blockers](https://github.com/iammehedi1/cache-blockers): find what stops pages from being cached.
- [slowlog-lens](https://github.com/iammehedi1/slowlog-lens): read PHP-FPM slow logs by plugin.
- [nginx-wp-lint](https://github.com/iammehedi1/nginx-wp-lint): lint nginx configs for WordPress.

## License

MIT. Fonts in `web/fonts` are Atkinson Hyperlegible (SIL OFL 1.1).

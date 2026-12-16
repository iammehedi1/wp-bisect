# Product
<!-- impeccable:product-schema 1 -->

Inferred from the lead's written brief (no interview was possible in this session); every fact below comes from that brief or from the code in this repository.

## Platform
web

## Stack
Delegated (inferred): the explainer is static HTML, CSS and one ES module, served by GitHub Pages under `/wp-bisect/`. It imports `web/bisect.js`, the same algorithm the PHP tests verify, so no framework and no build step.

## Users
WordPress support and hosting engineers, agency developers and site owners in the middle of a "the site broke after an update" ticket. They need the plugin (or plugin pair, or theme) that causes an error, a slow page or a missing element, on a live site they cannot take down.

## Product Purpose
`wp-bisect` is a WP-CLI package that finds the cause by bisection without deactivating anything. Success: the engineer gets a verified minimal cause in about log2(n) + 4 requests, and visitors never notice.

## Positioning
Plugins are skipped per request through a signed, expiring token read by a temporary must-use loader; `active_plugins` is never written. Existing tools either deactivate plugins for real (wp-cli-plugin-bisect), work per user and by hand (Health Check troubleshooting mode), or only cover CLI (`--skip-plugins`).

## Operating Context
Terminal on the server (SSH), a browser for manual mode, a ticket that needs a reproducible answer (Markdown report). Sites range from 5 to 80+ active plugins, often WooCommerce with extensions, sometimes multisite, often behind page caches and object caches.

## Capabilities and Constraints
- Checks: HTTP status, body contains / not contains, PHP fatal (attributed to plugin/theme/core), median TTFB, WP-CLI command exit code.
- Handles plugin dependencies (`Requires Plugins`, WooCommerce extension headers), two-plugin and three-plugin interactions, independent causes, flaky checks (retries), the theme as a candidate.
- Manual mode: `start` / `good` / `bad` / `reset`; output as table, JSON, Markdown.
- The Pages explainer runs synthetic data only and must say so.

## Evidence on Hand
- `tests/vectors/vectors.json`: 170 cases replayed by PHP and JS.
- CI integration runs on real WordPress (single site PHP 7.4/8.1/8.3, multisite with Redis on nginx/PHP-FPM).
- No users, stars, testimonials or benchmarks exist; none may be invented.

## Product Principles
- Safety is the product: never write site state, prove it in tests.
- Show the mechanism, not claims: every number on a page comes from code or committed artifacts.
- Plain technical English, specific numbers, no marketing language.

## Accessibility & Inclusion
WCAG 2.2 AA: contrast, visible focus, keyboard operation, 44px targets, reduced motion respected, no horizontal scroll at 390px.

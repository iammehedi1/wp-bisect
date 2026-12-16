# Release notes

## 2026-12-16: v1.0.1

- Security (low), credit: independent security review (CommandCode). `exchange_link()` documented the manual-mode link as one-time but never marked it used and did not bind it to a URI, so a leaked link could be replayed until expiry to mint several 24-hour cookies. Links now carry a random single-use id, claimed atomically with an exclusive-create marker (`fopen(..., 'x')`) in the session directory, and are bound to host and URI. Markers are removed by `wp bisect reset` and stale-session clean-up.
- Tests: PHPUnit covers a second exchange, a different URI, host, expiry, wrong token kind and non-manual sessions; the `signed_requests_only` integration scenario now requests the link twice and expects `rejected:link` with no cookie.
- Local checks: PHPUnit 388 tests OK; PHPStan level 8 clean; shellcheck clean; `signed_requests_only` and `pair_fatal` pass on WordPress 7.2 / PHP 8.6. CI result: see the v1.0.1 release body.

## 2026-12-16: v1.0.0

Tested commit: `e6e03ce` (code and explainer). The release commit adds these notes and splits the Pages workflow into build and deploy jobs.

**Checks run locally** (macOS, PHP 8.6, Node 24, WP-CLI 3.0.1, WordPress 7.2 on SQLite with `php -S`)

- `vendor/bin/phpunit`: 386 tests, 794 assertions, OK.
- `vendor/bin/phpstan analyse` (level 8): no errors.
- `php bin/generate-vectors.php --check`: 170 cases, invariants hold.
- `npm test`: 172 of 172 pass (JS replays the PHP vectors).
- `shellcheck tests/integration/*.sh`, `actionlint`: clean.
- `tests/integration/run.sh`: 11 of 11 scenarios pass (pair_fatal, single_status, dependency, slow, flaky, theme, cli_check, not_reproduced, keep_only, signed_requests_only, interrupted).
- `node tests/e2e/page.mjs http://127.0.0.1:11181/`: OK at 1440x900 and 390x844, keyboard path OK.

**Checks run in CI**

- PR #1 run https://github.com/iammehedi1/wp-bisect/actions/runs/49791828682: success. PHP 7.4 + WP 6.5, PHP 8.1 + latest, PHP 8.3 + latest each passed 11 of 11 real-WordPress scenarios on MySQL 8; multisite + Redis Object Cache + nginx/PHP-FPM passed 4 of 4 (multisite, object_cache, signed_requests_only, pair_fatal).
- Main after merge: https://github.com/iammehedi1/wp-bisect/actions/runs/49844998037: success, including `wp package install https://github.com/iammehedi1/wp-bisect.git`.
- Main at `e6e03ce`: https://github.com/iammehedi1/wp-bisect/actions/runs/49846330952 (see the release report for its conclusion).

**Pages verification** (published URL https://iammehedi1.github.io/wp-bisect/)

- Page, CSS, JS, `vectors.json` and font return 200.
- Playwright (`node tests/e2e/page.mjs <url>`) at 1440x900 and 390x844: five scenarios reach the expected verdicts, in-browser replay reports all 170 PHP vectors match step for step, no horizontal scroll, no console errors.
- Keyboard: first Tab stop is the skip link; scenario, retries, theme, Run and Step are reachable; Enter on Step runs a step; focus outline visible.
- `impeccable detect`: two warnings that tables sit flush in their bordered frames (intended: the cells carry the padding) and one advisory.

**Publication**

- Published: tag `v1.0.0` with these notes as the release body.
- Verified: release page and Pages URL load; install from the GitHub URL passes in CI.

**Blockers:** none.

**Next**

- Run the explainer's Playwright check in CI (it runs locally against the published URL today).
- Design documentation: DESIGN.md and `.impeccable/design.json` were not written; a separate finish review of the explainer was not done.
- Matrix: add PHP 8.4 and a WordPress trunk cell once runner time allows.
- Manual mode on multisite subdomain installs is covered by unit tests only, not by a CI scenario.

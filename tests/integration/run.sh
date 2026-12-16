#!/usr/bin/env bash
# PHP snippets for `wp eval` and literal backticks are single-quoted on purpose.
# shellcheck disable=SC2016
# End-to-end scenarios against a real WordPress site with the fixture plugins.
#
# Usage: WP="wp --path=/srv/wp" SITE_URL=http://127.0.0.1:11180 tests/integration/run.sh [scenario...]
#
# The site must already be installed, with tests/fixtures/plugins/* in wp-content/plugins,
# tests/fixtures/themes/* in wp-content/themes, and wp-bisect loaded (wp package install,
# or WP="wp --require=/path/to/command.php ..."). Each scenario activates its own plugin
# set for real (that is lab setup, not wp-bisect), runs wp bisect, and asserts on the JSON.
set -euo pipefail

: "${WP:?set WP, e.g. WP=\"wp --path=/srv/wp\"}"
: "${SITE_URL:?set SITE_URL}"
OUT="${OUT:-$(mktemp -d)}"
mkdir -p "$OUT"
MU_DIR="$($WP eval 'echo WPMU_PLUGIN_DIR;' --skip-plugins --skip-themes)"
PASS=0
FAILED=()

NOISE=(fixture-noise-{01,02,03,04,05,06,07,08,09,10,11,12})

lab() { # lab <plugins...>: activate exactly these plugins (lab setup only).
  $WP plugin deactivate --all --skip-plugins --quiet >/dev/null 2>&1 || true
  # shellcheck disable=SC2086
  $WP plugin activate "$@" --skip-plugins --quiet
  $WP theme activate twentytwentyfour --skip-plugins --quiet
  rm -f "$(php -r 'echo sys_get_temp_dir();')/fixture-flaky-counter"
}

snapshot() { # Raw database value of active_plugins, read without loading plugins.
  $WP eval 'global $wpdb; echo $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name=\"active_plugins\"");' --skip-plugins --skip-themes
}

bisect() { # bisect <name> <expected exit> <args...>: runs wp bisect, keeps JSON in $OUT/<name>.json
  local name=$1 want=$2; shift 2
  local code=0
  $WP --skip-plugins bisect run "$@" --format=json >"$OUT/$name.json" 2>"$OUT/$name.log" || code=$?
  if [[ $code != "$want" ]]; then
    echo "  exit $code, expected $want"; cat "$OUT/$name.log"; return 1
  fi
}

causes() { jq -c '[.causes[].plugins]' "$OUT/$1.json"; }

expect_eq() { # expect_eq <what> <got> <want>
  if [[ "$2" != "$3" ]]; then echo "  $1: got $2, want $3"; return 1; fi
}

no_leftovers() {
  if [[ -e "$MU_DIR/000-wp-bisect-loader.php" || -e "$MU_DIR/wp-bisect" ]]; then
    echo "  wp-bisect files left in $MU_DIR"; ls -la "$MU_DIR"; return 1
  fi
}

scenario_pair_fatal() {
  # Two plugins that fatal only together. wp itself cannot load with both active,
  # so this also covers reading active_plugins under `wp --skip-plugins`.
  lab fixture-pair-a fixture-pair-b fixture-companion "${NOISE[@]}"
  local before; before=$(snapshot)
  bisect pair 0 /
  expect_eq causes "$(causes pair)" '[["fixture-pair-a","fixture-pair-b"]]'
  jq -e '.causes[0].fatal | test("Cannot redeclare")' "$OUT/pair.json" >/dev/null || { echo "  fatal not attributed"; return 1; }
  jq -e '[.steps[] | select(.phase=="search")] | length > 0' "$OUT/pair.json" >/dev/null
  # The companion fixture tried to re-activate a skipped plugin during signed requests.
  expect_eq active_plugins "$(snapshot)" "$before"
  no_leftovers
}

scenario_single_status() {
  lab fixture-header-breaker fixture-companion "${NOISE[@]}"
  bisect status403 0 / --status=200
  expect_eq causes "$(causes status403)" '[["fixture-header-breaker"]]'
  jq -e '.steps[0].evidence | test("HTTP 403")' "$OUT/status403.json" >/dev/null
  no_leftovers
}

scenario_dependency() {
  # fixture-shop-ext fatals if loaded without fixture-shop; the closure must prevent that.
  lab fixture-shop fixture-shop-ext "${NOISE[@]}"
  bisect dependency 0 / --not-contains=SHOP-EXT-BROKEN-CHECKOUT
  expect_eq causes "$(causes dependency)" '[["fixture-shop-ext"]]'
  expect_eq requires "$(jq -c '.causes[0].requires' "$OUT/dependency.json")" '["fixture-shop"]'
  if jq -e '[.steps[].evidence | select(test("fixture_shop_version"))] | length > 0' "$OUT/dependency.json" >/dev/null; then
    echo "  a step loaded the extension without its dependency"; return 1
  fi
  no_leftovers
}

scenario_slow() {
  lab fixture-slow "${NOISE[@]}"
  bisect slow 0 / --max-ttfb=400 --samples=3
  expect_eq causes "$(causes slow)" '[["fixture-slow"]]'
  jq -e '[.steps[] | select(.failed) | .evidence | test("median TTFB")] | all' "$OUT/slow.json" >/dev/null
  no_leftovers
}

scenario_flaky() {
  lab fixture-flaky "${NOISE[@]}"
  bisect flaky 0 / --retries=2
  expect_eq causes "$(causes flaky)" '[["fixture-flaky"]]'
  jq -e '[.steps[].attempts] | max > 1' "$OUT/flaky.json" >/dev/null
  no_leftovers
}

scenario_theme() {
  lab "${NOISE[@]}"
  $WP theme activate fixture-theme --skip-plugins --quiet
  bisect theme 0 / --theme --not-contains=THEME-CONFLICT
  expect_eq causes "$(causes theme)" '[["theme:fixture-theme","fixture-noise-05"]]'
  expect_eq stylesheet "$($WP option get stylesheet --skip-plugins)" fixture-theme
  no_leftovers
}

scenario_cli_check() {
  lab fixture-pair-a fixture-pair-b "${NOISE[@]}"
  bisect cli 0 --cli="option get home"
  expect_eq causes "$(causes cli)" '[["fixture-pair-a","fixture-pair-b"]]'
  expect_eq mode "$(jq -r .mode "$OUT/cli.json")" cli
  no_leftovers
}

scenario_not_reproduced() {
  lab "${NOISE[@]}"
  bisect clean 2 / --status=200
  expect_eq status "$(jq -r .status "$OUT/clean.json")" not_reproduced
  no_leftovers
}

scenario_keep_only() {
  lab fixture-header-breaker "${NOISE[@]}"
  bisect keep 3 / --status=200 --keep=fixture-header-breaker
  expect_eq status "$(jq -r .status "$OUT/keep.json")" reproduces_without_candidates
  bisect only 0 / --status=200 --only=fixture-header-breaker,fixture-noise-01
  expect_eq candidates "$(jq -c '[.candidates[].id]' "$OUT/only.json")" '["fixture-header-breaker","fixture-noise-01"]'
}

scenario_signed_requests_only() {
  # Manual mode keeps a session open, so the loader is installed while we probe it.
  lab fixture-header-breaker "${NOISE[@]}"
  $WP --skip-plugins bisect start / >"$OUT/manual-start.log"
  local link jar="$OUT/cookies.txt" h
  link=$(grep -o 'http[^ ]*wp_bisect_link=[^ ]*' "$OUT/manual-start.log")
  [[ -f "$MU_DIR/000-wp-bisect-loader.php" ]] || { echo "  loader not installed"; return 1; }

  # A visitor: untouched (the breaker still answers 403, no wp-bisect header).
  h=$(curl -s -D - -o /dev/null "$SITE_URL/")
  grep -q '^HTTP/1.[01] 403' <<<"$h" || { echo "  visitor saw: $h"; return 1; }
  if grep -qi '^x-wp-bisect' <<<"$h"; then echo "  visitor response has wp-bisect headers"; return 1; fi

  # Forged and replayed tokens are refused and change nothing.
  h=$(curl -s -D - -o /dev/null -H 'X-WP-Bisect: v1.e30.AAAA' "$SITE_URL/")
  grep -qi '^x-wp-bisect: rejected:bad-signature' <<<"$h" || { echo "  forged token: $h"; return 1; }
  grep -q '^HTTP/1.[01] 403' <<<"$h"
  h=$(curl -s -D - -o /dev/null -X POST -b "wp_bisect=v1.e30.AAAA" "$SITE_URL/")
  if grep -qi '^x-wp-bisect-skipped' <<<"$h"; then echo "  POST was affected"; return 1; fi

  # The one-time link sets the cookie; then this browser alone gets the step's skip set.
  curl -s -o /dev/null -c "$jar" "$link"
  grep -q wp_bisect "$jar" || { echo "  link did not set a cookie"; return 1; }
  # Single use: the same link is refused the second time and sets no cookie.
  h=$(curl -s -D - -o /dev/null "$link")
  grep -qi 'x-wp-bisect: rejected:link' <<<"$h" || { echo "  link was accepted twice"; return 1; }
  if grep -qi 'set-cookie: wp_bisect' <<<"$h"; then echo "  second exchange set a cookie"; return 1; fi
  local step=0
  while grep -q 'run `wp bisect good` or `wp bisect bad`' <(tail -n 3 "$OUT/manual-$step.log" 2>/dev/null || cat "$OUT/manual-start.log"); do
    h=$(curl -s -D - -o /dev/null -b "$jar" "$SITE_URL/")
    grep -qi '^x-wp-bisect: manual-' <<<"$h" || { echo "  cookie request not signed: $h"; return 1; }
    step=$((step + 1))
    if grep -q '^HTTP/1.[01] 403' <<<"$h"; then
      $WP --skip-plugins bisect bad >"$OUT/manual-$step.log"
    else
      $WP --skip-plugins bisect good >"$OUT/manual-$step.log"
    fi
    [[ $step -lt 40 ]] || { echo "  manual mode did not finish"; return 1; }
  done
  grep -q 'Culprit: fixture-header-breaker' "$OUT/manual-$step.log" || { cat "$OUT/manual-$step.log"; return 1; }
  $WP --skip-plugins bisect reset >/dev/null
  no_leftovers
  # After reset the old cookie does nothing.
  h=$(curl -s -D - -o /dev/null -b "$jar" "$SITE_URL/")
  if grep -qi '^x-wp-bisect: manual' <<<"$h"; then echo "  cookie still works after reset"; return 1; fi
}

scenario_interrupted() {
  lab fixture-slow "${NOISE[@]}"
  # Ctrl-C: the signal handler removes the files.
  $WP --skip-plugins bisect run / --max-ttfb=400 --samples=3 --format=json >/dev/null 2>&1 &
  local pid=$!
  for _ in $(seq 1 50); do [[ -e "$MU_DIR/000-wp-bisect-loader.php" ]] && break; sleep 0.2; done
  [[ -e "$MU_DIR/000-wp-bisect-loader.php" ]] || { echo "  run never installed the loader"; return 1; }
  sleep 1
  kill -INT "$pid"; wait "$pid" || true
  no_leftovers

  # kill -9: files stay, the next command sees the dead pid and removes them.
  $WP --skip-plugins bisect run / --max-ttfb=400 --samples=3 --format=json >/dev/null 2>&1 &
  pid=$!
  for _ in $(seq 1 50); do [[ -e "$MU_DIR/000-wp-bisect-loader.php" ]] && break; sleep 0.2; done
  sleep 1
  kill -9 "$pid"; wait "$pid" || true
  [[ -e "$MU_DIR/000-wp-bisect-loader.php" ]] || { echo "  expected leftovers after kill -9"; return 1; }
  $WP --skip-plugins bisect status >"$OUT/status.log"
  grep -q 'Run session' "$OUT/status.log"
  bisect after-kill 2 / --status=200 --only=fixture-noise-01
  grep -q 'interrupted' "$OUT/after-kill.log" || { echo "  stale session not reported"; return 1; }
  no_leftovers
}

network_snapshot() { # Raw active_sitewide_plugins from wp_sitemeta.
  $WP eval 'global $wpdb; echo $wpdb->get_var("SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key=\"active_sitewide_plugins\"");' --skip-plugins --skip-themes
}

scenario_multisite() {
  # One plugin network-activated, its conflicting partner active on a subsite only.
  : "${SITE2_URL:?multisite scenario needs SITE2_URL}"
  lab "${NOISE[@]}"
  $WP plugin activate fixture-pair-a --network --skip-plugins --quiet
  $WP --url="$SITE2_URL" plugin activate fixture-pair-b "${NOISE[@]}" --skip-plugins --quiet
  local net s2 main
  net=$(network_snapshot); s2=$($WP --url="$SITE2_URL" eval 'global $wpdb; echo $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name=\"active_plugins\"");' --skip-plugins --skip-themes)
  main=$(snapshot)
  local code=0
  $WP --url="$SITE2_URL" --skip-plugins bisect run / --format=json >"$OUT/multisite.json" 2>"$OUT/multisite.log" || code=$?
  expect_eq exit "$code" 0 || { cat "$OUT/multisite.log"; return 1; }
  expect_eq target "$(jq -r .target "$OUT/multisite.json")" "$SITE2_URL/"
  expect_eq causes "$(causes multisite)" '[["fixture-pair-a","fixture-pair-b"]]'
  expect_eq network-flag "$(jq -c '[.causes[0].details[] | .network]' "$OUT/multisite.json")" '[true,false]'
  expect_eq active_sitewide_plugins "$(network_snapshot)" "$net"
  expect_eq site2-active_plugins "$($WP --url="$SITE2_URL" eval 'global $wpdb; echo $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name=\"active_plugins\"");' --skip-plugins --skip-themes)" "$s2"
  expect_eq main-active_plugins "$(snapshot)" "$main"
  # The main site never had pair-b and kept answering normally.
  curl -sf -o /dev/null "$SITE_URL/"
  $WP plugin deactivate fixture-pair-a --network --skip-plugins --quiet
  no_leftovers
}

scenario_object_cache() {
  # With a persistent object cache, alloptions (which holds active_plugins) is cached.
  # Poll the cache while bisect runs: it must never hold a reduced list.
  [[ "$($WP eval 'echo wp_using_ext_object_cache() ? "yes" : "no";' --skip-plugins --skip-themes)" == yes ]] || { echo "  no persistent object cache"; return 1; }
  lab fixture-pair-a fixture-pair-b fixture-companion "${NOISE[@]}"
  local db cached code=0 samples=0 bad=0
  db=$(snapshot)
  read_cache() { $WP eval '$a = wp_cache_get("alloptions", "options"); echo is_array($a) && isset($a["active_plugins"]) ? $a["active_plugins"] : "MISS";' --skip-plugins --skip-themes; }
  $WP --skip-plugins bisect run / --format=json >"$OUT/object-cache.json" 2>"$OUT/object-cache.log" &
  local pid=$!
  while kill -0 "$pid" 2>/dev/null; do
    cached=$(read_cache)
    samples=$((samples + 1))
    if [[ "$cached" != MISS && "$cached" != "$db" ]]; then bad=$((bad + 1)); echo "  cache held: $cached"; fi
  done
  wait "$pid" || code=$?
  expect_eq exit "$code" 0 || { cat "$OUT/object-cache.log"; return 1; }
  expect_eq causes "$(causes object-cache)" '[["fixture-pair-a","fixture-pair-b"]]'
  echo "  polled the object cache $samples times during the run"
  expect_eq reduced-cache-reads "$bad" 0
  expect_eq db "$(snapshot)" "$db"
  cached=$(read_cache)
  [[ "$cached" == MISS || "$cached" == "$db" ]] || { echo "  cache after run: $cached"; return 1; }
  no_leftovers
}

ALL=(pair_fatal single_status dependency slow flaky theme cli_check not_reproduced keep_only signed_requests_only interrupted)
if [[ $# -gt 0 ]]; then RUN=("$@"); else RUN=("${ALL[@]}"); fi
for s in "${RUN[@]}"; do
  printf '%-24s ' "$s"
  start=$(date +%s)
  # Not inside `if`: errexit must stay active in the scenario.
  set +e
  ( set -e; "scenario_$s" ) >"$OUT/$s.out" 2>&1
  rc=$?
  set -e
  if [[ $rc -eq 0 ]]; then
    PASS=$((PASS + 1)); echo "ok ($(( $(date +%s) - start ))s)"
  else
    FAILED+=("$s"); echo "FAIL"; sed 's/^/    /' "$OUT/$s.out"
  fi
done
echo "$PASS passed, ${#FAILED[@]} failed. Artifacts: $OUT"
[[ ${#FAILED[@]} -eq 0 ]]

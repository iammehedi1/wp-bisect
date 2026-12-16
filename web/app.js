// Simulator for the explainer. The bisection itself is bisect.js, the same
// module tests/js/vectors.test.mjs checks against the PHP implementation.
import { Bisector, evaluate, STATUS } from './bisect.js';

const PLUGINS = [
  'woocommerce', 'wc-fancy-checkout', 'wc-shipping-zones-pro', 'wc-invoice-maker',
  'acme-seo', 'acme-forms', 'fast-cache-lite', 'image-squeeze', 'lazy-media',
  'redirect-manager', 'security-shield', 'smtp-mailer', 'nightly-backup',
  'social-share-bar', 'cookie-consent-kit', 'analytics-bridge', 'related-posts-plus',
  'custom-fields-lab', 'page-builder-x', 'builder-addons-x', 'multilingual-switch',
  'membership-gate', 'events-calendar-lite', 'maintenance-mode-kit',
];
const DEPS = {
  'wc-fancy-checkout': ['woocommerce'], 'wc-shipping-zones-pro': ['woocommerce'],
  'wc-invoice-maker': ['woocommerce'], 'builder-addons-x': ['page-builder-x'],
};
const THEME = 'theme:shopline';

// bad: sets that fail together. flaky: attempt outcomes cycled while the bad set is active.
const SCENARIOS = [
  { id: 'fatal', label: 'PHP fatal on every page', path: '/', bad: [['image-squeeze']],
    check: '--status=200', evidence: 'PHP fatal in image-squeeze/includes/resize.php:88: Call to undefined function imagewebp()' },
  { id: 'pair', label: 'Fatal only when two plugins meet', path: '/', bad: [['acme-seo', 'page-builder-x']],
    check: '--status=200', evidence: 'Cannot redeclare function acme_breadcrumbs() (previously declared in page-builder-x)' },
  { id: 'woo', label: 'Checkout button missing', path: '/checkout/', bad: [['wc-fancy-checkout']],
    check: '--contains="Place order"', evidence: 'Body lacks "Place order". woocommerce stays active in every lane that tests wc-fancy-checkout.' },
  { id: 'slow', label: 'Slow first byte', path: '/', bad: [['related-posts-plus']],
    check: '--max-ttfb=800 --samples=5', evidence: 'Median TTFB 1,480 ms over 5 samples, threshold 800 ms' },
  { id: 'flaky', label: 'Error on every third request', path: '/', bad: [['redirect-manager']], flaky: [false, false, true],
    check: '--status=200', evidence: 'HTTP 500 on one attempt in three. Try 0 retries, then 2.' },
  { id: 'theme', label: 'Theme and plugin conflict', path: '/', bad: [[THEME, 'social-share-bar']], theme: true,
    check: '--status=200', evidence: 'Fatal in themes/shopline/functions.php when social-share-bar is active' },
  { id: 'two', label: 'Two separate culprits', path: '/', bad: [['security-shield'], ['analytics-bridge']],
    check: '--status=200', evidence: 'security-shield returns 403; analytics-bridge fatals. Fixing one still leaves a failure.' },
  { id: 'three', label: 'Three plugins together', path: '/', bad: [['acme-seo', 'smtp-mailer', 'events-calendar-lite']],
    check: '--status=200', evidence: 'Fails only when all three are active' },
  { id: 'core', label: 'Not a plugin at all', path: '/', always: true,
    check: '--status=200', evidence: 'The page fails even with every plugin skipped (a drop-in, mu-plugin, core or server problem)' },
];

const $ = (id) => document.getElementById(id);
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const st = { scenario: SCENARIOS[0], b: null, lanes: [], attempts: 0, timer: null, key: null };

function candidates() {
  return $('theme').checked ? [...PLUGINS, THEME] : PLUGINS;
}

// The theme is always active when it is not a candidate.
function fails(active) {
  const s = st.scenario;
  if (s.always) return true;
  const on = new Set(active);
  if (!$('theme').checked) on.add(THEME);
  return s.bad.some((set) => set.every((id) => on.has(id)));
}

function attempt(active) {
  const truth = fails(active);
  const f = st.scenario.flaky;
  return () => {
    st.attempts++;
    return truth ? (f ? f[(st.counter++) % f.length] : true) : false;
  };
}

function command() {
  const s = st.scenario;
  const r = Number($('retries').value);
  return `wp bisect run ${s.path} ${s.check}${r ? ` --retries=${r}` : ''}${$('theme').checked ? ' --theme' : ''}`;
}

function reset() {
  stop();
  st.b = new Bisector(candidates(), DEPS);
  st.lanes = [];
  st.attempts = 0;
  st.counter = 0;
  $('cmd').textContent = command();
  $('stat-candidates').textContent = st.b.candidates.length;
  $('stat-bound').textContent = Math.ceil(Math.log2(st.b.candidates.length)) + 4;
  $('now').textContent = 'Press Run or Step. Step 1 requests the page with every candidate active, and it must fail.';
  $('verdict').innerHTML = '<p class="muted">No verdict yet.</p>';
  $('request').firstChild.textContent = 'No request yet.';
  render();
  sync();
}

const PHASE_TEXT = {
  all: 'Every candidate active: does the failure reproduce?',
  none: 'Every candidate skipped: is it a plugin problem at all?',
  search: 'Binary search: keep a prefix of the list active, skip the rest.',
  confirm: 'Confirm: only the suspect set active.',
  minimize: 'Minimize: drop one member and see if it still fails.',
  verify: 'Verify: skip only the culprits; the page must pass.',
};

function step() {
  const b = st.b;
  const active = b.next();
  if (active === null) return false;
  const phase = b.phase();
  const ev = evaluate(attempt(active), Number($('retries').value));
  b.record(ev.failed);
  const skipped = b.candidates.filter((id) => !active.includes(id));
  st.lanes.push({ active: new Set(active), failed: ev.failed, phase, attempts: ev.attempts });
  const n = st.lanes.length;
  $('now').textContent = `Step ${n}. ${PHASE_TEXT[phase] || ''} ${active.length} active, ${skipped.length} skipped: ${ev.failed ? 'fails' : 'passes'}${ev.attempts > 1 ? ` (${ev.attempts} attempts)` : ''}.`;
  showRequest(skipped, n);
  render();
  if (b.done()) verdict();
  sync();
  return !b.done();
}

function verdict() {
  const b = st.b;
  const s = b.status();
  const v = $('verdict');
  const name = (id) => (id === THEME ? 'theme shopline' : id);
  let html = '';
  if (s === STATUS.FOUND) {
    const causes = b.causes();
    html = causes.map((c) => `<p class="v-found"><strong>${c.length > 1 ? 'Conflict (fails only together)' : 'Culprit'}:</strong> ${c.map(name).join(' + ')}</p>`).join('');
    html += `<p>Evidence (synthetic): ${st.scenario.evidence}</p>`;
    html += b.residual() ? '<p>Still failing after three causes: stopped and reported as residual.</p>'
      : '<p>Verified: with only the plugins above skipped, the check passes.</p>';
    const truth = (st.scenario.bad || []).map((x) => x.filter((id) => $('theme').checked || id !== THEME).sort().join('+')).sort().join(',');
    const got = causes.map((c) => [...c].sort().join('+')).sort().join(',');
    if (truth !== got) html += '<p class="v-warn">This does not match the planted cause. Flaky checks without retries mislead the search, and a theme that is not a candidate cannot be blamed. Change the settings and run again.</p>';
  } else if (s === STATUS.NOT_REPRODUCED) {
    html = '<p class="v-warn"><strong>Not reproduced:</strong> the check passed with every plugin active. Exit code 2.</p>';
  } else if (s === STATUS.NOT_CANDIDATES) {
    html = '<p class="v-warn"><strong>Not caused by the candidates:</strong> it still fails with all of them skipped. Exit code 3.</p>';
  } else {
    html = '<p class="v-warn"><strong>Inconclusive:</strong> results contradicted each other. Add retries. Exit code 4.</p>';
  }
  v.innerHTML = html;
  const culprits = new Set(s === STATUS.FOUND ? b.causes().flat() : []);
  document.querySelectorAll('#gel-body tr').forEach((tr) => tr.classList.toggle('culprit', culprits.has(tr.dataset.id)));
}

function render() {
  const ids = st.b.candidates;
  const head = $('gel-head');
  head.innerHTML = '<th scope="col" class="ladder">Plugin</th>' + st.lanes.map((l, i) =>
    `<th scope="col" class="lane ${l.failed ? 'fail' : 'pass'}" title="${l.phase}"><span class="n">${i + 1}</span><span class="r">${l.failed ? 'fail' : 'pass'}</span></th>`).join('');
  const last = st.lanes.length - 1;
  $('gel-body').innerHTML = ids.map((id) => `<tr data-id="${id}"><th scope="row" class="ladder">${id === THEME ? 'theme: shopline' : id}</th>` +
    st.lanes.map((l, i) => `<td class="${l.failed ? 'fail' : 'pass'}${i === last ? ' new' : ''}">${l.active.has(id) ? '<span class="band" aria-label="active"></span>' : '<span class="sr">skipped</span>'}</td>`).join('') + '</tr>').join('');
  $('stat-steps').textContent = st.lanes.length;
  $('stat-requests').textContent = st.attempts;
  const sc = $('gel-scroll');
  sc.scrollLeft = sc.scrollWidth;
}

const b64url = (bytes) => btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

async function showRequest(skip, n) {
  const out = $('request').firstChild;
  const uri = `${st.scenario.path}?wp-bisect=${Math.random().toString(16).slice(2, 10)}`;
  const claims = { k: 'req', exp: Math.floor(Date.now() / 1000) + 120, m: 'GET', h: 'shop.example.test', u: uri,
    skip: skip.filter((id) => id !== THEME), theme: skip.includes(THEME), step: n, sid: 'demo' };
  const payload = b64url(new TextEncoder().encode(JSON.stringify(claims)));
  let sig = '(Web Crypto unavailable in this context)';
  try {
    if (!st.key) st.key = await crypto.subtle.importKey('raw', crypto.getRandomValues(new Uint8Array(32)), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    sig = b64url(new Uint8Array(await crypto.subtle.sign('HMAC', st.key, new TextEncoder().encode('v1.' + payload))));
  } catch { /* keep placeholder */ }
  if (st.lanes.length !== n) return;
  out.textContent = `GET ${uri} HTTP/1.1\nHost: shop.example.test\nX-WP-Bisect: v1.${payload}.${sig}\n\n# decoded claims\n${JSON.stringify(claims, null, 2)}`;
}

function sync() {
  const done = st.b.done();
  $('step').disabled = done || st.timer !== null;
  $('run').textContent = st.timer !== null ? 'Pause' : 'Run';
  $('run').disabled = done;
}

function stop() {
  if (st.timer !== null) clearTimeout(st.timer);
  st.timer = null;
}

function run() {
  if (st.timer !== null) { stop(); sync(); return; }
  const tick = () => {
    st.timer = null;
    if (step()) { st.timer = setTimeout(tick, reduced.matches ? 150 : 450); }
    sync();
  };
  st.timer = setTimeout(tick, 0);
  sync();
}

function scenarioList() {
  $('scenario-list').innerHTML = SCENARIOS.map((s, i) =>
    `<label class="opt"><input type="radio" name="scenario" value="${s.id}"${i === 0 ? ' checked' : ''}><span>${s.label}</span></label>`).join('');
  $('scenario-list').addEventListener('change', (e) => {
    st.scenario = SCENARIOS.find((s) => s.id === e.target.value);
    if (st.scenario.flaky && $('retries').value === '0') $('retries').value = '2';
    if (st.scenario.theme) $('theme').checked = true;
    reset();
  });
}

async function replay() {
  const out = $('replay-out');
  $('replay').disabled = true;
  out.textContent = 'Loading vectors.json…';
  try {
    const res = await fetch('vectors.json');
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const { cases } = await res.json();
    let ok = 0;
    const bad = [];
    for (const c of cases) {
      const b = new Bisector(c.candidates, c.deps, c.max_causes);
      const pat = c.predicate.flaky_pattern;
      let k = 0;
      const masks = [];
      let a;
      while ((a = b.next()) !== null) {
        const truth = c.predicate.fail_always || c.predicate.bad_sets.some((s) => s.every((id) => a.includes(id)));
        const ev = evaluate(() => (truth ? (pat ? pat[k++ % pat.length] : true) : false), c.retries);
        masks.push(b.candidates.map((id) => (a.includes(id) ? '1' : '0')).join(''));
        b.record(ev.failed);
      }
      const same = b.status() === c.result.status && JSON.stringify(b.causes()) === JSON.stringify(c.result.causes)
        && masks.join() === c.result.steps.map((s) => s.mask).join();
      if (same) ok++; else bad.push(c.name);
    }
    out.textContent = bad.length ? `${ok} of ${cases.length} match. Different: ${bad.join(', ')}` : `All ${cases.length} scenarios match the PHP run, step for step.`;
    out.className = bad.length ? 'v-warn' : 'v-ok';
  } catch (e) {
    out.textContent = `Could not load the vectors (${e.message}).`;
    out.className = 'v-warn';
  }
  $('replay').disabled = false;
}

scenarioList();
$('run').addEventListener('click', run);
$('step').addEventListener('click', () => { step(); });
$('reset').addEventListener('click', reset);
$('retries').addEventListener('change', reset);
$('theme').addEventListener('change', reset);
$('replay').addEventListener('click', replay);
reset();

// Replays tests/vectors/vectors.json (written by the PHP implementation) against
// web/bisect.js. Any divergence between the two implementations fails here.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { Bisector, evaluate } from '../../web/bisect.js';

const { cases } = JSON.parse(readFileSync(new URL('../vectors/vectors.json', import.meta.url)));

const fails = (pred, active) =>
  pred.fail_always || pred.bad_sets.some((bad) => bad.every((id) => active.includes(id)));

function run(c) {
  const b = new Bisector(c.candidates, c.deps, c.max_causes);
  const pattern = c.predicate.flaky_pattern;
  let counter = 0;
  const steps = [];
  let active;
  while ((active = b.next()) !== null) {
    const truth = fails(c.predicate, active);
    const ev = evaluate(() => (truth ? (pattern ? pattern[counter++ % pattern.length] : true) : false), c.retries);
    steps.push({
      phase: b.phase(),
      mask: b.candidates.map((id) => (active.includes(id) ? '1' : '0')).join(''),
      failed: ev.failed,
      attempts: ev.attempts,
    });
    b.record(ev.failed);
  }
  return { status: b.status(), causes: b.causes(), residual: b.residual(), order: b.candidates, steps };
}

test('vectors.json has hand-written and random cases', () => {
  assert.ok(cases.length >= 150);
  assert.ok(cases.filter((c) => c.expect).length >= 15);
});

for (const c of cases) {
  test(`JS matches PHP: ${c.name}`, () => {
    assert.deepStrictEqual(run(c), c.result);
  });
}

test('dependency closure and removal', () => {
  const b = new Bisector(['ext', 'other', 'woo'], { ext: ['woo'] });
  assert.deepStrictEqual(b.candidates, ['woo', 'ext', 'other']);
  assert.deepStrictEqual(b.closure(['ext']), ['woo', 'ext']);
  assert.deepStrictEqual(b.without(b.candidates, ['woo']), ['other']);
});

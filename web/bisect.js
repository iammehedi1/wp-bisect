// Port of src/Bisector.php. Both are checked against tests/vectors/*.json, so
// any change here must be made in the PHP class too (and the other way round).

export const STATUS = {
  FOUND: 'found',
  NOT_REPRODUCED: 'not_reproduced',
  NOT_CANDIDATES: 'reproduces_without_candidates',
  INCONCLUSIVE: 'inconclusive',
};

export function topoSort(ids, deps) {
  const out = [];
  const state = new Map();
  const visit = (id) => {
    if (state.has(id)) return;
    state.set(id, 1);
    for (const req of deps[id] || []) visit(req);
    state.set(id, 2);
    out.push(id);
  };
  ids.forEach(visit);
  return out;
}

// Same policy as Bisector::evaluate(): fail on the first failing attempt.
export function evaluate(attempt, retries) {
  let n = 0;
  do {
    n++;
    if (attempt()) return { failed: true, attempts: n };
  } while (n <= retries);
  return { failed: false, attempts: n };
}

export class Bisector {
  constructor(candidates, deps = {}, maxCauses = 3) {
    if (new Set(candidates).size !== candidates.length) throw new Error('Candidate ids must be unique.');
    this.deps = {};
    for (const [id, required] of Object.entries(deps)) {
      if (candidates.includes(id)) this.deps[id] = required.filter((r) => candidates.includes(r));
    }
    this.candidates = topoSort([...candidates], this.deps);
    this.maxCauses = Math.max(1, maxCauses | 0);
    this.s = {
      phase: 'all', base: [...this.candidates], found: [], pool: [], lo: 0, hi: 0,
      minI: 0, causes: [], status: null, pending: null, steps: 0, residual: false, known: {},
    };
  }

  done() { return this.s.status !== null; }
  status() { return this.s.status; }
  causes() { return this.s.causes; }
  residual() { return this.s.residual; }
  phase() { return this.s.phase; }
  steps() { return this.s.steps; }

  next() {
    if (this.done()) return null;
    for (let guard = 0; guard < 10000; guard++) {
      if (this.s.pending === null) this.s.pending = this.plan();
      if (this.done()) return null;
      const key = this.s.pending.join(',');
      if (!Object.prototype.hasOwnProperty.call(this.s.known, key)) return this.s.pending;
      this.s.pending = null;
      this.advance(this.s.known[key]);
    }
    throw new Error('next() did not converge.');
  }

  record(failed) {
    if (this.next() === null) throw new Error('Nothing to record: the bisection is finished.');
    this.s.known[this.s.pending.join(',')] = !!failed;
    this.s.pending = null;
    this.s.steps++;
    this.advance(!!failed);
  }

  advance(failed) {
    const s = this.s;
    switch (s.phase) {
      case 'all':
        if (!failed) return this.finish(STATUS.NOT_REPRODUCED);
        s.phase = 'none';
        return;
      case 'none':
        if (failed) return this.finish(STATUS.NOT_CANDIDATES);
        return this.startSearch(this.candidates);
      case 'search': {
        const mid = Math.floor((s.lo + s.hi) / 2);
        if (failed) s.hi = mid; else s.lo = mid;
        return;
      }
      case 'confirm':
        if (failed) return this.startMinimize();
        s.phase = 'search';
        s.lo = 0;
        s.hi = s.pool.length;
        return;
      case 'minimize': {
        const member = s.found[s.minI];
        if (failed) {
          s.found = s.found.filter((id) => id !== member);
          s.minI = 0;
        } else {
          s.minI++;
        }
        return;
      }
      case 'verify':
        s.causes.push(s.found);
        if (!failed) return this.finish(STATUS.FOUND);
        if (s.causes.length >= this.maxCauses) {
          s.residual = true;
          return this.finish(STATUS.FOUND);
        }
        s.base = this.without(s.base, s.causes.flat());
        return this.startSearch(s.base);
      default:
        throw new Error('Unknown phase ' + s.phase);
    }
  }

  plan() {
    const s = this.s;
    if (s.steps > 6 * (this.candidates.length + 2) * this.maxCauses) {
      this.finish(STATUS.INCONCLUSIVE);
      return null;
    }
    for (let guard = 0; guard < 1000; guard++) {
      switch (s.phase) {
        case 'all':
          return [...this.candidates];
        case 'none':
          return [];
        case 'search': {
          if (s.hi - s.lo > 1) {
            const mid = Math.floor((s.lo + s.hi) / 2);
            return this.closure([...s.found, ...s.pool.slice(0, mid)]);
          }
          if (s.hi < 1) {
            this.finish(STATUS.INCONCLUSIVE);
            return null;
          }
          const culprit = s.pool[s.hi - 1];
          s.found = [...s.found, culprit];
          s.pool = s.pool.slice(0, s.hi - 1);
          if (s.pool.length === 0) {
            this.startMinimize();
            break;
          }
          s.phase = 'confirm';
          break;
        }
        case 'confirm':
          return this.closure(s.found);
        case 'minimize': {
          let planned = null;
          while (s.minI < s.found.length) {
            const member = s.found[s.minI];
            const rest = s.found.filter((id) => id !== member);
            const set = this.closure(rest);
            if (set.includes(member) || rest.length === 0) {
              s.minI++;
              continue;
            }
            planned = set;
            break;
          }
          if (planned) return planned;
          s.found = this.order(s.found);
          s.phase = 'verify';
          break;
        }
        case 'verify':
          return this.without(s.base, [...s.causes.flat(), ...s.found]);
        default:
          throw new Error('Unknown phase ' + s.phase);
      }
    }
    throw new Error('Planner did not converge.');
  }

  startSearch(base) {
    Object.assign(this.s, { phase: 'search', found: [], pool: [...base], lo: 0, hi: base.length });
  }

  startMinimize() {
    this.s.phase = 'minimize';
    this.s.minI = 0;
  }

  finish(status) {
    this.s.status = status;
    this.s.pending = null;
  }

  closure(ids) {
    const inSet = new Set();
    const stack = [...ids];
    while (stack.length) {
      const id = stack.pop();
      if (inSet.has(id)) continue;
      inSet.add(id);
      for (const req of this.deps[id] || []) stack.push(req);
    }
    return this.order([...inSet]);
  }

  without(set, remove) {
    const out = new Set(remove);
    let changed;
    do {
      changed = false;
      for (const id of set) {
        if (out.has(id)) continue;
        if ((this.deps[id] || []).some((req) => out.has(req))) {
          out.add(id);
          changed = true;
        }
      }
    } while (changed);
    return this.order(set.filter((id) => !out.has(id)));
  }

  order(ids) {
    const want = new Set(ids);
    return this.candidates.filter((id) => want.has(id));
  }
}

<?php
/**
 * The bisection algorithm as a resumable state machine.
 *
 * It knows nothing about WordPress or HTTP. Callers ask next() for the set of
 * candidates to keep active, run their check against that set, and report the
 * outcome with record(). The same state machine is implemented in
 * web/bisect.js; both are verified against tests/vectors/*.json.
 *
 * Model: a "failure" is monotone in the active set (adding plugins to a failing
 * set keeps it failing). The search finds one minimal failing set with a binary
 * search over prefixes of the candidate list, one culprit at a time, so a single
 * culprit costs ceil(log2 n) tests and a two-plugin interaction about twice that.
 * Every set it tests is closed under plugin dependencies (a plugin is only
 * active when the plugins it requires are active). Once a cause is found it is
 * minimised (each member removed in turn) and then confirmed by testing the full
 * set with only that cause removed; if the failure persists, there is a second,
 * independent cause and the search runs again on what remains.
 *
 * @package WPBisect
 */

namespace WPBisect;

final class Bisector {

	const STATUS_FOUND          = 'found';
	const STATUS_NOT_REPRODUCED = 'not_reproduced';
	const STATUS_NOT_CANDIDATES = 'reproduces_without_candidates';
	const STATUS_INCONCLUSIVE   = 'inconclusive';

	/** @var string[] */
	private $candidates;

	/** @var array<string, string[]> */
	private $deps;

	/** @var int */
	private $max_causes;

	/** @var array<string, mixed> */
	private $s;

	/**
	 * @param string[]               $candidates Candidate ids in load order.
	 * @param array<string,string[]> $deps       Candidate id => ids it requires.
	 * @param int                    $max_causes Stop after this many independent causes.
	 */
	public function __construct( array $candidates, array $deps = array(), $max_causes = 3 ) {
		if ( count( $candidates ) !== count( array_unique( $candidates ) ) ) {
			throw new \InvalidArgumentException( 'Candidate ids must be unique.' );
		}
		$this->deps       = array();
		foreach ( $deps as $id => $required ) {
			if ( in_array( $id, $candidates, true ) ) {
				// Requirements outside the candidate list are always active (kept) or not installed.
				$this->deps[ $id ] = array_values( array_intersect( $required, $candidates ) );
			}
		}
		$this->candidates = self::topo_sort( array_values( $candidates ), $this->deps );
		$this->max_causes = max( 1, (int) $max_causes );
		$this->s          = array(
			'phase'   => 'all',
			'base'    => $this->candidates, // Set known to fail that the current search narrows.
			'found'   => array(),
			'pool'    => array(),
			'lo'      => 0,
			'hi'      => 0,
			'min_i'   => 0,
			'causes'  => array(),
			'status'  => null,
			'pending'  => null,
			'steps'    => 0,
			'residual' => false,
			'known'    => array(), // "id,id,..." => failed, so no set is tested twice.
		);
	}

	/**
	 * Restore a machine saved with export().
	 *
	 * @param array<string, mixed> $data
	 */
	public static function import( array $data ): self {
		$b    = new self( $data['candidates'], $data['deps'], $data['max_causes'] );
		$b->s = $data['state'];
		return $b;
	}

	/** @return array<string, mixed> */
	public function export(): array {
		return array(
			'candidates' => $this->candidates,
			'deps'       => $this->deps,
			'max_causes' => $this->max_causes,
			'state'      => $this->s,
		);
	}

	/** @return string[] Candidates in the order the search uses (dependencies first). */
	public function candidates(): array {
		return $this->candidates;
	}

	public function done(): bool {
		return null !== $this->s['status'];
	}

	/** @return string|null */
	public function status(): ?string {
		return $this->s['status'];
	}

	/** @return string[][] Each cause is a minimal set of candidate ids that fails together. */
	public function causes(): array {
		return $this->s['causes'];
	}

	/** @return bool True when the run stopped at max_causes while the problem still reproduced. */
	public function residual(): bool {
		return (bool) $this->s['residual'];
	}

	/** @return int Tests recorded so far. */
	public function steps(): int {
		return (int) $this->s['steps'];
	}

	/**
	 * Retry policy shared with web/bisect.js: a set fails if any of 1 + $retries
	 * attempts fails (stopping at the first failure), because an intermittent bug
	 * that shows once is real, while a single pass proves little.
	 *
	 * @param callable():bool $attempt Returns true when the problem reproduced.
	 * @return array{failed: bool, attempts: int}
	 */
	public static function evaluate( callable $attempt, int $retries ): array {
		$n = 0;
		do {
			$n++;
			if ( $attempt() ) {
				return array( 'failed' => true, 'attempts' => $n );
			}
		} while ( $n <= $retries );
		return array( 'failed' => false, 'attempts' => $n );
	}

	/** @return string Phase of the pending (or last) test: all, none, search, confirm, minimize, verify. */
	public function phase(): string {
		return $this->s['phase'];
	}

	/**
	 * The next set of candidates to keep active, in candidate order, or null when done.
	 *
	 * @return string[]|null
	 */
	public function next(): ?array {
		if ( $this->done() ) {
			return null;
		}
		for ( $guard = 0; $guard < 10000; $guard++ ) {
			if ( null === $this->s['pending'] ) {
				$this->s['pending'] = $this->plan();
			}
			if ( $this->done() ) {
				return null;
			}
			$key = implode( ',', (array) $this->s['pending'] );
			if ( ! array_key_exists( $key, $this->s['known'] ) ) {
				return $this->s['pending'];
			}
			// Tested before (e.g. "culprit alone" during minimise): reuse the result.
			$this->s['pending'] = null;
			$this->advance( (bool) $this->s['known'][ $key ] );
		}
		throw new \LogicException( 'next() did not converge.' );
	}

	/**
	 * Record the outcome of the set returned by next().
	 *
	 * @param bool $failed True when the problem reproduced with that set.
	 */
	public function record( $failed ): void {
		if ( null === $this->next() ) {
			throw new \LogicException( 'Nothing to record: the bisection is finished.' );
		}
		$this->s['known'][ implode( ',', (array) $this->s['pending'] ) ] = (bool) $failed;
		$this->s['pending'] = null;
		$this->s['steps']++;
		$this->advance( (bool) $failed );
	}

	/** Moves the state machine on, given the outcome of the pending set. */
	private function advance( bool $failed ): void {
		$s = &$this->s;

		switch ( $s['phase'] ) {
			case 'all':
				if ( ! $failed ) {
					$this->finish( self::STATUS_NOT_REPRODUCED );
					return;
				}
				$s['phase'] = 'none';
				return;

			case 'none':
				if ( $failed ) {
					$this->finish( self::STATUS_NOT_CANDIDATES );
					return;
				}
				$this->start_search( $this->candidates );
				return;

			case 'search':
				$mid = intdiv( $s['lo'] + $s['hi'], 2 );
				if ( $failed ) {
					$s['hi'] = $mid;
				} else {
					$s['lo'] = $mid;
				}
				return;

			case 'confirm':
				if ( $failed ) {
					$this->start_minimize();
				} else {
					$s['phase'] = 'search';
					$s['lo']    = 0;
					$s['hi']    = count( $s['pool'] );
				}
				return;

			case 'minimize':
				$member = $s['found'][ $s['min_i'] ];
				if ( $failed ) {
					// Still fails without this member: it was not needed.
					$s['found'] = array_values( array_diff( $s['found'], array( $member ) ) );
					$s['min_i'] = 0;
				} else {
					$s['min_i']++;
				}
				return;

			case 'verify':
				$s['causes'][] = $s['found'];
				if ( ! $failed ) {
					$this->finish( self::STATUS_FOUND );
					return;
				}
				if ( count( $s['causes'] ) >= $this->max_causes ) {
					// Stop searching; the report says the problem still reproduces without these causes.
					$s['residual'] = true;
					$this->finish( self::STATUS_FOUND );
					return;
				}
				// Removing the cause did not fix it: search what remains for an independent cause.
				$s['base'] = $this->without( $s['base'], $this->flatten( $s['causes'] ) );
				$this->start_search( $s['base'] );
				return;
		}
		throw new \LogicException( 'Unknown phase ' . $s['phase'] );
	}

	/**
	 * Works out the next set to test, advancing through phases that need no test.
	 *
	 * @return string[]|null
	 */
	private function plan(): ?array {
		$s = &$this->s;
		// A safety net against a predicate that is not monotone; the bound is generous.
		if ( $s['steps'] > 6 * ( count( $this->candidates ) + 2 ) * $this->max_causes ) {
			$this->finish( self::STATUS_INCONCLUSIVE );
			return null;
		}
		for ( $guard = 0; $guard < 1000; $guard++ ) {
			switch ( $s['phase'] ) {
				case 'all':
					return $this->candidates;

				case 'none':
					return array();

				case 'search':
					if ( $s['hi'] - $s['lo'] > 1 ) {
						$mid = intdiv( $s['lo'] + $s['hi'], 2 );
						return $this->closure( array_merge( $s['found'], array_slice( $s['pool'], 0, $mid ) ) );
					}
					if ( $s['hi'] < 1 ) {
						// found alone already failed in an earlier test: not monotone.
						$this->finish( self::STATUS_INCONCLUSIVE );
						return null;
					}
					// pool[hi-1] is needed: found + pool[0..hi) fails, found + pool[0..hi-1) passes.
					$culprit      = $s['pool'][ $s['hi'] - 1 ];
					$s['found'][] = $culprit;
					$s['pool']    = array_slice( $s['pool'], 0, $s['hi'] - 1 );
					if ( 0 === count( $s['pool'] ) ) {
						// found + [] is exactly the set that just failed.
						$this->start_minimize();
						break;
					}
					$s['phase'] = 'confirm';
					break;

				case 'confirm':
					return $this->closure( $s['found'] );

				case 'minimize':
					while ( $s['min_i'] < count( $s['found'] ) ) {
						$member = $s['found'][ $s['min_i'] ];
						$rest   = array_values( array_diff( $s['found'], array( $member ) ) );
						$set    = $this->closure( $rest );
						if ( in_array( $member, $set, true ) || 0 === count( $rest ) ) {
							// Required by another member, or the empty set (known to pass).
							$s['min_i']++;
							continue;
						}
						return $set;
					}
					$s['found'] = $this->order( $s['found'] );
					$s['phase'] = 'verify';
					break;

				case 'verify':
					$all = array_merge( $this->flatten( $s['causes'] ), $s['found'] );
					return $this->without( $s['base'], $all );

				default:
					throw new \LogicException( 'Unknown phase ' . $s['phase'] );
			}
		}
		throw new \LogicException( 'Planner did not converge.' );
	}

	/** @param string[] $base A set known to fail; the empty set is known to pass. */
	private function start_search( array $base ): void {
		$this->s['phase'] = 'search';
		$this->s['found'] = array();
		$this->s['pool']  = $base;
		$this->s['lo']    = 0;
		$this->s['hi']    = count( $base );
	}

	private function start_minimize(): void {
		$this->s['phase'] = 'minimize';
		$this->s['min_i'] = 0;
	}

	private function finish( string $status ): void {
		$this->s['status']  = $status;
		$this->s['pending'] = null;
	}

	/**
	 * Adds every (transitive) requirement of the given ids. Returned in candidate order.
	 *
	 * @param string[] $ids
	 * @return string[]
	 */
	public function closure( array $ids ): array {
		$in    = array();
		$stack = $ids;
		while ( $stack ) {
			$id = array_pop( $stack );
			if ( isset( $in[ $id ] ) ) {
				continue;
			}
			$in[ $id ] = true;
			foreach ( isset( $this->deps[ $id ] ) ? $this->deps[ $id ] : array() as $req ) {
				$stack[] = $req;
			}
		}
		return $this->order( array_keys( $in ) );
	}

	/**
	 * Removes the given ids and every candidate that (transitively) requires one of them.
	 *
	 * @param string[] $set
	 * @param string[] $remove
	 * @return string[]
	 */
	public function without( array $set, array $remove ): array {
		$out = array_flip( $remove );
		do {
			$changed = false;
			foreach ( $set as $id ) {
				if ( isset( $out[ $id ] ) ) {
					continue;
				}
				foreach ( isset( $this->deps[ $id ] ) ? $this->deps[ $id ] : array() as $req ) {
					if ( isset( $out[ $req ] ) ) {
						$out[ $id ] = true;
						$changed    = true;
						break;
					}
				}
			}
		} while ( $changed );
		return $this->order( array_values( array_filter( $set, function ( $id ) use ( $out ) {
			return ! isset( $out[ $id ] );
		} ) ) );
	}

	/**
	 * @param string[] $ids
	 * @return string[]
	 */
	private function order( array $ids ): array {
		return array_values( array_intersect( $this->candidates, $ids ) );
	}

	/**
	 * @param string[][] $groups
	 * @return string[]
	 */
	private function flatten( array $groups ): array {
		return $groups ? array_merge( ...$groups ) : array();
	}

	/**
	 * Stable topological order: requirements move before the plugins that need them,
	 * otherwise the original order is kept. Cycles keep their original order.
	 *
	 * @param string[]               $ids
	 * @param array<string,string[]> $deps
	 * @return string[]
	 */
	public static function topo_sort( array $ids, array $deps ): array {
		$out   = array();
		$state = array(); // 1 = visiting, 2 = done.
		$visit = function ( $id ) use ( &$visit, &$out, &$state, $deps ) {
			if ( isset( $state[ $id ] ) ) {
				return;
			}
			$state[ $id ] = 1;
			foreach ( isset( $deps[ $id ] ) ? $deps[ $id ] : array() as $req ) {
				$visit( $req );
			}
			$state[ $id ] = 2;
			$out[]        = $id;
		};
		foreach ( $ids as $id ) {
			$visit( $id );
		}
		return $out;
	}
}

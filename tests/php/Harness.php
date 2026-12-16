<?php
/**
 * Replays a vector case against the PHP Bisector. tests/js/harness.mjs does the
 * same for web/bisect.js; both must produce identical step lists.
 *
 * @package WPBisect
 */

namespace WPBisect\Tests;

use WPBisect\Bisector;

final class Harness {

	/**
	 * @param array<string, mixed> $case
	 * @return array<string, mixed>
	 */
	public static function run( array $case ) {
		$b       = new Bisector( $case['candidates'], (array) $case['deps'], $case['max_causes'] );
		$pred    = $case['predicate'];
		$pattern = isset( $pred['flaky_pattern'] ) ? $pred['flaky_pattern'] : null;
		$counter = 0;
		$steps   = array();
		while ( null !== ( $active = $b->next() ) ) {
			$truth   = self::fails( $pred, $active );
			$attempt = function () use ( $truth, $pattern, &$counter ) {
				if ( ! $truth ) {
					return false;
				}
				if ( null === $pattern ) {
					return true;
				}
				return (bool) $pattern[ $counter++ % count( $pattern ) ];
			};
			$ev      = Bisector::evaluate( $attempt, $case['retries'] );
			$steps[] = array(
				'phase'    => $b->phase(),
				'active'   => $active,
				'failed'   => $ev['failed'],
				'attempts' => $ev['attempts'],
			);
			$b->record( $ev['failed'] );
		}
		return array(
			'status'   => $b->status(),
			'causes'   => $b->causes(),
			'residual' => $b->residual(),
			'order'    => $b->candidates(),
			'steps'    => $steps,
		);
	}

	/**
	 * Replaces each step's active list with a bit mask over the candidate order
	 * ("1" = active), which is how vectors.json stores steps.
	 *
	 * @param array<string, mixed> $out
	 * @return array<string, mixed>
	 */
	public static function compact( array $out ) {
		foreach ( $out['steps'] as &$step ) {
			$mask = '';
			foreach ( $out['order'] as $id ) {
				$mask .= in_array( $id, $step['active'], true ) ? '1' : '0';
			}
			$step = array(
				'phase'    => $step['phase'],
				'mask'     => $mask,
				'failed'   => $step['failed'],
				'attempts' => $step['attempts'],
			);
		}
		return $out;
	}

	/**
	 * Ground truth: the problem reproduces when the active set contains any bad set.
	 *
	 * @param array<string, mixed> $pred
	 * @param string[]             $active
	 */
	public static function fails( array $pred, array $active ) {
		if ( ! empty( $pred['fail_always'] ) ) {
			return true;
		}
		foreach ( $pred['bad_sets'] as $bad ) {
			if ( ! array_diff( $bad, $active ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Checks the guarantees the algorithm makes; returns a list of violations.
	 *
	 * @param array<string, mixed> $case
	 * @param array<string, mixed> $out
	 * @return string[]
	 */
	public static function violations( array $case, array $out ) {
		$b    = new Bisector( $case['candidates'], (array) $case['deps'], $case['max_causes'] );
		$deps = (array) $case['deps'];
		$pred = $case['predicate'];
		$bad  = array();
		foreach ( $out['steps'] as $i => $step ) {
			foreach ( $step['active'] as $id ) {
				$req = isset( $deps[ $id ] ) ? array_intersect( $deps[ $id ], $case['candidates'] ) : array();
				if ( array_diff( $req, $step['active'] ) ) {
					$bad[] = "step $i activates $id without its requirements";
				}
			}
		}
		if ( 'found' !== $out['status'] ) {
			return $bad;
		}
		$n     = count( $case['candidates'] );
		$log   = (int) ceil( log( max( 2, $n ), 2 ) );
		$bound = 2;
		foreach ( $out['causes'] as $cause ) {
			$k      = count( $cause );
			$bound += $k * $log + $k + $k * $k + 1;
			if ( ! self::fails( $pred, $b->closure( $cause ) ) ) {
				$bad[] = 'cause ' . implode( '+', $cause ) . ' does not fail';
			}
			foreach ( $cause as $member ) {
				$rest = $b->closure( array_values( array_diff( $cause, array( $member ) ) ) );
				if ( ! in_array( $member, $rest, true ) && self::fails( $pred, $rest ) ) {
					$bad[] = 'cause ' . implode( '+', $cause ) . " is not minimal ($member)";
				}
			}
		}
		$rest = $b->without( $b->candidates(), $out['causes'] ? array_merge( ...$out['causes'] ) : array() );
		if ( ! $out['residual'] && self::fails( $pred, $rest ) ) {
			$bad[] = 'still fails with every cause removed';
		}
		if ( count( $out['steps'] ) > $bound ) {
			$bad[] = 'used ' . count( $out['steps'] ) . " tests, bound $bound";
		}
		return $bad;
	}
}

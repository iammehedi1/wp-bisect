<?php
namespace WPBisect\Tests;

use PHPUnit\Framework\TestCase;
use WPBisect\Bisector;

final class BisectorTest extends TestCase {

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function vectors() {
		$data = json_decode( (string) file_get_contents( __DIR__ . '/../vectors/vectors.json' ), true );
		$out  = array();
		foreach ( $data['cases'] as $case ) {
			$case['deps']          = (array) $case['deps'];
			$out[ $case['name'] ] = array( $case );
		}
		return $out;
	}

	/**
	 * @dataProvider vectors
	 * @param array<string, mixed> $case
	 */
	public function test_matches_golden_vector( array $case ) {
		$out = Harness::run( $case );
		$this->assertSame( array(), Harness::violations( $case, $out ) );
		$this->assertSame( $case['result'], Harness::compact( $out ) );
	}

	/**
	 * Manual mode saves the machine between `wp bisect good|bad` calls; a
	 * save/restore before every step must not change the outcome.
	 *
	 * @dataProvider vectors
	 * @param array<string, mixed> $case
	 */
	public function test_survives_export_import_between_steps( array $case ) {
		$b    = new Bisector( $case['candidates'], $case['deps'], $case['max_causes'] );
		$i    = 0;
		$want = $case['result']['steps'];
		while ( null !== $b->next() ) {
			$b = Bisector::import( json_decode( (string) json_encode( $b->export() ), true ) );
			$b->record( $want[ $i++ ]['failed'] );
		}
		$this->assertSame( count( $want ), $i );
		$this->assertSame( $case['result']['causes'], $b->causes() );
	}

	public function test_single_culprit_cost_is_logarithmic() {
		$ids = array();
		for ( $i = 0; $i < 256; $i++ ) {
			$ids[] = "p$i";
		}
		$b = new Bisector( $ids );
		while ( null !== ( $set = $b->next() ) ) {
			$b->record( in_array( 'p77', $set, true ) );
		}
		$this->assertSame( array( array( 'p77' ) ), $b->causes() );
		// all + none + 8 halvings + confirm + verify.
		$this->assertLessThanOrEqual( 12, $b->steps() );
	}

	public function test_dependency_order_puts_requirements_first() {
		$b = new Bisector( array( 'ext', 'other', 'woo' ), array( 'ext' => array( 'woo' ) ) );
		$this->assertSame( array( 'woo', 'ext', 'other' ), $b->candidates() );
		$this->assertSame( array( 'woo', 'ext' ), $b->closure( array( 'ext' ) ) );
		$this->assertSame( array( 'other' ), $b->without( $b->candidates(), array( 'woo' ) ) );
	}

	public function test_requirements_outside_candidates_are_ignored() {
		// "woo" is kept active by the caller (--keep), so it is not a candidate.
		$b = new Bisector( array( 'ext', 'other' ), array( 'ext' => array( 'woo' ) ) );
		$this->assertSame( array( 'ext' ), $b->closure( array( 'ext' ) ) );
	}

	public function test_dependency_cycle_does_not_loop() {
		$b = new Bisector( array( 'a', 'b', 'c' ), array( 'a' => array( 'b' ), 'b' => array( 'a' ) ) );
		$this->assertSame( array( 'b', 'a' ), $b->closure( array( 'a' ) ) );
		while ( null !== ( $set = $b->next() ) ) {
			$b->record( in_array( 'c', $set, true ) );
		}
		$this->assertSame( array( array( 'c' ) ), $b->causes() );
	}

	public function test_non_monotone_predicate_ends_inconclusive_not_wrong() {
		// Fails only when exactly one of a, b is active: adding plugins can "fix" it.
		$b = new Bisector( array( 'a', 'b', 'c', 'd' ) );
		$b->record( true );  // all: pretend it failed.
		while ( null !== ( $set = $b->next() ) ) {
			$b->record( 1 === count( array_intersect( $set, array( 'a', 'b' ) ) ) );
		}
		$this->assertContains( $b->status(), array( Bisector::STATUS_INCONCLUSIVE, Bisector::STATUS_FOUND ) );
		foreach ( $b->causes() as $cause ) {
			// Whatever it reports must reproduce on its own.
			$this->assertSame( 1, count( array_intersect( $b->closure( $cause ), array( 'a', 'b' ) ) ) );
		}
	}

	public function test_record_after_done_throws() {
		$b = new Bisector( array( 'a' ) );
		$b->record( false );
		$this->assertSame( Bisector::STATUS_NOT_REPRODUCED, $b->status() );
		$this->expectException( \LogicException::class );
		$b->record( true );
	}

	public function test_duplicate_ids_rejected() {
		$this->expectException( \InvalidArgumentException::class );
		new Bisector( array( 'a', 'a' ) );
	}

	public function test_evaluate_stops_at_first_failure() {
		$calls = 0;
		$res   = Bisector::evaluate( function () use ( &$calls ) {
			return 2 === ++$calls;
		}, 5 );
		$this->assertSame( array( 'failed' => true, 'attempts' => 2 ), $res );
		$this->assertSame( array( 'failed' => false, 'attempts' => 4 ), Bisector::evaluate( function () {
			return false;
		}, 3 ) );
	}
}

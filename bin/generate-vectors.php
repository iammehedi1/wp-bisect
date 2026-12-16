<?php
/**
 * Writes tests/vectors/vectors.json: the hand-written cases plus seeded random
 * cases, each with the step list the PHP implementation produces. The PHP and
 * JS test suites both replay every case and compare against this file.
 *
 * Usage: php bin/generate-vectors.php [--check]
 *
 * @package WPBisect
 */

require __DIR__ . '/../vendor/autoload.php';

use WPBisect\Tests\Harness;

$dir   = dirname( __DIR__ ) . '/tests/vectors';
$cases = json_decode( (string) file_get_contents( "$dir/cases.json" ), true )['cases'];

// Park-Miller LCG: tiny seeded PRNG (64-bit safe) so the random cases are reproducible.
$seed = 20261216;
$rand = function () use ( &$seed ) {
	$seed = ( $seed * 48271 ) % 2147483647;
	return $seed / 2147483647;
};
$pick = function ( $n ) use ( $rand ) {
	return (int) floor( $rand() * $n );
};

for ( $r = 0; $r < 150; $r++ ) {
	$n   = 1 + $pick( 32 );
	$ids = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$ids[] = "p$i";
	}
	$deps = array();
	foreach ( $ids as $i => $id ) {
		if ( $n > 1 && $rand() < 0.2 ) {
			$j = $pick( $n );
			// Edges point either way so topo_sort has real work; skip self and 2-cycles.
			if ( $j !== $i && ! in_array( $id, isset( $deps[ "p$j" ] ) ? $deps[ "p$j" ] : array(), true ) ) {
				$deps[ $id ] = array( "p$j" );
			}
		}
	}
	$bad = array();
	$m   = $rand() < 0.1 ? 0 : 1 + $pick( $rand() < 0.7 ? 1 : 3 );
	for ( $k = 0; $k < $m; $k++ ) {
		$size = 1 + $pick( min( 3, $n ) );
		$set  = array();
		while ( count( $set ) < $size ) {
			$set[ $ids[ $pick( $n ) ] ] = true;
		}
		$bad[] = array_keys( $set );
	}
	$cases[] = array(
		'name'        => sprintf( 'random-%03d', $r ),
		'description' => 'Seeded random case: invariants only, no hand-written expectation.',
		'candidates'  => $ids,
		'deps'        => (object) $deps,
		'max_causes'  => 3,
		'retries'     => 0,
		'predicate'   => array( 'bad_sets' => $bad, 'fail_always' => false, 'flaky_pattern' => null ),
	);
}

$errors = array();
foreach ( $cases as &$case ) {
	$case['deps'] = (object) $case['deps'];
	$arr          = json_decode( json_encode( $case ), true );
	$arr['deps']  = (array) $arr['deps'];
	$out          = Harness::run( $arr );
	foreach ( Harness::violations( $arr, $out ) as $v ) {
		$errors[] = "{$case['name']}: $v";
	}
	if ( isset( $case['expect'] ) ) {
		$norm = function ( $causes ) {
			$c = array_map( function ( $x ) {
				sort( $x );
				return implode( '+', $x );
			}, $causes );
			sort( $c );
			return $c;
		};
		if ( $case['expect']['status'] !== $out['status'] || $norm( $case['expect']['causes'] ) !== $norm( $out['causes'] ) || $case['expect']['residual'] !== $out['residual'] ) {
			$errors[] = "{$case['name']}: expected {$case['expect']['status']} " . json_encode( $case['expect']['causes'] ) . ", got {$out['status']} " . json_encode( $out['causes'] );
		}
	}
	$case['result'] = Harness::compact( $out );
}
unset( $case );

if ( $errors ) {
	fwrite( STDERR, implode( "\n", $errors ) . "\n" );
	exit( 1 );
}

$json = json_encode( array( 'generated_by' => 'bin/generate-vectors.php', 'cases' => $cases ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
// Compact the step arrays so the file stays readable in diffs.
$json = preg_replace_callback( '/\[\s+("[^\[\]]*?")\s+\]/s', function ( $m ) {
	return '[' . preg_replace( '/\s*\n\s*/', ' ', $m[1] ) . ']';
}, $json );
// Flat objects (steps, predicates) go on one line.
$json = preg_replace_callback( '/\{\s+("[^\[\]{}]*?)\s+\}/s', function ( $m ) {
	return '{' . preg_replace( '/\s*\n\s*/', ' ', $m[1] ) . '}';
}, $json );
if ( in_array( '--check', $argv, true ) ) {
	if ( file_get_contents( "$dir/vectors.json" ) !== $json ) {
		fwrite( STDERR, "tests/vectors/vectors.json is stale: run php bin/generate-vectors.php\n" );
		exit( 1 );
	}
	echo "vectors.json is up to date\n";
	exit( 0 );
}
file_put_contents( "$dir/vectors.json", $json );
printf( "wrote %d cases\n", count( $cases ) );

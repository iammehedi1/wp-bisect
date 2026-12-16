<?php
/**
 * Turns a finished run into text, JSON or Markdown.
 *
 * @package WPBisect
 */

namespace WPBisect;

final class Report {

	const EXIT_FOUND          = 0;
	const EXIT_NOT_REPRODUCED = 2;
	const EXIT_NOT_CANDIDATES = 3;
	const EXIT_INCONCLUSIVE   = 4;

	/** @param string $status */
	public static function exit_code( $status ): int {
		$map = array(
			Bisector::STATUS_FOUND          => self::EXIT_FOUND,
			Bisector::STATUS_NOT_REPRODUCED => self::EXIT_NOT_REPRODUCED,
			Bisector::STATUS_NOT_CANDIDATES => self::EXIT_NOT_CANDIDATES,
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : self::EXIT_INCONCLUSIVE;
	}

	/**
	 * One-paragraph verdict.
	 *
	 * @param array<string, mixed> $r
	 */
	public static function verdict( array $r ): string {
		$steps = count( $r['steps'] );
		switch ( $r['status'] ) {
			case Bisector::STATUS_FOUND:
				$lines = array();
				foreach ( $r['causes'] as $i => $cause ) {
					$names   = array_map( array( __CLASS__, 'label' ), $cause['details'] );
					$kind    = 1 === count( $names ) ? 'Culprit' : 'Conflict (fails only together)';
					$lines[] = sprintf( '%s%s: %s', count( $r['causes'] ) > 1 ? 'Cause ' . ( $i + 1 ) . ' - ' : '', $kind, implode( ' + ', $names ) );
					if ( $cause['requires'] ) {
						$lines[] = '  kept active because the culprit requires it: ' . implode( ', ', $cause['requires'] );
					}
					if ( $cause['fatal'] ) {
						$lines[] = '  fatal error seen with it: ' . $cause['fatal'];
					}
				}
				$lines[] = $r['residual']
					? sprintf( 'Stopped after %d causes; the problem still reproduces without them (raise --max-causes).', count( $r['causes'] ) )
					: 'Verified: with only the plugins above skipped' . ( count( $r['causes'] ) > 1 ? ' (every cause)' : '' ) . ', the check passes.';
				return sprintf( "Found %d cause%s in %d steps (%d requests, %.1f s).\n", count( $r['causes'] ), 1 === count( $r['causes'] ) ? '' : 's', $steps, $r['requests'], $r['duration_ms'] / 1000 ) . implode( "\n", $lines );
			case Bisector::STATUS_NOT_REPRODUCED:
				return 'The check passes with every candidate active, so there is nothing to bisect. Step 1: ' . $r['steps'][0]['evidence'] . '. Check the URL and the check options.';
			case Bisector::STATUS_NOT_CANDIDATES:
				return 'The problem reproduces with every candidate skipped, so these plugins' . ( self::has_theme( $r ) ? ' and the theme' : '' ) . ' are not the cause. Step 2: ' . $r['steps'][1]['evidence'] . '. Look at must-use plugins, drop-ins (object-cache.php, advanced-cache.php),' . ( self::has_theme( $r ) ? '' : ' the theme (add --theme),' ) . ' WordPress core or the server.';
			default:
				return 'Inconclusive: results contradicted each other, which usually means a flaky check. Re-run with --retries=2 (or more samples for TTFB).';
		}
	}

	/** @param array<string, mixed> $r */
	private static function has_theme( array $r ): bool {
		foreach ( $r['candidates'] as $c ) {
			if ( 'theme' === $c['kind'] ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string, mixed> $c */
	public static function label( array $c ): string {
		return $c['id'] . ( '' !== $c['version'] ? ' ' . $c['version'] : '' ) . ( $c['network'] ? ' [network]' : '' );
	}

	/**
	 * Rows for the step table.
	 *
	 * @param array<string, mixed> $r
	 * @return array<int, array<string, string>>
	 */
	public static function rows( array $r ): array {
		$rows = array();
		foreach ( $r['steps'] as $s ) {
			$rows[] = array(
				'step'     => (string) $s['step'],
				'phase'    => $s['phase'],
				'active'   => (string) $s['active'],
				'set'      => self::set_label( $s, 4 ),
				'result'   => $s['failed'] ? 'FAIL' : 'pass',
				'attempts' => (string) $s['attempts'],
				'evidence' => self::clip( $s['evidence'], 90 ),
			);
		}
		return $rows;
	}

	/**
	 * The shorter way to name a step's plugin set: what was skipped, or what stayed active.
	 *
	 * @param array<string, mixed> $s
	 */
	public static function set_label( array $s, int $max = 0 ): string {
		$skipped = (array) $s['skipped'];
		$kept    = isset( $s['kept'] ) ? (array) $s['kept'] : array();
		if ( ! $skipped ) {
			return 'all active';
		}
		if ( ! $kept ) {
			return 'all skipped';
		}
		list( $word, $list ) = count( $kept ) < count( $skipped ) ? array( 'only', $kept ) : array( 'skip', $skipped );
		if ( $max > 0 && count( $list ) > $max ) {
			$list = array_merge( array_slice( $list, 0, $max - 1 ), array( sprintf( '+%d more', count( $list ) - $max + 1 ) ) );
		}
		return $word . ' ' . implode( ', ', $list );
	}

	/**
	 * @param array<string, mixed> $r
	 */
	public static function markdown( array $r ): string {
		$md   = array();
		$md[] = '# wp-bisect report';
		$md[] = '';
		$md[] = '| | |';
		$md[] = '|---|---|';
		$md[] = '| Site | ' . self::cell( $r['site']['url'] ) . ( $r['site']['multisite'] ? ' (multisite)' : '' ) . ' |';
		$md[] = '| WordPress / PHP | ' . self::cell( $r['site']['wp'] . ' / ' . $r['site']['php'] ) . ' |';
		$md[] = '| Target | `' . self::cell( $r['target'] ) . '` |';
		$md[] = '| Healthy means | ' . self::cell( implode( '; ', $r['checks'] ) ) . ' |';
		$md[] = '| Candidates | ' . count( $r['candidates'] ) . ( $r['kept'] ? ' (kept active: ' . self::cell( implode( ', ', $r['kept'] ) ) . ')' : '' ) . ' |';
		$md[] = '| Result | **' . $r['status'] . '** in ' . count( $r['steps'] ) . ' steps, ' . $r['requests'] . ' requests, ' . sprintf( '%.1f s', $r['duration_ms'] / 1000 ) . ' |';
		$md[] = '';
		$md[] = '## Verdict';
		$md[] = '';
		foreach ( explode( "\n", self::verdict( $r ) ) as $line ) {
			$md[] = '' === trim( $line ) ? '' : '- ' . trim( $line );
		}
		if ( $r['warnings'] ) {
			$md[] = '';
			$md[] = '## Warnings';
			$md[] = '';
			foreach ( $r['warnings'] as $w ) {
				$md[] = '- ' . $w;
			}
		}
		$md[] = '';
		$md[] = '## Steps';
		$md[] = '';
		$md[] = '| # | Phase | Active | Plugin set | Result | Evidence |';
		$md[] = '|---:|---|---:|---|---|---|';
		foreach ( $r['steps'] as $s ) {
			$md[] = sprintf(
				'| %d | %s | %d | %s | %s | %s |',
				$s['step'],
				$s['phase'],
				$s['active'],
				self::cell( self::set_label( $s ) ),
				$s['failed'] ? 'FAIL' : 'pass',
				self::cell( $s['evidence'] )
			);
		}
		$md[] = '';
		$md[] = 'Generated by [wp-bisect](https://github.com/iammehedi1/wp-bisect) ' . $r['version'] . '. Plugins were skipped per request; `active_plugins` was not changed.';
		return implode( "\n", $md ) . "\n";
	}

	/** @param string $s */
	private static function cell( $s ): string {
		return str_replace( array( '|', "\r\n", "\r", "\n" ), array( '\\|', ' ', ' ', ' ' ), (string) $s );
	}

	/** @param string $s */
	private static function clip( $s, int $max = 90 ): string {
		$s = (string) $s;
		if ( preg_match( '/^.{0,' . $max . '}\z/us', $s ) ) {
			return $s;
		}
		if ( preg_match( '/^.{0,' . ( $max - 3 ) . '}/us', $s, $m ) ) {
			return $m[0] . '...';
		}
		return strlen( $s ) > $max ? substr( $s, 0, $max - 3 ) . '...' : $s;
	}
}

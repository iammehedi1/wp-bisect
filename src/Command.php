<?php
/**
 * `wp bisect`: find the plugin (or plugin combination) behind a problem without deactivating anything.
 *
 * @package WPBisect
 */

namespace WPBisect;

use WP_CLI;
use WP_CLI\Utils;

/**
 * Finds which plugin, plugin pair or theme causes a problem, without deactivating anything.
 *
 * Plugins are skipped per request: a temporary must-use plugin filters the active plugin list only for requests signed by this command. Visitors keep the full site, `active_plugins` is never written, and `wp bisect reset` removes every file.
 *
 * ## EXAMPLES
 *
 *     # Which plugin makes the shop page fatal?
 *     $ wp bisect run /shop/
 *
 *     # Which plugin removes the "Add to cart" button?
 *     $ wp bisect run /product/blue-mug/ --status=200 --contains="Add to cart"
 *
 *     # Which plugin makes the home page slower than 800 ms?
 *     $ wp bisect run / --max-ttfb=800 --samples=5
 *
 *     # Which plugin breaks a WP-CLI command (no HTTP involved)?
 *     $ wp bisect run --cli="cron event run --due-now"
 *
 *     # Judge each step yourself in a browser.
 *     $ wp bisect start
 *     $ wp bisect good   # or: wp bisect bad
 */
final class Command {

	const VERSION = '1.0.1';

	/** @var bool */
	private $cleanup_registered = false;

	/**
	 * Runs the check against changing plugin sets and reports the cause.
	 *
	 * The check describes the healthy site. Without options: HTTP status below 500 and no PHP fatal error. Step 1 runs with every candidate active and must fail; step 2 runs with every candidate skipped and must pass. Then a binary search finds a minimal failing set, so one culprit costs about log2(n) + 4 steps and a two-plugin conflict about twice that.
	 *
	 * ## OPTIONS
	 *
	 * [<url>]
	 * : URL or path to test. Must be on this site's host. Default: the home page.
	 *
	 * [--status=<code>]
	 * : Healthy pages return exactly this HTTP status.
	 *
	 * [--contains=<text>]
	 * : Healthy output contains this text.
	 *
	 * [--not-contains=<text>]
	 * : Healthy output does not contain this text.
	 *
	 * [--[no-]fatal]
	 * : Count a PHP fatal error in the request as a failure.
	 * ---
	 * default: true
	 * ---
	 *
	 * [--max-ttfb=<ms>]
	 * : Healthy pages answer within this time to first byte (median of --samples, after one warm-up request).
	 *
	 * [--samples=<n>]
	 * : Requests per step for --max-ttfb.
	 * ---
	 * default: 5
	 * ---
	 *
	 * [--cli=<command>]
	 * : Check a WP-CLI command instead of a URL (healthy = exit 0). Runs `wp <command> --skip-plugins=<list>`; no loader is installed.
	 *
	 * [--keep=<plugins>]
	 * : Comma-separated plugin slugs that stay active in every step.
	 *
	 * [--only=<plugins>]
	 * : Comma-separated plugin slugs to bisect; every other plugin stays active.
	 *
	 * [--theme]
	 * : Also treat the active theme as a candidate (skipping it swaps in a default Twenty* theme for the request).
	 *
	 * [--retries=<n>]
	 * : Extra attempts before a step counts as passing. Use 1-3 for intermittent problems.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--max-causes=<n>]
	 * : Look for up to this many independent causes.
	 * ---
	 * default: 3
	 * ---
	 *
	 * [--timeout=<seconds>]
	 * : Per-request timeout.
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--connect-to=<address>]
	 * : Send requests to this ip:port instead of resolving the host (bypass a CDN, or reach the origin from inside a container).
	 *
	 * [--insecure]
	 * : Do not verify TLS certificates (local sites with self-signed certificates).
	 *
	 * [--no-cache-buster]
	 * : Do not add a unique ?wp-bisect= query argument to each request.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - markdown
	 * ---
	 *
	 * [--report=<file>]
	 * : Also write a Markdown report to this file.
	 *
	 * ## EXIT STATUS
	 *
	 * 0 cause found; 1 error; 2 the check passes with every candidate active; 3 the problem reproduces with every candidate skipped; 4 inconclusive.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp bisect run /checkout/ --contains="Place order"
	 *     $ wp bisect run / --theme --retries=2 --format=json > bisect.json
	 *     $ wp bisect run --cli="eval 'do_action(\"woocommerce_scheduled_sales\");'"
	 *
	 * @when after_wp_load
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 */
	public function run( $args, $assoc ): void {
		$started = microtime( true );
		$format  = (string) Utils\get_flag_value( $assoc, 'format', 'table' );
		$checker = new Checker( $this->check_options( $args, $assoc ) );
		$inv     = $this->inventory( $assoc );
		$this->clear_stale_session();

		$session = null;
		if ( ! $checker->is_cli() ) {
			$session = $this->open_session( 'run', $inv, 900 );
			$checker = new Checker( $this->check_options( $args, $assoc ), $session );
		}

		$bisector = new Bisector( $inv->ids(), $inv->deps, (int) Utils\get_flag_value( $assoc, 'max-causes', 3 ) );
		$retries  = max( 0, (int) Utils\get_flag_value( $assoc, 'retries', 0 ) );
		$steps    = array();
		$observed = array();

		$this->progress( sprintf( 'Bisecting %d candidates against: %s', count( $inv->ids() ), implode( '; ', $checker->describe() ) ) );
		try {
			while ( null !== ( $active = $bisector->next() ) ) {
				$n    = count( $steps ) + 1;
				$skip = $inv->skip_for( $active );
				if ( $session ) {
					$session->touch();
				}
				$t0   = microtime( true );
				$last = null;
				$ev   = Bisector::evaluate( function () use ( $checker, $skip, $n, &$last ) {
					$last = $this->attempt_with_transport_retries( $checker, $skip, "s$n" );
					return $last['failed'];
				}, $retries );
				$observed[ implode( ',', $active ) ] = $last;
				$steps[]                             = array(
					'step'     => $n,
					'phase'    => $bisector->phase(),
					'active'   => count( $active ),
					'skipped'  => array_values( array_diff( $inv->ids(), $active ) ),
					'kept'     => $active,
					'failed'   => $ev['failed'],
					'attempts' => $ev['attempts'],
					'evidence' => null === $last ? '' : $last['evidence'],
					'ms'       => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
				);
				$this->progress( sprintf( '%3d  %-8s active %3d  %s  %s', $n, $bisector->phase(), count( $active ), $ev['failed'] ? 'FAIL' : 'pass', null === $last ? '' : $last['evidence'] ) );
				$bisector->record( $ev['failed'] );
			}
		} catch ( \RuntimeException $e ) {
			$this->cleanup( $session );
			WP_CLI::error( $e->getMessage() );
		}
		$this->cleanup( $session );

		$result = $this->result( $bisector, $inv, $checker, $steps, $observed, $started, $args );
		$this->output( $result, $format, $assoc );
		WP_CLI::halt( Report::exit_code( $result['status'] ) );
	}

	/**
	 * Starts a manual bisection: you judge each step in a browser.
	 *
	 * Prints a one-time link. Opening it sets a cookie that applies the current step's skip set to your browser only (any page of the site). After each `wp bisect good` or `wp bisect bad`, reload the page to see the next step.
	 *
	 * ## OPTIONS
	 *
	 * [<url>]
	 * : Page to open first. Default: the home page.
	 *
	 * [--keep=<plugins>]
	 * : Comma-separated plugin slugs that stay active.
	 *
	 * [--only=<plugins>]
	 * : Comma-separated plugin slugs to bisect.
	 *
	 * [--theme]
	 * : Also treat the active theme as a candidate.
	 *
	 * [--ttl=<minutes>]
	 * : Session lifetime, renewed by every good/bad.
	 * ---
	 * default: 60
	 * ---
	 *
	 * @when after_wp_load
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 */
	public function start( $args, $assoc ): void {
		$url = $this->target_url( isset( $args[0] ) ? $args[0] : '/' );
		$inv = $this->inventory( $assoc );
		$this->clear_stale_session();
		$ttl     = max( 5, (int) Utils\get_flag_value( $assoc, 'ttl', 60 ) ) * 60;
		$session = $this->open_session( 'manual', $inv, $ttl );
		$machine = new Bisector( $inv->ids(), $inv->deps );

		$session->state['manual'] = array(
			'url'       => $url,
			'inventory' => array( 'candidates' => $inv->candidates, 'deps' => $inv->deps, 'kept' => $inv->kept ),
			'machine'   => $machine->export(),
			'history'   => array(),
			'step'      => 0,
			'skip'      => array(),
			'theme'     => false,
		);
		try {
			$this->advance( $session, $machine, $inv );
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$host  = (string) Session::host_for_url( $url );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$uri   = ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
		$link  = add_query_arg( 'wp_bisect_link', $session->link_token( $host, $uri ), $url );

		WP_CLI::log( 'Manual bisection started (' . count( $inv->ids() ) . ' candidates). Open this link once, within 10 minutes, in the browser you test with:' );
		WP_CLI::log( '' );
		WP_CLI::log( '  ' . $link );
		WP_CLI::log( '' );
		WP_CLI::log( 'It sets a cookie that applies each step to that browser only; other visitors are unaffected.' );
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			WP_CLI::warning( 'A page cache is enabled (WP_CACHE). Cached pages are served before wp-bisect runs; log in or add ?nocache=1 to the URL while testing. Responses from wp-bisect carry an X-WP-Bisect header.' );
		}
		$this->print_manual_step( $session );
	}

	/**
	 * Marks the current manual step as good (the problem does not happen).
	 *
	 * @when after_wp_load
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 */
	public function good( $args, $assoc ): void {
		$this->judge( false );
	}

	/**
	 * Marks the current manual step as bad (the problem happens).
	 *
	 * @when after_wp_load
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 */
	public function bad( $args, $assoc ): void {
		$this->judge( true );
	}

	/**
	 * Shows the current session and any files wp-bisect left behind.
	 *
	 * @when after_wp_load
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 */
	public function status( $args, $assoc ): void {
		$session = new Session( WPMU_PLUGIN_DIR );
		if ( ! $session->exists() ) {
			WP_CLI::success( 'No wp-bisect session and no wp-bisect files on this site.' );
			return;
		}
		$st = $session->state;
		if ( null === $st ) {
			WP_CLI::warning( 'The loader is installed but has no session file, so it does nothing. Remove it with `wp bisect reset`.' );
		} else {
			$mode    = isset( $st['mode'] ) ? (string) $st['mode'] : '';
			$sid     = isset( $st['sid'] ) ? (string) $st['sid'] : '';
			$created = isset( $st['created'] ) ? (int) $st['created'] : 0;
			$expires = isset( $st['expires'] ) ? (int) $st['expires'] : 0;
			WP_CLI::log( sprintf(
				'%s session %s, started %s ago, %s.',
				ucfirst( $mode ),
				$sid,
				human_time_diff( $created ),
				$session->expired() ? 'expired (the loader is inert)' : 'expires in ' . human_time_diff( time(), $expires )
			) );
			if ( 'manual' === ( $st['mode'] ?? '' ) && ! empty( $st['manual'] ) ) {
				$this->print_manual_step( $session );
			}
		}
		WP_CLI::log( 'Files: ' . implode( ', ', $session->leftovers() ) );
	}

	/**
	 * Ends the session and removes every file wp-bisect wrote.
	 *
	 * Idempotent. Only removes the loader if it carries the wp-bisect header.
	 *
	 * @when after_wp_load
	 *
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 */
	public function reset( $args, $assoc ): void {
		$session = new Session( WPMU_PLUGIN_DIR );
		$removed = $session->destroy();
		$left    = $session->leftovers();
		if ( $left ) {
			WP_CLI::error( 'Could not remove: ' . implode( ', ', $left ) . '. Delete them manually; until then the loader stays inert once the session expires.' );
		}
		WP_CLI::success( $removed ? 'Removed ' . implode( ', ', $removed ) . '. active_plugins was never changed.' : 'Nothing to remove.' );
	}

	/** @param bool $failed */
	private function judge( $failed ): void {
		$session = new Session( WPMU_PLUGIN_DIR );
		$st      = $session->state;
		if ( null === $st || 'manual' !== ( $st['mode'] ?? '' ) || empty( $st['manual'] ) ) {
			WP_CLI::error( 'No manual session. Start one with `wp bisect start`.' );
		}
		if ( $session->expired() ) {
			WP_CLI::error( 'The session expired. Run `wp bisect reset`, then `wp bisect start` again.' );
		}
		if ( null === $st ) {
			return;
		}
		$m       = $st['manual'];
		$machine = Bisector::import( $m['machine'] );
		if ( $machine->done() ) {
			WP_CLI::error( 'This bisection is finished. Run `wp bisect reset`.' );
		}
		$inv             = new Inventory();
		$inv->candidates = $m['inventory']['candidates'];
		$inv->deps       = $m['inventory']['deps'];
		$inv->kept       = $m['inventory']['kept'];
		$active          = (array) $machine->next();

		$session->state['manual']['history'][] = array(
			'step'     => $m['step'],
			'phase'    => $machine->phase(),
			'active'   => count( $active ),
			'skipped'  => array_values( array_diff( $inv->ids(), $active ) ),
			'kept'     => $active,
			'failed'   => $failed,
			'attempts' => 1,
			'evidence' => $failed ? 'marked bad' : 'marked good',
			'ms'       => 0,
		);
		$machine->record( $failed );
		try {
			$this->advance( $session, $machine, $inv );
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$this->print_manual_step( $session );
	}

	/** Saves the machine and the next skip set for the loader. */
	private function advance( Session $session, Bisector $machine, Inventory $inv ): void {
		$next                                = $machine->next();
		$skip                                = null === $next ? array( 'plugins' => array(), 'theme' => false ) : $inv->skip_for( $next );
		$session->state['manual']['machine'] = $machine->export();
		$session->state['manual']['skip']    = $skip['plugins'];
		$session->state['manual']['theme']   = $skip['theme'];
		$session->state['manual']['step']    = null === $next ? 'done' : (int) $session->state['manual']['step'] + 1;
		$session->state['expires']           = time() + (int) $session->state['ttl'];
		try {
			$session->save();
		} catch ( \RuntimeException $e ) {
			$session->destroy();
			throw $e;
		}
	}

	private function print_manual_step( Session $session ): void {
		if ( null === $session->state ) {
			return;
		}
		$m       = $session->state['manual'];
		$machine = Bisector::import( $m['machine'] );
		if ( $machine->done() ) {
			$inv             = new Inventory();
			$inv->candidates = $m['inventory']['candidates'];
			$inv->kept       = $m['inventory']['kept'];
			$r               = array(
				'status'      => $machine->status(),
				'causes'      => $this->describe_causes( $machine, $inv, array() ),
				'residual'    => $machine->residual(),
				'steps'       => $m['history'],
				'requests'    => count( $m['history'] ),
				'duration_ms' => ( time() - (int) $session->state['created'] ) * 1000,
				'candidates'  => array_values( $inv->candidates ),
			);
			WP_CLI::log( '' );
			WP_CLI::log( Report::verdict( $r ) );
			WP_CLI::log( 'Your browser now sees the full site again. Run `wp bisect reset` to remove wp-bisect.' );
			return;
		}
		$skipped = array();
		foreach ( $m['inventory']['candidates'] as $id => $c ) {
			if ( ( 'theme' === $c['kind'] && $m['theme'] ) || in_array( $c['file'], $m['skip'], true ) ) {
				$skipped[] = $id;
			}
		}
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Step %s (%s): %d of %d candidates active.', $m['step'], $machine->phase(), count( $m['inventory']['candidates'] ) - count( $skipped ), count( $m['inventory']['candidates'] ) ) );
		WP_CLI::log( 'Skipped now: ' . ( $skipped ? implode( ', ', $skipped ) : 'nothing' ) );
		WP_CLI::log( 'Reload ' . $m['url'] . ' and check, then run `wp bisect good` or `wp bisect bad`.' );
	}

	/**
	 * @param array<string, mixed> $assoc
	 */
	private function inventory( array $assoc ): Inventory {
		$list = function ( $key ) use ( $assoc ) {
			$v = (string) Utils\get_flag_value( $assoc, $key, '' );
			return '' === $v ? array() : array_values( array_filter( array_map( 'trim', explode( ',', $v ) ) ) );
		};
		$inv = null;
		try {
			$inv = Inventory::collect( $list( 'keep' ), $list( 'only' ), (bool) Utils\get_flag_value( $assoc, 'theme', false ) );
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		if ( null === $inv ) {
			exit( 1 ); // Unreachable: WP_CLI::error() exits.
		}
		foreach ( $inv->warnings as $w ) {
			WP_CLI::warning( $w );
		}
		if ( ! $inv->ids() ) {
			WP_CLI::error( 'No candidates: no active plugins left after --keep/--only.' );
		}
		return $inv;
	}

	/**
	 * @param string[]             $args
	 * @param array<string, mixed> $assoc
	 * @return array<string, mixed>
	 */
	private function check_options( array $args, array $assoc ): array {
		$cli = (string) Utils\get_flag_value( $assoc, 'cli', '' );
		$list = function ( $key ) use ( $assoc ) {
			if ( ! isset( $assoc[ $key ] ) ) {
				return array();
			}
			$raw  = is_array( $assoc[ $key ] ) ? $assoc[ $key ] : array( $assoc[ $key ] );
			$out  = array();
			foreach ( $raw as $value ) {
				if ( is_scalar( $value ) ) {
					$out[] = (string) $value;
				}
			}
			return $out;
		};
		$o   = array(
			'url'          => '' === $cli ? $this->target_url( isset( $args[0] ) ? $args[0] : '/' ) : '',
			'status'       => isset( $assoc['status'] ) ? (int) $assoc['status'] : null,
			'contains'     => $list( 'contains' ),
			'not_contains' => $list( 'not-contains' ),
			'fatal'        => (bool) Utils\get_flag_value( $assoc, 'fatal', true ),
			'max_ttfb'     => isset( $assoc['max-ttfb'] ) ? (int) $assoc['max-ttfb'] : null,
			'samples'      => max( 1, (int) Utils\get_flag_value( $assoc, 'samples', 5 ) ),
			'timeout'      => max( 1, (int) Utils\get_flag_value( $assoc, 'timeout', 30 ) ),
			'insecure'     => (bool) Utils\get_flag_value( $assoc, 'insecure', false ),
			'connect_to'   => (string) Utils\get_flag_value( $assoc, 'connect-to', '' ),
			'cache_buster' => (bool) Utils\get_flag_value( $assoc, 'cache-buster', true ),
			'cli'          => $cli,
		);
		if ( '' !== $cli && ( null !== $o['status'] || null !== $o['max_ttfb'] || isset( $args[0] ) ) ) {
			WP_CLI::error( '--cli checks a WP-CLI command; it cannot be combined with a URL, --status or --max-ttfb.' );
		}
		if ( '' !== $cli && preg_match( '/(^|\s)--skip-(plugins|themes)\b/', $cli ) ) {
			WP_CLI::error( 'Do not pass --skip-plugins/--skip-themes in --cli; wp-bisect sets them for each step.' );
		}
		if ( '' !== $o['connect_to'] && ! preg_match( '/^[A-Za-z0-9.\-\[\]:]+:\d+$/', $o['connect_to'] ) ) {
			WP_CLI::error( '--connect-to must look like 127.0.0.1:8080.' );
		}
		return $o;
	}

	/**
	 * Absolute URL on this site. Tokens are only ever sent to the site's own host.
	 *
	 * @param string $arg
	 */
	private function target_url( $arg ): string {
		$url   = 0 === strpos( $arg, '/' ) ? home_url( $arg ) : $arg;
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$own   = array( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) || '' === $host ) {
			WP_CLI::error( "Not a URL or path: $arg" );
		}
		if ( ! in_array( $host, $own, true ) ) {
			WP_CLI::error( "Refusing to send signed requests to $host: it is not this site's host (" . implode( ', ', array_unique( $own ) ) . '). Use --url=<site> to pick a site on multisite, or --connect-to to reach the server by IP.' );
		}
		return $url;
	}

	/** Removes files of a session that can no longer be running; refuses if one is live. */
	private function clear_stale_session(): void {
		$session = new Session( WPMU_PLUGIN_DIR );
		if ( ! $session->exists() ) {
			return;
		}
		$st = $session->state;
		if ( null !== $st && ! $session->expired() && ! $this->is_dead_run( $st ) ) {
			WP_CLI::error( sprintf(
				'Another wp-bisect session (%s, started %s ago) is active. Finish it, or end it with `wp bisect reset`.',
				(string) ( $st['mode'] ?? '' ),
				human_time_diff( isset( $st['created'] ) ? (int) $st['created'] : 0 )
			) );
		}
		$session->destroy();
		WP_CLI::warning( 'Removed files left by an interrupted wp-bisect session.' );
	}

	/** @param array<string, mixed> $st */
	private function is_dead_run( array $st ): bool {
		if ( 'run' !== ( $st['mode'] ?? '' ) || empty( $st['pid'] ) || ! function_exists( 'posix_kill' ) ) {
			return false;
		}
		if ( posix_kill( (int) $st['pid'], 0 ) ) {
			return false;
		}
		return 1 !== posix_get_last_error(); // EPERM: alive, owned by someone else.
	}

	/**
	 * @param string $mode
	 * @param int    $ttl
	 */
	private function open_session( $mode, Inventory $inv, $ttl ): Session {
		$files = array();
		foreach ( $inv->candidates as $c ) {
			if ( 'plugin' === $c['kind'] ) {
				$files[] = $c['file'];
			}
		}
		$session = new Session( WPMU_PLUGIN_DIR );
		try {
			$session->create( $mode, $files, $inv->fallback_theme, $ttl, $this->wp_config_path() );
		} catch ( \RuntimeException $e ) {
			$session->destroy();
			WP_CLI::error( $e->getMessage() );
		}
		if ( 'run' === $mode ) {
			$this->register_cleanup( $session );
		}
		return $session;
	}

	private function wp_config_path(): string {
		foreach ( array( ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ) as $f ) {
			if ( is_file( $f ) ) {
				return $f;
			}
		}
		return '';
	}

	/**
	 * Interrupted runs clean up after themselves: on error exit, fatal error and Ctrl-C. If the process is killed outright, the session expires on its own and the next wp bisect command removes the files.
	 */
	private function register_cleanup( Session $session ): void {
		if ( $this->cleanup_registered ) {
			return;
		}
		$this->cleanup_registered = true;
		register_shutdown_function( function () use ( $session ) {
			$session->destroy();
		} );
		if ( function_exists( 'pcntl_signal' ) && function_exists( 'pcntl_async_signals' ) ) {
			pcntl_async_signals( true );
			foreach ( array( SIGINT, SIGTERM, SIGHUP ) as $sig ) {
				pcntl_signal( $sig, function () use ( $session ) {
					$session->destroy();
					fwrite( STDERR, "\nInterrupted; wp-bisect files removed.\n" );
					exit( 130 );
				} );
			}
		}
	}

	/** @param Session|null $session */
	private function cleanup( $session ): void {
		if ( $session ) {
			$session->destroy();
		}
	}

	/**
	 * Transport errors (no HTTP response at all) are retried, never counted as a failure.
	 *
	 * @param array{plugins: string[], slugs: string[], theme: bool} $skip
	 * @return array{failed: bool, evidence: string, ttfb_ms: float|null, fatal: array<string, mixed>|null, status: int|null}
	 */
	private function attempt_with_transport_retries( Checker $checker, array $skip, string $step ): array {
		for ( $i = 1; ; $i++ ) {
			try {
				return $checker->attempt( $skip, $step . ( $i > 1 ? "r$i" : '' ) );
			} catch ( TransportError $e ) {
				if ( $i >= 3 ) {
					throw new \RuntimeException( $e->getMessage() . ' (3 tries).' );
				}
				$this->progress( '     transport error, retrying: ' . $e->getMessage() );
				sleep( $i );
			}
		}
	}

	/**
	 * @param array<string, array<string, mixed>|null> $observed Last attempt per active set.
	 * @return array<int, array<string, mixed>>
	 */
	private function describe_causes( Bisector $b, Inventory $inv, array $observed ): array {
		$out = array();
		foreach ( $b->causes() as $cause ) {
			$closure  = $b->closure( $cause );
			$attempt  = isset( $observed[ implode( ',', $closure ) ] ) ? $observed[ implode( ',', $closure ) ] : null;
			$fatal    = null === $attempt || null === $attempt['fatal'] ? '' : sprintf( '%s at %s:%d: %s', $attempt['fatal']['source'], $attempt['fatal']['file'], $attempt['fatal']['line'], $attempt['fatal']['message'] );
			$out[]    = array(
				'plugins'  => $cause,
				'details'  => array_map( function ( $id ) use ( $inv ) {
					return $inv->candidates[ $id ];
				}, $cause ),
				'requires' => array_values( array_diff( $closure, $cause ) ),
				'fatal'    => $fatal,
			);
		}
		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>>         $steps
	 * @param array<string, array<string, mixed>|null> $observed
	 * @param float                                    $started
	 * @param string[]                                 $args
	 * @return array<string, mixed>
	 */
	private function result( Bisector $b, Inventory $inv, Checker $checker, array $steps, array $observed, $started, array $args ): array {
		return array(
			'tool'        => 'wp-bisect',
			'version'     => self::VERSION,
			'status'      => $b->status(),
			'exit_code'   => Report::exit_code( (string) $b->status() ),
			'site'        => array(
				'url'       => home_url( '/' ),
				'multisite' => is_multisite(),
				'wp'        => get_bloginfo( 'version' ),
				'php'       => PHP_VERSION,
			),
			'mode'        => $checker->is_cli() ? 'cli' : 'http',
			'target'      => $checker->is_cli() ? 'wp ' . $this->cli_target() : $this->target_url( isset( $args[0] ) ? $args[0] : '/' ),
			'checks'      => $checker->describe(),
			'candidates'  => array_values( $inv->candidates ),
			'kept'        => $inv->kept,
			'warnings'    => $inv->warnings,
			'steps'       => $steps,
			'causes'      => $this->describe_causes( $b, $inv, $observed ),
			'residual'    => $b->residual(),
			'requests'    => $checker->requests,
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
		);
	}

	private function cli_target(): string {
		$assoc = WP_CLI::get_runner()->assoc_args;
		return isset( $assoc['cli'] ) ? (string) $assoc['cli'] : '';
	}

	/**
	 * @param array<string, mixed> $r
	 * @param string               $format
	 * @param array<string, mixed> $assoc
	 */
	private function output( array $r, $format, array $assoc ): void {
		$report = (string) Utils\get_flag_value( $assoc, 'report', '' );
		if ( '' !== $report ) {
			if ( false === file_put_contents( $report, Report::markdown( $r ) ) ) {
				WP_CLI::warning( "Could not write $report." );
			}
		}
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
			return;
		}
		if ( 'markdown' === $format ) {
			WP_CLI::line( Report::markdown( $r ) );
			return;
		}
		Utils\format_items( 'table', Report::rows( $r ), array( 'step', 'phase', 'active', 'set', 'result', 'attempts', 'evidence' ) );
		$verdict = Report::verdict( $r );
		if ( Bisector::STATUS_FOUND === $r['status'] ) {
			WP_CLI::success( $verdict );
		} else {
			WP_CLI::warning( $verdict );
		}
	}

	/** @param string $line Progress goes to STDERR so --format=json output stays clean. */
	private function progress( $line ): void {
		fwrite( STDERR, $line . "\n" );
	}
}

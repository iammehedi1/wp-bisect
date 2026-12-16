<?php
namespace WPBisect\Tests;

use PHPUnit\Framework\TestCase;
use WPBisect\Checker;
use WPBisect\Session;
use WPBisect\TransportError;

require_once __DIR__ . "/../../loader/wp-bisect-loader.php";

final class CheckerTest extends TestCase {

	/** @var string */
	private $dir;

	/** @var Session */
	private $session;

	/** @var array<int, array{0: string, 1: string[]}> */
	private $sent = array();

	protected function setUp(): void {
		$this->dir     = sys_get_temp_dir() . '/wp-bisect-checker-' . bin2hex( random_bytes( 4 ) );
		$this->session = new Session( $this->dir );
		$this->session->create( 'run', array( 'a/a.php' ), null, 600 );
	}

	protected function tearDown(): void {
		$this->session->destroy();
		@rmdir( $this->dir );
	}

	/** @param array<int, array<string, mixed>> $responses Echo header is added unless 'no_echo'. */
	private function checker( array $options, array $responses ) {
		$c            = new Checker( $options + array( 'url' => 'https://example.test:443/shop/' ), $this->session );
		$c->transport = function ( $url, $headers ) use ( &$responses ) {
			$this->sent[] = array( $url, $headers );
			$r            = array_shift( $responses );
			if ( $r instanceof \Exception ) {
				throw $r;
			}
			$r += array( 'status' => 200, 'headers' => array(), 'body' => '<html>ok</html>', 'ttfb_ms' => 10.0 );
			if ( empty( $r['no_echo'] ) ) {
				// Act as the loader: verify the token and echo the step.
				$token = substr( $headers[0], strlen( 'X-WP-Bisect: ' ) );
				$parts = parse_url( $url );
				$auth  = \WP_Bisect_Loader::authorize(
					\WP_Bisect_Loader::read_state( $this->session->state_file() ),
					array( 'HTTP_X_WP_BISECT' => $token, 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $parts['host'], 'REQUEST_URI' => $parts['path'] . '?' . $parts['query'] ),
					array(),
					time()
				);
				$r['headers']['x-wp-bisect'] = $auth['ok'] ? $auth['step'] : 'rejected:' . $auth['reason'];
			}
			return $r;
		};
		return $c;
	}

	private function skip() {
		return array( 'plugins' => array( 'a/a.php' ), 'slugs' => array( 'a' ), 'theme' => false );
	}

	public function test_default_port_is_left_out_of_the_token_host_and_loader_accepts_it() {
		$r = $this->checker( array(), array( array() ) )->attempt( $this->skip(), 's1' );
		$this->assertFalse( $r['failed'], $r['evidence'] );
		$this->assertStringContainsString( '/shop/?wp-bisect=', $this->sent[0][0] );
	}

	public function test_status_and_body_checks() {
		$c = $this->checker( array( 'status' => 200, 'contains' => array( 'Add to cart' ) ), array( array( 'status' => 200, 'body' => 'no button' ) ) );
		$r = $c->attempt( $this->skip(), 's1' );
		$this->assertTrue( $r['failed'] );
		$this->assertSame( 'body lacks "Add to cart"', $r['evidence'] );

		$c = $this->checker( array(), array( array( 'status' => 503 ) ) );
		$this->assertSame( 'HTTP 503', $c->attempt( $this->skip(), 's1' )['evidence'] );
	}

	public function test_fatal_marker_in_body_is_decoded() {
		$info = array( 'type' => 1, 'message' => 'Uncaught Error: boom', 'file' => 'wp-content/plugins/a/a.php', 'line' => 7, 'source' => 'plugin:a' );
		$body = "partial page\n<!-- wp-bisect-fatal:" . rtrim( strtr( base64_encode( (string) json_encode( $info ) ), '+/', '-_' ), '=' ) . ' -->';
		$r    = $this->checker( array(), array( array( 'status' => 200, 'body' => $body ) ) )->attempt( $this->skip(), 's1' );
		$this->assertTrue( $r['failed'] );
		$this->assertSame( 'PHP fatal in plugin:a at wp-content/plugins/a/a.php:7: Uncaught Error: boom', $r['evidence'] );
	}

	public function test_ttfb_uses_median_after_warmup() {
		$responses = array( array( 'ttfb_ms' => 2000.0 ) ); // Warm-up, discarded.
		foreach ( array( 300.0, 900.0, 950.0, 100.0, 1000.0 ) as $t ) {
			$responses[] = array( 'ttfb_ms' => $t );
		}
		$r = $this->checker( array( 'max_ttfb' => 800, 'samples' => 5 ), $responses )->attempt( $this->skip(), 's1' );
		$this->assertTrue( $r['failed'] );
		$this->assertStringStartsWith( 'median TTFB 900 ms > 800 ms (5 samples', $r['evidence'] );
		$this->assertCount( 6, $this->sent );
	}

	public function test_cached_response_without_loader_echo_aborts() {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'without the X-WP-Bisect header' );
		$this->checker( array(), array( array( 'no_echo' => true, 'status' => 200 ) ) )->attempt( $this->skip(), 's1' );
	}

	public function test_5xx_without_echo_counts_as_failure() {
		$r = $this->checker( array(), array( array( 'no_echo' => true, 'status' => 502 ) ) )->attempt( $this->skip(), 's1' );
		$this->assertTrue( $r['failed'] );
	}

	public function test_loader_rejection_is_explained() {
		$c            = $this->checker( array(), array() );
		$c->transport = function () {
			return array( 'status' => 200, 'headers' => array( 'x-wp-bisect' => 'rejected:no-session' ), 'body' => '', 'ttfb_ms' => 1.0 );
		};
		$this->expectExceptionMessage( 'cannot read the session file' );
		$c->attempt( $this->skip(), 's1' );
	}

	public function test_transport_errors_propagate_as_such() {
		$this->expectException( TransportError::class );
		$this->checker( array(), array( new TransportError( 'timeout' ) ) )->attempt( $this->skip(), 's1' );
	}

	public function test_cli_mode_builds_skip_flags_and_judges_exit_code() {
		$c           = new Checker( array( 'cli' => 'cron event run --due-now', 'not_contains' => array( 'Warning' ) ) );
		$seen        = array();
		$c->launcher = function ( $cmd ) use ( &$seen ) {
			$seen[] = $cmd;
			return (object) array( 'stdout' => 'Success', 'stderr' => count( $seen ) > 1 ? "PHP Fatal error: x\nmore" : '', 'return_code' => count( $seen ) > 1 ? 255 : 0 );
		};
		$this->assertFalse( $c->attempt( array( 'plugins' => array(), 'slugs' => array(), 'theme' => false ), 's1' )['failed'] );
		$r = $c->attempt( array( 'plugins' => array( 'a/a.php', 'b/b.php' ), 'slugs' => array( 'a', 'b' ), 'theme' => true ), 's2' );
		$this->assertSame( 'cron event run --due-now --skip-plugins= --skip-themes=', $seen[0] );
		$this->assertSame( 'cron event run --due-now --skip-plugins=a,b --skip-themes', $seen[1] );
		$this->assertSame( 'exit 255: PHP Fatal error: x', $r['evidence'] );
	}

	public function test_median() {
		$this->assertSame( 2.0, Checker::median( array( 3.0, 1.0, 2.0 ) ) );
		$this->assertSame( 2.5, Checker::median( array( 4.0, 1.0, 2.0, 3.0 ) ) );
		$this->assertSame( 0.0, Checker::median( array() ) );
	}

	public function test_ttfb_evidence_keeps_fractional_ms() {
		$responses = array(
			array( 'ttfb_ms' => 100.0 ), // Warm-up, discarded.
			array( 'ttfb_ms' => 900.2 ),
			array( 'ttfb_ms' => 900.8 ),
			array( 'ttfb_ms' => 901.0 ),
		);
		$r         = $this->checker( array( 'max_ttfb' => 900, 'samples' => 3 ), $responses )->attempt( $this->skip(), 's1' );
		$this->assertTrue( $r['failed'] );
		$this->assertSame( 'median TTFB 900.8 ms > 900 ms (3 samples: 900.2, 900.8, 901)', $r['evidence'] );
	}

	public function test_cache_buster_query_goes_before_url_fragment() {
		$c           = new Checker( array( 'url' => 'https://example.test:443/shop/#section' ), $this->session );
		$seen        = '';
		$c->transport = function ( $url ) use ( &$seen ) {
			$seen = $url;
			return array( 'status' => 200, 'headers' => array( 'x-wp-bisect' => 's1' ), 'body' => 'ok', 'ttfb_ms' => 1.0 );
		};
		$r            = $c->attempt( $this->skip(), 's1' );
		$this->assertFalse( $r['failed'], $r['evidence'] );
		$this->assertStringContainsString( '/shop/?wp-bisect=', $seen );
		$this->assertStringEndsWith( '#section', $seen );
	}

	public function test_5xx_without_echo_fails_even_when_status_is_expected() {
		$r = $this->checker( array( 'status' => 502 ), array( array( 'no_echo' => true, 'status' => 502 ) ) )->attempt( $this->skip(), 's1' );
		$this->assertTrue( $r['failed'] );
		$this->assertStringContainsString( 'without the X-WP-Bisect header', $r['evidence'] );
	}

	public function test_cli_stderr_evidence_does_not_split_utf8() {
		$c           = new Checker( array( 'cli' => 'demo' ) );
		$c->launcher = function () {
			return (object) array( 'stdout' => '', 'stderr' => 'longer ' . str_repeat( '€', 100 ) . "\nsecond", 'return_code' => 1 );
		};
		$r           = $c->attempt( array( 'plugins' => array(), 'slugs' => array(), 'theme' => false ), 's1' );
		$this->assertTrue( $r['failed'] );
		$this->assertStringStartsWith( 'exit 1: longer ', $r['evidence'] );
		$this->assertSame( 1, preg_match( '//u', $r['evidence'] ) );
	}

	public function test_connect_to_port_handles_uppercase_scheme() {
		$m = new \ReflectionMethod( Checker::class, 'port_for_url' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$this->assertSame( 443, $m->invoke( null, 'HTTPS://example.test/shop/' ) );
		$this->assertSame( 443, $m->invoke( null, 'https://example.test/shop/' ) );
		$this->assertSame( 80, $m->invoke( null, 'HTTP://example.test/shop/' ) );
		$this->assertSame( 8443, $m->invoke( null, 'HTTPS://example.test:8443/shop/' ) );
	}
}

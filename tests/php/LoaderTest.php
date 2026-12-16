<?php
namespace WPBisect\Tests;

use PHPUnit\Framework\TestCase;
use WPBisect\Bisector;
use WPBisect\Inventory;
use WPBisect\Session;

require_once __DIR__ . '/../../loader/wp-bisect-loader.php';

/**
 * The loader's authorisation is a pure function; these tests sign tokens with the
 * CLI's Session class and check them with the loader, so both halves must agree.
 */
final class LoaderTest extends TestCase {

	/** @var string */
	private $dir;

	/** @var Session */
	private $session;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/wp-bisect-test-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/mu-plugins', 0755, true );
		$this->session = new Session( $this->dir . '/mu-plugins' );
		$this->session->create( 'run', array( 'a/a.php', 'b/b.php', 'hello.php' ), array( 'template' => 'twentytwentyfour', 'stylesheet' => 'twentytwentyfour' ), 600 );
	}

	protected function tearDown(): void {
		$this->session->destroy();
		@rmdir( $this->dir . '/mu-plugins' );
		@rmdir( $this->dir );
	}

	/** @return array<string, string> */
	private function server( $token, $uri = '/shop/?wp-bisect=1', $method = 'GET', $host = 'example.test' ) {
		return array(
			'HTTP_X_WP_BISECT' => $token,
			'REQUEST_URI'      => $uri,
			'REQUEST_METHOD'   => $method,
			'HTTP_HOST'        => $host,
		);
	}

	private function state() {
		return \WP_Bisect_Loader::read_state( $this->session->state_file() );
	}

	private function token( array $skip = array( 'a/a.php' ), $theme = false ) {
		return $this->session->request_token( 'GET', 'example.test', '/shop/?wp-bisect=1', $skip, $theme, 's3' );
	}

	public function test_files_are_written_and_removed() {
		$this->assertFileExists( $this->session->loader_file() );
		$this->assertTrue( Session::is_our_loader( $this->session->loader_file() ) );
		$this->assertStringStartsWith( "<?php exit; ?>\n", (string) file_get_contents( $this->session->state_file() ) );
		$removed = $this->session->destroy();
		$this->assertCount( 3, $removed );
		$this->assertFileDoesNotExist( $this->session->loader_file() );
		$this->assertSame( array(), $this->session->leftovers() );
		$this->assertSame( array(), $this->session->destroy(), 'reset is idempotent' );
	}

	public function test_unsigned_request_is_ignored() {
		$this->assertNull( \WP_Bisect_Loader::authorize( $this->state(), array( 'REQUEST_METHOD' => 'GET' ), array(), time() ) );
	}

	public function test_valid_token_skips_listed_plugins() {
		$r = \WP_Bisect_Loader::authorize( $this->state(), $this->server( $this->token( array( 'a/a.php', 'hello.php' ), true ) ), array(), time() );
		$this->assertTrue( $r['ok'], (string) $r['reason'] );
		$this->assertSame( array( 'a/a.php', 'hello.php' ), $r['skip'] );
		$this->assertTrue( $r['theme'] );
		$this->assertSame( 's3', $r['step'] );
	}

	public function test_skips_outside_candidates_are_dropped() {
		$r = \WP_Bisect_Loader::authorize( $this->state(), $this->server( $this->token( array( 'security/security.php', 'b/b.php' ) ) ), array(), time() );
		$this->assertSame( array( 'b/b.php' ), $r['skip'] );
	}

	/** @return array<string, array{0: string, 1: callable}> */
	public static function rejections() {
		return array(
			'tampered payload' => array( 'bad-signature', function ( $t ) {
				$p    = explode( '.', $t );
				$p[1] = Session::b64url( (string) str_replace( 'a/a.php', 'b/b.php', (string) base64_decode( strtr( $p[1], '-_', '+/' ) ) ) );
				return array( implode( '.', $p ), null, null, null, 0 );
			} ),
			'tampered signature' => array( 'bad-signature', function ( $t ) {
				return array( substr( $t, 0, -2 ) . ( 'AA' === substr( $t, -2 ) ? 'BB' : 'AA' ), null, null, null, 0 );
			} ),
			'garbage'            => array( 'malformed', function () {
				return array( 'hello', null, null, null, 0 );
			} ),
			'other uri'          => array( 'binding', function ( $t ) {
				return array( $t, '/wp-admin/', null, null, 0 );
			} ),
			'post'               => array( 'method', function ( $t ) {
				return array( $t, null, 'POST', null, 0 );
			} ),
			'other host'         => array( 'host', function ( $t ) {
				return array( $t, null, null, 'evil.example', 0 );
			} ),
			'expired token'      => array( 'token-expired', function ( $t ) {
				return array( $t, null, null, null, 200 );
			} ),
			'expired session'    => array( 'session-expired', function ( $t ) {
				return array( $t, null, null, null, 700 );
			} ),
		);
	}

	/** @dataProvider rejections */
	public function test_rejects( $reason, callable $mutate ) {
		list( $token, $uri, $method, $host, $later ) = $mutate( $this->token() );
		$server = $this->server( $token, $uri ?: '/shop/?wp-bisect=1', $method ?: 'GET', $host ?: 'example.test' );
		$r      = \WP_Bisect_Loader::authorize( $this->state(), $server, array(), time() + $later );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( $reason, $r['reason'] );
		$this->assertSame( array(), $r['skip'] );
	}

	public function test_token_from_another_session_is_rejected() {
		$token = $this->token();
		$this->session->destroy();
		$this->session->create( 'run', array( 'a/a.php' ), null, 600 );
		$r = \WP_Bisect_Loader::authorize( $this->state(), $this->server( $token ), array(), time() );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'bad-signature', $r['reason'] );
	}

	public function test_no_session_file_means_inert() {
		$token = $this->token();
		$this->session->destroy();
		$r = \WP_Bisect_Loader::authorize( \WP_Bisect_Loader::read_state( $this->session->state_file() ), $this->server( $token ), array(), time() );
		$this->assertSame( 'no-session', $r['reason'] );
	}

	public function test_request_token_cannot_be_used_as_cookie() {
		$r = \WP_Bisect_Loader::authorize( $this->state(), array( 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/' ), array( 'wp_bisect' => $this->token() ), time() );
		$this->assertSame( 'kind', $r['reason'] );
	}

	public function test_manual_cookie_uses_skip_set_from_session_file() {
		$this->session->state['manual'] = array( 'step' => 4, 'skip' => array( 'b/b.php' ), 'theme' => false );
		$this->session->save();
		$cookie = $this->session->sign( array( 'k' => 'man', 'exp' => time() + 3600, 'h' => 'example.test' ) );
		$r      = \WP_Bisect_Loader::authorize( $this->state(), array( 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/any/page/' ), array( 'wp_bisect' => $cookie ), time() );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'b/b.php' ), $r['skip'] );
		$this->assertSame( 'manual-4', $r['step'] );
	}

	public function test_link_token_cannot_be_used_as_request_header() {
		$r = \WP_Bisect_Loader::authorize( $this->state(), $this->server( $this->session->link_token( 'example.test', '/shop/' ) ), array(), time() );
		$this->assertSame( 'kind', $r['reason'] );
	}

	public function test_long_lived_request_token_is_rejected() {
		$t = $this->session->sign( array( 'k' => 'req', 'exp' => time() + 3600, 'm' => 'GET', 'h' => 'example.test', 'u' => '/shop/?wp-bisect=1', 'skip' => array() ) );
		$this->assertSame( 'kind', \WP_Bisect_Loader::authorize( $this->state(), $this->server( $t ), array(), time() )['reason'] );
	}

	public function test_state_file_is_not_readable_as_json_over_http() {
		// Executed by PHP it exits before printing anything.
		$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $this->session->state_file() ) );
		$this->assertSame( '', (string) $out );
	}

	public function test_refuses_to_overwrite_foreign_loader_file() {
		$this->session->destroy();
		file_put_contents( $this->session->loader_file(), "<?php\n/* Plugin Name: someone else */\n" );
		try {
			$this->session->create( 'run', array(), null, 60 );
			$this->fail( 'expected exception' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'refusing to overwrite', $e->getMessage() );
		}
		$this->session->destroy();
		$this->assertFileExists( $this->session->loader_file(), 'reset never deletes a file it did not write' );
		unlink( $this->session->loader_file() );
	}

	public function test_source_attribution() {
		$this->assertSame( 'other', \WP_Bisect_Loader::source_of( '/srv/elsewhere/x.php' ) );
	}

	public function test_loader_is_inert_without_wordpress() {
		// Including the file outside WordPress only defines the class.
		$this->assertTrue( class_exists( 'WP_Bisect_Loader', false ) );
		$this->assertSame( \WPBisect\Command::VERSION, \WP_Bisect_Loader::VERSION );
	}

	/** @return array<string, mixed> Session state in manual mode. */
	private function manual_state() {
		$this->session->state['manual'] = array( 'step' => 1 );
		$this->session->save();
		return $this->state();
	}

	public function test_link_is_single_use() {
		$state = $this->manual_state();
		$link  = $this->session->link_token( 'example.test', '/shop/' );
		$dir   = dirname( $this->session->state_file() );
		$c1    = \WP_Bisect_Loader::check_link( $link, $state, 'example.test', '/shop/', time() );
		$this->assertNotNull( $c1 );
		$this->assertTrue( \WP_Bisect_Loader::claim_link( $dir, (string) $c1['id'] ), 'first exchange claims the link' );
		$c2 = \WP_Bisect_Loader::check_link( $link, $state, 'example.test', '/shop/', time() );
		$this->assertNotNull( $c2, 'signature is still valid' );
		$this->assertFalse( \WP_Bisect_Loader::claim_link( $dir, (string) $c2['id'] ), 'second exchange is refused' );
		$other = \WP_Bisect_Loader::check_link( $this->session->link_token( 'example.test', '/shop/' ), $state, 'example.test', '/shop/', time() );
		$this->assertNotNull( $other );
		$this->assertNotSame( $c1['id'], $other['id'], 'each link gets its own id' );
		$this->session->destroy();
		$this->assertSame( array(), $this->session->leftovers(), 'reset removes the used-link marker' );
	}

	public function test_link_is_bound_to_uri_host_and_manual_session() {
		$state = $this->manual_state();
		$link  = $this->session->link_token( 'example.test', '/shop/' );
		$this->assertNull( \WP_Bisect_Loader::check_link( $link, $state, 'example.test', '/checkout/', time() ), 'different URI' );
		$this->assertNull( \WP_Bisect_Loader::check_link( $link, $state, 'other.test', '/shop/', time() ), 'different host' );
		$this->assertNull( \WP_Bisect_Loader::check_link( $link, $state, 'example.test', '/shop/', time() + 601 ), 'expired' );
		$this->assertNull( \WP_Bisect_Loader::check_link( $this->token(), $state, 'example.test', '/shop/', time() ), 'request token is not a link' );
		$run = $state;
		unset( $run['manual'] );
		$this->assertNull( \WP_Bisect_Loader::check_link( $link, $run, 'example.test', '/shop/', time() ), 'not in manual mode' );
		$this->assertNotNull( \WP_Bisect_Loader::check_link( $link, $state, 'EXAMPLE.test', '/shop/', time() ) );
	}

	public function test_default_port_is_left_out_of_manual_link_host() {
		$state = $this->manual_state();
		$host  = Session::host_for_url( 'https://example.test:443/shop/' );
		$this->assertSame( 'example.test', $host );
		$this->assertSame( 'example.test:8443', Session::host_for_url( 'https://example.test:8443/shop/' ) );
		$this->assertSame( 'example.test', Session::host_for_url( 'http://EXAMPLE.test:80/' ) );
		$link = $this->session->link_token( (string) $host, '/shop/' );
		$this->assertNotNull( \WP_Bisect_Loader::check_link( $link, $state, 'example.test', '/shop/', time() ) );
		$wrong = $this->session->link_token( 'example.test:443', '/shop/' );
		$this->assertNull( \WP_Bisect_Loader::check_link( $wrong, $state, 'example.test', '/shop/', time() ), 'an explicit default port does not match the browser Host header' );
	}

	public function test_describe_error_trims_crlf_and_keeps_utf8_valid() {
		$crlf = \WP_Bisect_Loader::describe_error( array( 'type' => 1, 'message' => "boom\r\nsecond", 'file' => '/x.php', 'line' => 2 ) );
		$this->assertSame( 'boom', $crlf['message'] );
		$long = \WP_Bisect_Loader::describe_error( array( 'type' => 1, 'message' => 'a' . str_repeat( '€', 400 ), 'file' => '/x.php', 'line' => 2 ) );
		$this->assertSame( 1, preg_match( '//u', $long['message'] ) );
		preg_match_all( '/./us', $long['message'], $m );
		$this->assertCount( 300, $m[0] );
	}

	public function test_fatal_with_invalid_utf8_is_still_reported() {
		if ( DIRECTORY_SEPARATOR === '\\' || ! function_exists( 'shell_exec' ) ) {
			$this->markTestSkipped( 'shell_exec is unavailable on this platform.' );
		}
		$script = sys_get_temp_dir() . '/wp-bisect-fatal-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$loader = realpath( __DIR__ . '/../../loader/wp-bisect-loader.php' );
		file_put_contents( $script, "<?php\nerror_reporting(E_ALL);\nrequire " . var_export( $loader, true ) . ";\nregister_shutdown_function(array('WP_Bisect_Loader', 'on_shutdown'));\ntrigger_error(\"boom \\xff byte\", E_USER_ERROR);\n" );
		try {
			$out   = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=0 ' . escapeshellarg( $script ) . ' 2>/dev/null' );
			$fatal = \WPBisect\Checker::extract_fatal( array(), $out );
			$this->assertIsArray( $fatal );
			$this->assertStringContainsString( 'boom', (string) $fatal['message'] );
		} finally {
			@unlink( $script );
		}
	}

	/** @return array<string, mixed> */
	private function valid_manual_state(): array {
		$inv     = Inventory::build( array( 'a/a.php' ), array(), array( 'a/a.php' => array( 'Name' => 'A' ) ) );
		$machine = new Bisector( $inv->ids(), $inv->deps );
		$state   = $this->session->state;
		$state['mode']   = 'manual';
		$state['manual'] = array(
			'url'       => 'https://example.test/',
			'inventory' => array( 'candidates' => $inv->candidates, 'deps' => $inv->deps, 'kept' => $inv->kept ),
			'machine'   => $machine->export(),
			'history'   => array(),
			'step'      => 0,
			'skip'      => array(),
			'theme'     => false,
		);
		return $state;
	}

	public function test_valid_manual_state_is_accepted_by_both_readers() {
		$file = $this->session->state_file();
		file_put_contents( $file, "<?php exit; ?>\n" . json_encode( $this->valid_manual_state() ) );
		$s = new Session( $this->dir . '/mu-plugins' );
		$this->assertIsArray( $s->state );
		$this->assertIsArray( \WP_Bisect_Loader::read_state( $file ) );
	}

	public function test_malformed_session_state_is_ignored() {
		$file  = $this->session->state_file();
		$valid = $this->valid_manual_state();
		$cases = array(
			'[]',
			'{"sid":[],"key":"x","expires":1}',
			'{"sid":"s","key":"k","expires":"soon"}',
			'{bad',
			'{"sid":"s","key":"k","mode":"manual","created":1,"expires":9999999999,"ttl":60,"manual":{"url":"/","inventory":[],"machine":[],"history":[],"step":0,"skip":[],"theme":false}}',
			'{"sid":"s","key":"k","mode":"run","created":1,"expires":9999999999,"ttl":60,"candidates":["a",[]]}',
			'{"sid":"s","key":"k","mode":"run","created":1,"expires":9999999999,"ttl":60,"fallback_theme":{"template":"x"}}',
			'{"sid":"s","key":"k","mode":"bogus","created":1,"expires":9999999999,"ttl":60}',
		);
		foreach ( array( 'mode', 'created', 'ttl' ) as $key ) {
			$bad = $valid;
			unset( $bad[ $key ] );
			$cases[] = json_encode( $bad );
		}
		$shallow = $valid;
		$shallow['manual']['inventory'] = array();
		$shallow['manual']['machine']   = array();
		$cases[]                        = json_encode( $shallow );
		foreach ( $cases as $body ) {
			file_put_contents( $file, "<?php exit; ?>\n" . $body );
			$s = new Session( $this->dir . '/mu-plugins' );
			$this->assertNull( $s->state, $body );
			$this->assertTrue( $s->expired(), $body );
			$this->assertNull( \WP_Bisect_Loader::read_state( $file ), $body );
		}
	}

	public function test_save_refuses_state_with_invalid_utf8() {
		$this->session->state['candidates'] = array( "a/\xff.php" );
		$this->expectException( \RuntimeException::class );
		$this->session->save();
	}

	public function test_array_cookie_or_header_is_ignored() {
		$server = $this->server( array( 'x' ) );
		$this->assertNull( \WP_Bisect_Loader::authorize( $this->state(), $server, array(), time() ) );
		$server = array( 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.test' );
		$this->assertNull( \WP_Bisect_Loader::authorize( $this->state(), $server, array( 'wp_bisect' => array( 'x' ) ), time() ) );
	}

	public function test_link_parameter_handles_malformed_query_values() {
		$this->assertNull( \WP_Bisect_Loader::link_parameter( array() ) );
		$this->assertSame( 'tok', \WP_Bisect_Loader::link_parameter( array( 'wp_bisect_link' => 'tok' ) ) );
		$this->assertSame( '', \WP_Bisect_Loader::link_parameter( array( 'wp_bisect_link' => array( 'x' ) ) ) );
	}

	public function test_redirect_location_stays_on_same_site() {
		$this->assertSame( '/shop/', \WP_Bisect_Loader::redirect_location( '/shop/' ) );
		$this->assertSame( '/', \WP_Bisect_Loader::redirect_location( '/' ) );
		$this->assertSame( '/', \WP_Bisect_Loader::redirect_location( '//evil.example/x' ) );
		$this->assertSame( '/', \WP_Bisect_Loader::redirect_location( '/\\evil.example/' ) );
		$this->assertSame( '/', \WP_Bisect_Loader::redirect_location( 'https://evil.example/' ) );
		$this->assertSame( '/', \WP_Bisect_Loader::redirect_location( "/a\r\nb" ) );
	}
}

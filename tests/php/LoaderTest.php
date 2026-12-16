<?php
namespace WPBisect\Tests;

use PHPUnit\Framework\TestCase;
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
}

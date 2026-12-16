<?php
namespace {
	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) {
			return parse_url( $url, $component );
		}
	}
	if ( ! function_exists( 'home_url' ) ) {
		function home_url( $path = '' ) {
			$path = (string) $path;
			return 'https://example.test' . ( '' === $path ? '' : ( '/' === $path[0] ? $path : '/' . $path ) );
		}
	}
	if ( ! function_exists( 'site_url' ) ) {
		function site_url( $path = '' ) {
			return home_url( $path );
		}
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $options = 0, $depth = 512 ) {
			return json_encode( $data, $options, $depth );
		}
	}
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static $lines = array();
			public static function error( $message ) {
				throw new \RuntimeException( (string) $message );
			}
			public static function line( $message ) {
				self::$lines[] = (string) $message;
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\get_flag_value' ) ) {
		/**
		 * @param array<string, mixed> $assoc_args
		 * @param string               $flag
		 * @param mixed                $default
		 * @return mixed
		 */
		function get_flag_value( $assoc_args, $flag, $default = null ) {
			return array_key_exists( $flag, $assoc_args ) ? $assoc_args[ $flag ] : $default;
		}
	}
}

namespace WPBisect\Tests {

	use PHPUnit\Framework\TestCase;
	use WPBisect\Bisector;
	use WPBisect\Command;
	use WPBisect\Inventory;
	use WPBisect\Session;

	final class CommandTest extends TestCase {

		/** @param mixed[] $args */
		private function invoke( string $method, array $args ) {
			$m = new \ReflectionMethod( Command::class, $method );
			if ( PHP_VERSION_ID < 80100 ) {
				$m->setAccessible( true );
			}
			return $m->invokeArgs( new Command(), $args );
		}

		public function test_target_url_accepts_uppercase_scheme() {
			$this->assertSame( 'HTTPS://example.test/shop/', $this->invoke( 'target_url', array( 'HTTPS://example.test/shop/' ) ) );
		}

		public function test_check_options_accepts_repeated_text_filters() {
			$o = $this->invoke( 'check_options', array( array(), array( 'contains' => array( 'one', 'two' ), 'not-contains' => 'bad' ) ) );
			$this->assertSame( array( 'one', 'two' ), $o['contains'] );
			$this->assertSame( array( 'bad' ), $o['not_contains'] );
		}

		public function test_json_output_handles_invalid_utf8() {
			\WP_CLI::$lines = array();
			$r              = array(
				'status' => 'found',
				'steps'  => array( array( 'evidence' => "bad \xff byte" ) ),
			);
			$this->invoke( 'output', array( $r, 'json', array() ) );
			$this->assertNotEmpty( \WP_CLI::$lines );
			$decoded = json_decode( end( \WP_CLI::$lines ), true );
			$this->assertIsArray( $decoded );
			$this->assertSame( 'found', $decoded['status'] );
		}

		public function test_advance_removes_files_when_state_cannot_be_encoded() {
			$dir     = sys_get_temp_dir() . '/wp-bisect-advance-' . bin2hex( random_bytes( 4 ) );
			$session = new Session( $dir );
			$session->create( 'manual', array( 'a/a.php' ), null, 60 );
			$session->state['manual']    = array( 'step' => 0 );
			$session->state['candidates'] = array( "a/\xff.php" );

			try {
				$this->invoke( 'advance', array( $session, new Bisector( array() ), new Inventory() ) );
				$this->fail( 'expected RuntimeException' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( 'Cannot encode session state.', $e->getMessage() );
			}

			$this->assertFileDoesNotExist( $session->loader_file() );
			$this->assertDirectoryDoesNotExist( dirname( $session->state_file() ) );
			@rmdir( $dir );
		}
	}
}

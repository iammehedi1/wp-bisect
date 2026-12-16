<?php
/**
 * Plugin Name: wp-bisect loader (temporary)
 * Description: Installed by `wp bisect`. Skips plugins only for requests that carry a valid token signed by the running CLI session; every other request is untouched. Remove with `wp bisect reset`, or delete this file and the wp-bisect/ folder next to it.
 * Version: 1.0.2
 * Author: wp-bisect
 * License: MIT
 *
 * Safety model, in short:
 * - active_plugins and active_sitewide_plugins are never written. Skips are applied by
 *   filtering the option values on read, for one request at a time.
 * - A request is only affected when it carries a token signed (HMAC-SHA256) with the
 *   session key. Tokens are bound to method, host and URI, and expire in minutes.
 * - The session file holds the key. It is a .php file that exits when requested over
 *   HTTP; this loader reads it as text, so opcache never serves a stale copy.
 * - After the session expires the loader is inert even if nobody runs `wp bisect reset`.
 *
 * This file must stay standalone and PHP 7.4 compatible: it runs before plugins load.
 *
 * @package WPBisect
 */

if ( ! class_exists( 'WP_Bisect_Loader', false ) ) {

	/**
	 * Verifies signed requests and applies the per-request plugin skips.
	 */
	final class WP_Bisect_Loader {

		const VERSION       = '1.0.2';
		const HEADER        = 'HTTP_X_WP_BISECT';
		const COOKIE        = 'wp_bisect';
		const LINK_PARAM    = 'wp_bisect_link';
		const MAX_TOKEN_TTL = 300;
		const STATE_PREFIX  = "<?php exit; ?>\n";

		/** @return string */
		public static function state_file() {
			return __DIR__ . '/wp-bisect/session.php';
		}

		/**
		 * Reads the session file as text (never include(): opcache could serve an old copy).
		 *
		 * @param string $file
		 * @return array<string, mixed>|null
		 */
		public static function read_state( $file ) {
			if ( ! is_file( $file ) ) {
				return null;
			}
			$raw = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- unreadable means inert.
			if ( ! is_string( $raw ) || 0 !== strpos( $raw, self::STATE_PREFIX ) ) {
				return null;
			}
			$state = json_decode( substr( $raw, strlen( self::STATE_PREFIX ) ), true );
			return is_array( $state ) && self::state_is_valid( $state ) ? $state : null;
		}

		/** @param array<string, mixed> $state */
		private static function state_is_valid( array $state ): bool {
			if ( ! isset( $state['sid'], $state['key'], $state['expires'], $state['mode'], $state['created'], $state['ttl'] )
				|| ! is_string( $state['sid'] ) || ! is_string( $state['key'] ) || ! is_string( $state['mode'] )
				|| ! in_array( $state['mode'], array( 'run', 'manual' ), true )
				|| ! is_numeric( $state['expires'] ) || ! is_numeric( $state['created'] ) || ! is_numeric( $state['ttl'] ) ) {
				return false;
			}
			foreach ( array( 'pid' => 'is_numeric', 'perm_ref' => 'is_string' ) as $key => $check ) {
				if ( array_key_exists( $key, $state ) && ! $check( $state[ $key ] ) ) {
					return false;
				}
			}
			if ( array_key_exists( 'created_mu_dir', $state ) && ! is_bool( $state['created_mu_dir'] ) ) {
				return false;
			}
			if ( array_key_exists( 'candidates', $state ) && ! self::string_list( $state['candidates'] ) ) {
				return false;
			}
			if ( array_key_exists( 'fallback_theme', $state ) && null !== $state['fallback_theme'] ) {
				$fallback = $state['fallback_theme'];
				if ( ! is_array( $fallback ) || ! isset( $fallback['template'], $fallback['stylesheet'] )
					|| ! is_string( $fallback['template'] ) || ! is_string( $fallback['stylesheet'] ) ) {
					return false;
				}
			}
			$manual = array_key_exists( 'manual', $state ) ? $state['manual'] : null;
			if ( null !== $manual ) {
				if ( ! is_array( $manual ) ) {
					return false;
				}
				if ( array_key_exists( 'skip', $manual ) && ! self::string_list( $manual['skip'] ) ) {
					return false;
				}
				if ( array_key_exists( 'theme', $manual ) && ! is_bool( $manual['theme'] ) ) {
					return false;
				}
				if ( array_key_exists( 'step', $manual ) && ! is_scalar( $manual['step'] ) ) {
					return false;
				}
			}
			if ( 'manual' === $state['mode'] ) {
				return is_array( $manual ) && self::manual_is_valid( $manual );
			}
			return true;
		}

		/** @param mixed $list */
		private static function string_list( $list ): bool {
			if ( ! is_array( $list ) ) {
				return false;
			}
			foreach ( $list as $value ) {
				if ( ! is_string( $value ) ) {
					return false;
				}
			}
			return true;
		}

		/** @param array<string, mixed> $manual */
		private static function manual_is_valid( array $manual ): bool {
			foreach ( array( 'url', 'inventory', 'machine', 'history', 'step', 'skip', 'theme' ) as $key ) {
				if ( ! array_key_exists( $key, $manual ) ) {
					return false;
				}
			}
			if ( ! is_string( $manual['url'] ) || ! is_array( $manual['inventory'] ) || ! is_array( $manual['machine'] )
				|| ! is_array( $manual['history'] ) || ! is_scalar( $manual['step'] ) || ! is_bool( $manual['theme'] )
				|| ! self::string_list( $manual['skip'] ) ) {
				return false;
			}
			$inventory = $manual['inventory'];
			if ( ! isset( $inventory['candidates'], $inventory['deps'], $inventory['kept'] )
				|| ! is_array( $inventory['candidates'] ) || ! is_array( $inventory['deps'] ) || ! is_array( $inventory['kept'] )
				|| ! self::candidate_list( $inventory['candidates'] ) || ! self::dependency_list( $inventory['deps'] )
				|| ! self::string_list( $inventory['kept'] ) ) {
				return false;
			}
			$machine = $manual['machine'];
			if ( ! isset( $machine['candidates'], $machine['deps'], $machine['max_causes'], $machine['state'] )
				|| ! is_array( $machine['candidates'] ) || ! is_array( $machine['deps'] ) || ! is_array( $machine['state'] )
				|| ! self::string_list( $machine['candidates'] ) || ! self::dependency_list( $machine['deps'] )
				|| ! is_numeric( $machine['max_causes'] ) || ! self::bisector_state_is_valid( $machine['state'] ) ) {
				return false;
			}
			foreach ( $manual['history'] as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['evidence'] ) || ! is_scalar( $entry['evidence'] ) ) {
					return false;
				}
			}
			return true;
		}

		/** @param mixed $candidates */
		private static function candidate_list( $candidates ): bool {
			if ( ! is_array( $candidates ) ) {
				return false;
			}
			foreach ( $candidates as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					return false;
				}
				foreach ( array( 'id', 'kind', 'file', 'name', 'version', 'network', 'requires' ) as $key ) {
					if ( ! array_key_exists( $key, $candidate ) ) {
						return false;
					}
				}
				if ( ! is_string( $candidate['id'] ) || ! is_string( $candidate['kind'] ) || ! is_string( $candidate['file'] )
					|| ! is_string( $candidate['name'] ) || ! is_string( $candidate['version'] ) || ! is_bool( $candidate['network'] )
					|| ! self::string_list( $candidate['requires'] ) ) {
					return false;
				}
			}
			return true;
		}

		/** @param mixed $deps */
		private static function dependency_list( $deps ): bool {
			if ( ! is_array( $deps ) ) {
				return false;
			}
			foreach ( $deps as $required ) {
				if ( ! self::string_list( $required ) ) {
					return false;
				}
			}
			return true;
		}

		/** @param array<string, mixed> $state */
		private static function bisector_state_is_valid( array $state ): bool {
			foreach ( array( 'phase', 'base', 'found', 'pool', 'lo', 'hi', 'min_i', 'causes', 'status', 'pending', 'steps', 'residual', 'known' ) as $key ) {
				if ( ! array_key_exists( $key, $state ) ) {
					return false;
				}
			}
			if ( ! is_string( $state['phase'] ) || ! self::string_list( $state['base'] ) || ! self::string_list( $state['found'] )
				|| ! self::string_list( $state['pool'] ) || ! is_array( $state['causes'] ) ) {
				return false;
			}
			foreach ( $state['causes'] as $cause ) {
				if ( ! self::string_list( $cause ) ) {
					return false;
				}
			}
			if ( ! is_numeric( $state['lo'] ) || ! is_numeric( $state['hi'] ) || ! is_numeric( $state['min_i'] )
				|| ! is_numeric( $state['steps'] ) || ! is_bool( $state['residual'] ) || ! is_array( $state['known'] ) ) {
				return false;
			}
			if ( null !== $state['status'] && ! is_string( $state['status'] ) ) {
				return false;
			}
			return null === $state['pending'] || self::string_list( $state['pending'] );
		}

		/**
		 * @param string $data
		 * @return string|false
		 */
		public static function b64url_decode( $data ) {
			if ( ! is_string( $data ) || '' === $data || preg_match( '/[^A-Za-z0-9_-]/', $data ) ) {
				return false;
			}
			return base64_decode( strtr( $data, '-_', '+/' ), true );
		}

		/**
		 * Checks a token string against the session; returns its claims or an error code.
		 *
		 * @param string               $token
		 * @param array<string, mixed> $state Holds 'key' as unpadded base64url.
		 * @param int                  $now
		 * @return array{ok: bool, reason: string, claims: array<string, mixed>}
		 */
		public static function verify_token( $token, array $state, $now ) {
			$fail  = function ( $reason ) {
				return array( 'ok' => false, 'reason' => $reason, 'claims' => array() );
			};
			$parts = explode( '.', (string) $token );
			if ( 3 !== count( $parts ) || 'v1' !== $parts[0] ) {
				return $fail( 'malformed' );
			}
			$key = self::b64url_decode( (string) $state['key'] );
			$sig = self::b64url_decode( $parts[2] );
			if ( false === $key || strlen( $key ) < 32 || false === $sig ) {
				return $fail( 'malformed' );
			}
			if ( ! hash_equals( hash_hmac( 'sha256', 'v1.' . $parts[1], $key, true ), $sig ) ) {
				return $fail( 'bad-signature' );
			}
			$json   = self::b64url_decode( $parts[1] );
			$claims = false === $json ? null : json_decode( $json, true );
			if ( ! is_array( $claims ) || ! isset( $claims['sid'], $claims['exp'], $claims['k'] ) ) {
				return $fail( 'malformed' );
			}
			if ( ! hash_equals( (string) $state['sid'], (string) $claims['sid'] ) ) {
				return $fail( 'other-session' );
			}
			if ( (int) $state['expires'] < $now ) {
				return $fail( 'session-expired' );
			}
			if ( (int) $claims['exp'] < $now ) {
				return $fail( 'token-expired' );
			}
			return array( 'ok' => true, 'reason' => '', 'claims' => $claims );
		}

		/**
		 * Decides what a request may skip. Pure function of its inputs (unit tested).
		 *
		 * @param array<string, mixed>|null $state
		 * @param array<string, mixed>      $server  $_SERVER.
		 * @param array<string, mixed>      $cookies $_COOKIE.
		 * @param int                       $now
		 * @return array{ok: bool, reason: string, step: string, skip: string[], theme: bool}|null Null: not a wp-bisect request.
		 */
		public static function authorize( $state, array $server, array $cookies, $now ) {
			$header = isset( $server[ self::HEADER ] ) && is_string( $server[ self::HEADER ] ) ? $server[ self::HEADER ] : '';
			$cookie = isset( $cookies[ self::COOKIE ] ) && is_string( $cookies[ self::COOKIE ] ) ? $cookies[ self::COOKIE ] : '';
			if ( '' === $header && '' === $cookie ) {
				return null;
			}
			$deny = function ( $reason ) {
				return array( 'ok' => false, 'reason' => $reason, 'step' => '', 'skip' => array(), 'theme' => false );
			};
			if ( null === $state ) {
				return $deny( 'no-session' );
			}
			$method = isset( $server['REQUEST_METHOD'] ) ? strtoupper( (string) $server['REQUEST_METHOD'] ) : '';
			if ( 'GET' !== $method && 'HEAD' !== $method ) {
				// Skips never apply to writes.
				return $deny( 'method' );
			}
			$host = isset( $server['HTTP_HOST'] ) ? strtolower( (string) $server['HTTP_HOST'] ) : '';
			$v    = self::verify_token( '' !== $header ? $header : $cookie, $state, $now );
			if ( ! $v['ok'] ) {
				return $deny( $v['reason'] );
			}
			$c = $v['claims'];
			if ( ! isset( $c['h'] ) || ! hash_equals( (string) $c['h'], $host ) ) {
				return $deny( 'host' );
			}
			if ( '' !== $header ) {
				// Automated run: one token per request, bound to the exact URI, short-lived.
				$uri = isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '';
				if ( 'req' !== $c['k'] || (int) $c['exp'] > $now + self::MAX_TOKEN_TTL ) {
					return $deny( 'kind' );
				}
				if ( ! isset( $c['m'], $c['u'] ) || $c['m'] !== $method || ! hash_equals( (string) $c['u'], $uri ) ) {
					return $deny( 'binding' );
				}
				$skip  = isset( $c['skip'] ) ? (array) $c['skip'] : array();
				$theme = ! empty( $c['theme'] );
				$step  = isset( $c['step'] ) ? (string) $c['step'] : '';
			} else {
				// Manual mode: the browser cookie proves opt-in; the skip set lives in the session file.
				// The cookie lives as long as this session id: `wp bisect reset` or expiry ends it.
				if ( 'man' !== $c['k'] || empty( $state['manual'] ) ) {
					return $deny( 'kind' );
				}
				$skip  = isset( $state['manual']['skip'] ) ? (array) $state['manual']['skip'] : array();
				$theme = ! empty( $state['manual']['theme'] );
				$step  = 'manual-' . ( isset( $state['manual']['step'] ) ? (string) $state['manual']['step'] : '0' );
			}
			// Defence in depth: only plugins the CLI listed as candidates can ever be skipped.
			$allowed = isset( $state['candidates'] ) ? (array) $state['candidates'] : array();
			$skip    = array_values( array_intersect( array_map( 'strval', $skip ), $allowed ) );
			$theme   = $theme && ! empty( $state['fallback_theme']['template'] );
			return array( 'ok' => true, 'reason' => '', 'step' => $step, 'skip' => $skip, 'theme' => $theme );
		}

		/** Entry point, called once when WordPress loads must-use plugins. */
		public static function boot(): void {
			if ( 'cli' === PHP_SAPI ) {
				return;
			}
			$link = self::link_parameter( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- the token is the authorisation.
			if ( null !== $link ) {
				self::exchange_link( $link );
				return;
			}
			if ( ! isset( $_SERVER[ self::HEADER ] ) && ! isset( $_COOKIE[ self::COOKIE ] ) ) {
				return; // Visitors: no file read, no hooks.
			}
			$state  = self::read_state( self::state_file() );
			$result = self::authorize( $state, $_SERVER, $_COOKIE, time() );
			if ( null === $result ) {
				return;
			}
			if ( ! $result['ok'] ) {
				if ( isset( $_SERVER[ self::HEADER ] ) && ! headers_sent() ) {
					// Tells the CLI why it was refused; reveals nothing a valid token would not.
					header( 'X-WP-Bisect: rejected:' . $result['reason'] );
				}
				return;
			}
			if ( null !== $state ) {
				self::apply( $result, $state );
			}
		}

		/**
		 * @param array{ok: bool, reason: string, step: string, skip: string[], theme: bool} $result
		 * @param array<string, mixed>                                                      $state
		 */
		private static function apply( array $result, array $state ): void {
			$skip = $result['skip'];

			self::no_cache_headers();
			header( 'X-WP-Bisect: ' . preg_replace( '/[^A-Za-z0-9_.:-]/', '', $result['step'] ) );
			header( 'X-WP-Bisect-Skipped: ' . count( $skip ) . ( $result['theme'] ? '+theme' : '' ) );
			if ( function_exists( 'header_register_callback' ) ) {
				// Plugins may send their own Cache-Control later; restate ours right before headers go out.
				header_register_callback( array( __CLASS__, 'no_cache_headers' ) );
			}
			add_filter( 'wp_headers', array( __CLASS__, 'filter_wp_headers' ), PHP_INT_MAX );
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // WP Super Cache, W3TC, WP Rocket, LiteSpeed Cache.
			}

			// Fatal errors: keep recovery mode out of it (no "technical issue" emails, no paused
			// extensions written to the database) and let our own shutdown handler report.
			if ( ! defined( 'WP_SANDBOX_SCRAPING' ) ) {
				define( 'WP_SANDBOX_SCRAPING', true );
			}
			add_filter( 'wp_fatal_error_handler_enabled', '__return_false', PHP_INT_MAX );
			register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );

			$drop_list = function ( $plugins ) use ( $skip ) {
				return is_array( $plugins ) ? array_values( array_diff( $plugins, $skip ) ) : $plugins;
			};
			$drop_keys = function ( $plugins ) use ( $skip ) {
				return is_array( $plugins ) ? array_diff_key( $plugins, array_flip( $skip ) ) : $plugins;
			};
			// Last priority so nothing re-adds a skipped plugin after us.
			add_filter( 'option_active_plugins', $drop_list, PHP_INT_MAX );
			add_filter( 'site_option_active_sitewide_plugins', $drop_keys, PHP_INT_MAX );

			// The filtered list must never be saved. update_option() compares against the
			// (filtered) old value and writes nothing when they are identical.
			$keep_old = function ( $value, $old ) {
				return $old;
			};
			foreach ( array( 'active_plugins', 'template', 'stylesheet' ) as $option ) {
				add_filter( "pre_update_option_{$option}", $keep_old, PHP_INT_MAX, 2 );
			}
			add_filter( 'pre_update_site_option_active_sitewide_plugins', $keep_old, PHP_INT_MAX, 2 );

			if ( $result['theme'] ) {
				$fallback = $state['fallback_theme'];
				add_filter( 'pre_option_template', function () use ( $fallback ) {
					return (string) $fallback['template'];
				}, PHP_INT_MAX );
				add_filter( 'pre_option_stylesheet', function () use ( $fallback ) {
					return (string) $fallback['stylesheet'];
				}, PHP_INT_MAX );
			}
		}

		/** Sends headers that keep page caches, proxies and CDNs from storing this response. */
		public static function no_cache_headers(): void {
			if ( headers_sent() ) {
				return;
			}
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'X-Accel-Expires: 0' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		/**
		 * @param array<string, string> $headers
		 * @return array<string, string>
		 */
		public static function filter_wp_headers( $headers ) {
			$headers                  = is_array( $headers ) ? $headers : array();
			$headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0, private';
			unset( $headers['Expires'], $headers['Last-Modified'] );
			return $headers;
		}

		/**
		 * Returns the manual-mode link token from a query array, or null when absent.
		 *
		 * @param array<string, mixed> $query
		 * @return string|null Empty string when the parameter has a malformed (non-string) value.
		 */
		public static function link_parameter( array $query ): ?string {
			if ( ! isset( $query[ self::LINK_PARAM ] ) ) {
				return null;
			}
			return is_string( $query[ self::LINK_PARAM ] ) ? $query[ self::LINK_PARAM ] : '';
		}

		/** Records a fatal error of a signed request in a header and an HTML comment. */
		public static function on_shutdown(): void {
			$e     = error_get_last();
			$fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
			if ( ! is_array( $e ) || ! ( $e['type'] & $fatal ) ) {
				return;
			}
			$info = self::describe_error( $e );
			$json = json_encode( $info, JSON_INVALID_UTF8_SUBSTITUTE );
			$enc  = rtrim( strtr( base64_encode( false === $json ? '' : $json ), '+/', '-_' ), '=' );
			if ( ! headers_sent() ) {
				http_response_code( 500 );
				header( 'X-WP-Bisect-Fatal: ' . $enc );
			}
			echo "\n<!-- wp-bisect-fatal:" . $enc . " -->\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- base64url only.
		}

		/**
		 * @param array{type: int, message: string, file: string, line: int} $e
		 * @return array{type: int, message: string, file: string, line: int, source: string}
		 */
		public static function describe_error( array $e ) {
			$root = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
			$rel  = function ( $path ) use ( $root ) {
				return '' !== $root ? str_replace( $root, '', (string) $path ) : (string) $path;
			};
			$first   = strtok( (string) $e['message'], "\n" );
			$line    = false === $first ? '' : rtrim( $first, "\r" );
			$message = $rel( $line );
			if ( preg_match( '/^.{0,300}/us', $message, $m ) ) {
				$message = $m[0];
			} else {
				$message = substr( $message, 0, 300 );
			}
			return array(
				'type'    => (int) $e['type'],
				'message' => $message,
				'file'    => $rel( $e['file'] ),
				'line'    => (int) $e['line'],
				'source'  => self::source_of( (string) $e['file'] ),
			);
		}

		/**
		 * Attributes a file path to a plugin, must-use plugin, theme or core.
		 *
		 * @param string $file
		 * @return string e.g. "plugin:woocommerce", "theme:twentytwentyfour", "core".
		 */
		public static function source_of( $file ) {
			$file  = str_replace( '\\', '/', $file );
			$roots = array();
			if ( defined( 'WP_PLUGIN_DIR' ) ) {
				$roots['plugin'] = WP_PLUGIN_DIR;
			}
			if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
				$roots['mu-plugin'] = WPMU_PLUGIN_DIR;
			}
			if ( function_exists( 'get_theme_root' ) ) {
				$roots['theme'] = get_theme_root();
			}
			foreach ( $roots as $kind => $dir ) {
				$dir = rtrim( str_replace( '\\', '/', (string) $dir ), '/' ) . '/';
				if ( 0 === strpos( $file, $dir ) ) {
					$rest = substr( $file, strlen( $dir ) );
					$slug = strtok( $rest, '/' );
					return $kind . ':' . preg_replace( '/\.php$/', '', (string) $slug );
				}
			}
			if ( defined( 'ABSPATH' ) && 0 === strpos( $file, str_replace( '\\', '/', ABSPATH ) ) ) {
				return 'core';
			}
			return 'other';
		}

		/**
		 * Checks a manual-mode link token: signature, kind, lifetime, host and URI (pure).
		 *
		 * @param string               $token
		 * @param array<string, mixed> $state
		 * @param string               $host Request host.
		 * @param string               $uri  Request URI with the link parameter removed.
		 * @param int                  $now
		 * @return array<string, mixed>|null The claims, or null when the link must be refused.
		 */
		public static function check_link( $token, array $state, $host, $uri, $now ) {
			$v = self::verify_token( $token, $state, $now );
			if ( null === $v || ! $v['ok'] || 'link' !== $v['claims']['k'] || empty( $state['manual'] )
				|| (int) $v['claims']['exp'] > $now + 900
				|| ! isset( $v['claims']['h'], $v['claims']['u'], $v['claims']['id'] )
				|| ! hash_equals( (string) $v['claims']['h'], strtolower( $host ) )
				|| ! hash_equals( (string) $v['claims']['u'], $uri )
				|| ! preg_match( '/^[a-f0-9]{16}$/', (string) $v['claims']['id'] ) ) {
				return null;
			}
			return $v['claims'];
		}

		/**
		 * Marks a link id as used. Exclusive create makes the claim atomic: a second exchange fails.
		 * The marker lives in the session directory, so `wp bisect reset` and expiry clean-up remove it.
		 *
		 * @param string $dir Session directory.
		 * @param string $id  Link id (16 hex characters, checked by check_link()).
		 */
		public static function claim_link( $dir, $id ): bool {
			$fh = @fopen( $dir . '/link-' . $id . '.used', 'x' ); // phpcs:ignore
			if ( false === $fh ) {
				return false;
			}
			fclose( $fh );
			return true;
		}

		/**
		 * Only allows a same-site path as the redirect target after exchanging a link.
		 *
		 * @param string $uri Request URI with the link parameter removed.
		 */
		public static function redirect_location( $uri ): string {
			$uri = (string) $uri;
			if ( '' === $uri || '/' !== $uri[0] || 0 === strpos( $uri, '//' ) || false !== strpos( $uri, '\\' ) || preg_match( '/[\x00-\x1f\x7f]/', $uri ) ) {
				return '/';
			}
			return $uri;
		}

		/**
		 * Manual mode: a single-use link (printed by `wp bisect start`) becomes an HttpOnly cookie.
		 *
		 * @param string $token
		 */
		private static function exchange_link( $token ): void {
			$state = self::read_state( self::state_file() );
			$host  = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : '';
			$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
			$uri   = rtrim( (string) preg_replace( '/([?&])' . self::LINK_PARAM . '=[^&]*(&|$)/', '$1', $uri ), '?&' );
			$link  = null === $state ? null : self::check_link( $token, $state, $host, $uri, time() );
			if ( null === $state || null === $link || ! self::claim_link( dirname( self::state_file() ), (string) $link['id'] ) ) {
				header( 'X-WP-Bisect: rejected:link' );
				return;
			}
			$claims = array(
				'k'   => 'man',
				'sid' => $state['sid'],
				'h'   => $host,
				'exp' => time() + 86400,
			);
			$key    = (string) self::b64url_decode( (string) $state['key'] );
			$body   = rtrim( strtr( base64_encode( (string) json_encode( $claims ) ), '+/', '-_' ), '=' );
			$sig    = rtrim( strtr( base64_encode( hash_hmac( 'sha256', 'v1.' . $body, (string) $key, true ) ), '+/', '-_' ), '=' );
			$secure = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
				|| ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] );
			// Session cookie: gone when the browser closes, and useless once the session ends.
			setcookie( self::COOKIE, "v1.$body.$sig", 0, '/', '', $secure, true );
			self::no_cache_headers();
			header( 'Location: ' . self::redirect_location( $uri ), true, 302 );
			exit;
		}
	}
}

if ( defined( 'ABSPATH' ) ) {
	WP_Bisect_Loader::boot();
}

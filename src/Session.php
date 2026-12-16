<?php
/**
 * The CLI side of a bisect session: the session file, the loader file, tokens.
 *
 * Files written (and nothing else):
 *   <mu-plugins>/000-wp-bisect-loader.php   copy of loader/wp-bisect-loader.php
 *   <mu-plugins>/wp-bisect/session.php      "<?php exit; ?>" + JSON (key, expiry, candidates)
 * The loader name sorts first so it loads before other must-use plugins and can
 * report their fatals too. WordPress does not load PHP files in mu-plugin subfolders.
 *
 * @package WPBisect
 */

namespace WPBisect;

final class Session {

	const LOADER_NAME = '000-wp-bisect-loader.php';
	const STATE_DIR   = 'wp-bisect';
	const PREFIX      = "<?php exit; ?>\n";
	const TOKEN_TTL   = 120;

	/** @var string */
	private $mu_dir;

	/** @var array<string, mixed>|null */
	public $state;

	/** @param string $mu_dir WPMU_PLUGIN_DIR. */
	public function __construct( $mu_dir ) {
		$this->mu_dir = rtrim( $mu_dir, '/\\' );
		$this->state  = self::read( $this->state_file() );
	}

	public function loader_file(): string {
		return $this->mu_dir . '/' . self::LOADER_NAME;
	}

	public function state_file(): string {
		return $this->mu_dir . '/' . self::STATE_DIR . '/session.php';
	}

	/** @return string Path of the loader this package ships. */
	public static function loader_source(): string {
		return dirname( __DIR__ ) . '/loader/wp-bisect-loader.php';
	}

	/**
	 * @param string $file
	 * @return array<string, mixed>|null
	 */
	public static function read( $file ): ?array {
		if ( ! is_file( $file ) ) {
			return null;
		}
		$raw = (string) file_get_contents( $file );
		if ( 0 !== strpos( $raw, self::PREFIX ) ) {
			return null;
		}
		$state = json_decode( substr( $raw, strlen( self::PREFIX ) ), true );
		return is_array( $state ) ? $state : null;
	}

	public function exists(): bool {
		return null !== $this->state || is_file( $this->loader_file() );
	}

	public function expired( ?int $now = null ): bool {
		$now = null === $now ? time() : $now;
		return null === $this->state || (int) $this->state['expires'] < $now;
	}

	/**
	 * Starts a session: new random key, writes the session file, installs the loader.
	 *
	 * @param string               $mode       run|manual
	 * @param string[]             $candidates Plugin files (relative to WP_PLUGIN_DIR) that may be skipped.
	 * @param array<string,string>|null $fallback_theme template/stylesheet used when the theme is skipped.
	 * @param int                  $ttl        Seconds until the session (and every token) stops working.
	 * @param string               $secrets_reference File whose mode/group the session file copies (wp-config.php).
	 */
	public function create( $mode, array $candidates, $fallback_theme, $ttl, $secrets_reference = '' ): void {
		if ( ! is_dir( $this->mu_dir ) ) {
			if ( ! @mkdir( $this->mu_dir, 0755, true ) ) { // phpcs:ignore
				throw new \RuntimeException( "Cannot create {$this->mu_dir}. wp-bisect needs to write a temporary must-use plugin there." );
			}
			$created_mu_dir = true;
		}
		$this->state = array(
			'v'              => 1,
			'tool'           => 'wp-bisect',
			'sid'            => bin2hex( random_bytes( 8 ) ),
			'key'            => self::b64url( random_bytes( 32 ) ),
			'mode'           => $mode,
			'created'        => time(),
			'expires'        => time() + (int) $ttl,
			'ttl'            => (int) $ttl,
			'pid'            => getmypid(),
			'candidates'     => array_values( $candidates ),
			'fallback_theme' => $fallback_theme,
			'created_mu_dir' => ! empty( $created_mu_dir ),
			'perm_ref'       => $secrets_reference,
		);
		$this->save();
		$this->install_loader();
	}

	/** Pushes the expiry forward; called before every step. */
	public function touch(): void {
		if ( null !== $this->state ) {
			$this->state['expires'] = time() + (int) $this->state['ttl'];
			$this->save();
		}
	}

	/** Atomic write: the loader never reads a half-written file. */
	public function save(): void {
		$dir = dirname( $this->state_file() );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755 ) ) { // phpcs:ignore
			throw new \RuntimeException( "Cannot create $dir." );
		}
		$tmp = $dir . '/.session-' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( false === file_put_contents( $tmp, self::PREFIX . json_encode( $this->state, JSON_UNESCAPED_SLASHES ) ) ) {
			throw new \RuntimeException( "Cannot write $tmp." );
		}
		$this->copy_permissions( $tmp );
		if ( ! rename( $tmp, $this->state_file() ) ) {
			@unlink( $tmp ); // phpcs:ignore
			throw new \RuntimeException( 'Cannot write ' . $this->state_file() . '.' );
		}
	}

	/**
	 * The session file holds a signing key, so it gets the same read permissions
	 * and group as wp-config.php, which already holds this site's secrets.
	 *
	 * @param string $file
	 */
	private function copy_permissions( $file ): void {
		$ref = isset( $this->state['perm_ref'] ) ? (string) $this->state['perm_ref'] : '';
		if ( '' === $ref || ! is_file( $ref ) ) {
			@chmod( $file, 0640 ); // phpcs:ignore
			return;
		}
		@chmod( $file, fileperms( $ref ) & 0666 ); // phpcs:ignore
		$group = filegroup( $ref );
		if ( false !== $group && function_exists( 'chgrp' ) && filegroup( $file ) !== $group ) {
			@chgrp( $file, $group ); // phpcs:ignore -- allowed only if we are in that group.
		}
	}

	private function install_loader(): void {
		$target = $this->loader_file();
		if ( is_file( $target ) && ! self::is_our_loader( $target ) ) {
			throw new \RuntimeException( "$target exists and was not written by wp-bisect; refusing to overwrite it." );
		}
		$tmp = $target . '.tmp';
		if ( ! copy( self::loader_source(), $tmp ) || ! rename( $tmp, $target ) ) {
			@unlink( $tmp ); // phpcs:ignore
			throw new \RuntimeException( "Cannot write $target." );
		}
		@chmod( $target, 0644 ); // phpcs:ignore
	}

	/** @param string $file */
	public static function is_our_loader( $file ): bool {
		$head = (string) @file_get_contents( $file, false, null, 0, 400 ); // phpcs:ignore
		return false !== strpos( $head, 'Plugin Name: wp-bisect loader' );
	}

	/**
	 * Removes the loader and the session folder. Safe to call repeatedly.
	 *
	 * @return string[] Paths removed.
	 */
	public function destroy(): array {
		$removed = array();
		$loader  = $this->loader_file();
		if ( is_file( $loader ) && self::is_our_loader( $loader ) && @unlink( $loader ) ) { // phpcs:ignore
			$removed[] = $loader;
		}
		$dir = dirname( $this->state_file() );
		if ( is_dir( $dir ) ) {
			foreach ( (array) scandir( $dir ) as $f ) {
				$f = $dir . '/' . $f;
				if ( is_file( $f ) && @unlink( $f ) ) { // phpcs:ignore
					$removed[] = $f;
				}
			}
			if ( @rmdir( $dir ) ) { // phpcs:ignore
				$removed[] = $dir;
			}
		}
		if ( ! empty( $this->state['created_mu_dir'] ) && is_dir( $this->mu_dir ) && 2 === count( (array) scandir( $this->mu_dir ) ) ) {
			@rmdir( $this->mu_dir ); // phpcs:ignore
		}
		$this->state = null;
		return $removed;
	}

	/** @return string[] Paths that still exist and belong to wp-bisect. */
	public function leftovers(): array {
		$out = array();
		if ( is_file( $this->loader_file() ) && self::is_our_loader( $this->loader_file() ) ) {
			$out[] = $this->loader_file();
		}
		if ( is_dir( dirname( $this->state_file() ) ) ) {
			$out[] = dirname( $this->state_file() );
		}
		return $out;
	}

	/**
	 * Signs claims with the session key.
	 *
	 * @param array<string, mixed> $claims
	 * @return string v1.<payload>.<signature>
	 */
	public function sign( array $claims ): string {
		if ( null === $this->state ) {
			throw new \LogicException( 'No session.' );
		}
		$claims['sid'] = $this->state['sid'];
		$body          = self::b64url( (string) json_encode( $claims, JSON_UNESCAPED_SLASHES ) );
		$key           = (string) base64_decode( strtr( (string) $this->state['key'], '-_', '+/' ) );
		return 'v1.' . $body . '.' . self::b64url( hash_hmac( 'sha256', 'v1.' . $body, $key, true ) );
	}

	/**
	 * Token for one automated request.
	 *
	 * @param string   $method GET or HEAD.
	 * @param string   $host   Host header, lower case, with port if non-default.
	 * @param string   $uri    Request URI (path + query) exactly as sent.
	 * @param string[] $skip   Plugin files to skip.
	 * @param bool     $theme  Swap the theme for the fallback.
	 * @param string   $step   Echoed back in the X-WP-Bisect response header.
	 */
	public function request_token( $method, $host, $uri, array $skip, $theme, $step ): string {
		return $this->sign( array(
			'k'     => 'req',
			'exp'   => time() + self::TOKEN_TTL,
			'm'     => $method,
			'h'     => strtolower( $host ),
			'u'     => $uri,
			'skip'  => array_values( $skip ),
			'theme' => (bool) $theme,
			'step'  => $step,
			'n'     => bin2hex( random_bytes( 6 ) ),
		) );
	}

	/**
	 * Single-use manual-mode link token (10 minutes), bound to host and URI; the loader swaps it
	 * for a cookie once and records its id so it cannot be exchanged again.
	 */
	public function link_token( string $host, string $uri ): string {
		return $this->sign( array(
			'k'   => 'link',
			'exp' => time() + 600,
			'h'   => strtolower( $host ),
			'u'   => $uri,
			'id'  => bin2hex( random_bytes( 8 ) ),
		) );
	}

	/** @param string $bytes */
	public static function b64url( $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}

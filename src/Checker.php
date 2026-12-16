<?php
/**
 * Runs the user's check against one skip set and says whether the problem reproduced.
 *
 * HTTP mode: signed GET requests through the loader (status, body, PHP fatal, TTFB).
 * CLI mode: `wp <command> --skip-plugins=<list>`, no loader involved.
 *
 * @package WPBisect
 */

namespace WPBisect;

final class Checker {

	/** @var array<string, mixed> */
	private $o;

	/** @var Session|null */
	private $session;

	/** @var callable|null Test seam: fn(string $url, string[] $headers): array */
	public $transport = null;

	/** @var callable|null Test seam: fn(string $command): object{stdout, stderr, return_code} */
	public $launcher = null;

	/** @var int */
	public $requests = 0;

	/**
	 * @param array<string, mixed> $options url, status, contains[], not_contains[], fatal, max_ttfb, samples,
	 *                                      timeout, insecure, connect_to, cache_buster, cli.
	 */
	public function __construct( array $options, ?Session $session = null ) {
		$this->o       = $options + array(
			'url'          => '',
			'status'       => null,
			'contains'     => array(),
			'not_contains' => array(),
			'fatal'        => true,
			'max_ttfb'     => null,
			'samples'      => 5,
			'timeout'      => 30,
			'insecure'     => false,
			'connect_to'   => '',
			'cache_buster' => true,
			'cli'          => '',
		);
		$this->session = $session;
	}

	public function is_cli(): bool {
		return '' !== (string) $this->o['cli'];
	}

	/** @return string[] Human-readable list of what "healthy" means for this run. */
	public function describe(): array {
		if ( $this->is_cli() ) {
			$out = array( 'wp ' . $this->o['cli'] . ' exits 0' );
		} else {
			$out = array( null === $this->o['status'] ? 'HTTP status below 500' : 'HTTP status ' . $this->o['status'] );
			if ( $this->o['fatal'] ) {
				$out[] = 'no PHP fatal error';
			}
		}
		foreach ( (array) $this->o['contains'] as $t ) {
			$out[] = 'output contains "' . $t . '"';
		}
		foreach ( (array) $this->o['not_contains'] as $t ) {
			$out[] = 'output does not contain "' . $t . '"';
		}
		if ( null !== $this->o['max_ttfb'] && ! $this->is_cli() ) {
			$out[] = sprintf( 'median TTFB of %d samples at most %d ms', $this->o['samples'], $this->o['max_ttfb'] );
		}
		return $out;
	}

	/**
	 * One attempt: true when the problem reproduced.
	 *
	 * @param array{plugins: string[], slugs: string[], theme: bool} $skip
	 * @param string                                                 $step Step label echoed by the loader.
	 * @return array{failed: bool, evidence: string, ttfb_ms: float|null, fatal: array<string, mixed>|null, status: int|null}
	 */
	public function attempt( array $skip, string $step ): array {
		return $this->is_cli() ? $this->attempt_cli( $skip ) : $this->attempt_http( $skip, $step );
	}

	/**
	 * @param array{plugins: string[], slugs: string[], theme: bool} $skip
	 * @return array{failed: bool, evidence: string, ttfb_ms: float|null, fatal: array<string, mixed>|null, status: int|null}
	 */
	private function attempt_http( array $skip, string $step ): array {
		$ttfb    = null !== $this->o['max_ttfb'];
		$n       = $ttfb ? 1 + max( 1, (int) $this->o['samples'] ) : 1; // First request warms caches and is discarded.
		$samples = array();
		$last    = null;
		for ( $i = 0; $i < $n; $i++ ) {
			$r    = $this->fetch( $skip, $step . ( $n > 1 ? ".$i" : '' ) );
			$last = $r;
			$fail = $this->judge_response( $r );
			if ( null !== $fail ) {
				return array( 'failed' => true, 'evidence' => $fail, 'ttfb_ms' => $r['ttfb_ms'], 'fatal' => $r['fatal'], 'status' => $r['status'] );
			}
			if ( $i > 0 || 1 === $n ) {
				$samples[] = $r['ttfb_ms'];
			}
		}
		$median = self::median( $samples );
		$status = null === $last ? null : $last['status'];
		if ( $ttfb && $median > (float) $this->o['max_ttfb'] ) {
			return array(
				'failed'   => true,
				'evidence' => sprintf( 'median TTFB %s ms > %d ms (%d samples: %s)', self::format_ms( $median ), (int) $this->o['max_ttfb'], count( $samples ), implode( ', ', array_map( function ( $t ) {
					return self::format_ms( $t );
				}, $samples ) ) ),
				'ttfb_ms'  => $median,
				'fatal'    => null,
				'status'   => $status,
			);
		}
		$evidence = 'HTTP ' . $status . ( $ttfb ? sprintf( ', median TTFB %s ms', self::format_ms( $median ) ) : '' );
		return array( 'failed' => false, 'evidence' => $evidence, 'ttfb_ms' => $median, 'fatal' => null, 'status' => $status );
	}

	/**
	 * @param array<string, mixed> $r
	 * @return string|null Why this response counts as "problem reproduced", or null.
	 */
	public function judge_response( array $r ): ?string {
		$why = array();
		$exp = $this->o['status'];
		if ( ! empty( $r['not_loader'] ) ) {
			$why[] = 'HTTP ' . $r['status'] . ( null === $exp ? '' : " (expected $exp)" ) . ' without the X-WP-Bisect header';
		} elseif ( null === $exp ? $r['status'] >= 500 : (int) $r['status'] !== (int) $exp ) {
			$why[] = 'HTTP ' . $r['status'] . ( null === $exp ? '' : " (expected $exp)" );
		}
		if ( $this->o['fatal'] && null !== $r['fatal'] ) {
			$f     = $r['fatal'];
			$why[] = sprintf( 'PHP fatal in %s at %s:%d: %s', $f['source'], $f['file'], $f['line'], $f['message'] );
		}
		foreach ( (array) $this->o['contains'] as $t ) {
			if ( false === strpos( $r['body'], (string) $t ) ) {
				$why[] = 'body lacks "' . $t . '"';
			}
		}
		foreach ( (array) $this->o['not_contains'] as $t ) {
			if ( false !== strpos( $r['body'], (string) $t ) ) {
				$why[] = 'body contains "' . $t . '"';
			}
		}
		return $why ? implode( '; ', $why ) : null;
	}

	/**
	 * One signed request. Throws when the response did not pass through the loader,
	 * because then the result says nothing about the skip set.
	 *
	 * @param array{plugins: string[], slugs: string[], theme: bool} $skip
	 * @return array{status: int, headers: array<string, string>, body: string, ttfb_ms: float, fatal: array<string, mixed>|null, not_loader?: bool}
	 */
	public function fetch( array $skip, string $step ): array {
		if ( null === $this->session ) {
			throw new \LogicException( 'HTTP checks need a session.' );
		}
		$url = (string) $this->o['url'];
		if ( $this->o['cache_buster'] ) {
			$fragment = '';
			$hash     = strpos( $url, '#' );
			if ( false !== $hash ) {
				$fragment = substr( $url, $hash );
				$url      = substr( $url, 0, $hash );
			}
			// A unique query string keeps full-page caches from answering instead of WordPress.
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'wp-bisect=' . bin2hex( random_bytes( 4 ) ) . $fragment;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'], $parts['scheme'] ) ) {
			throw new \RuntimeException( "Not an absolute URL: $url" );
		}
		// curl leaves a default port out of the Host header, so the token must too.
		$host = Session::host_for_url( $url );
		if ( null === $host ) {
			throw new \RuntimeException( "Not an absolute URL: $url" );
		}
		$uri   = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$token = $this->session->request_token( 'GET', $host, $uri, $skip['plugins'], $skip['theme'], $step );
		$this->requests++;

		$transport = $this->transport ? $this->transport : array( $this, 'curl' );
		$r         = call_user_func( $transport, $url, array( 'X-WP-Bisect: ' . $token, 'Cache-Control: no-cache', 'Pragma: no-cache' ) );

		$echo = isset( $r['headers']['x-wp-bisect'] ) ? $r['headers']['x-wp-bisect'] : '';
		if ( 0 === strpos( $echo, 'rejected:' ) ) {
			throw new \RuntimeException( "The loader refused the signed request ($echo). " . self::rejection_hint( substr( $echo, 9 ) ) );
		}
		$r['fatal'] = self::extract_fatal( $r['headers'], $r['body'] );
		if ( $echo !== $step ) {
			if ( $r['status'] >= 500 ) {
				// Not answered by our loader, but a 5xx: PHP died before WordPress ran
				// mu-plugins (segfault, OOM kill) or the proxy timed out. That is a failure.
				$r['fatal']      = null;
				$r['not_loader'] = true;
				return $r;
			}
			throw new \RuntimeException( sprintf(
				'HTTP %d for %s came back without the X-WP-Bisect header, so it was not generated with the requested plugin set. A page cache, CDN or proxy probably answered, or the request reached another server. Exclude this URL from caching, or use --connect-to=<ip:port> to reach the origin directly.',
				$r['status'],
				$url
			) );
		}
		return $r;
	}

	/**
	 * @param string $reason
	 */
	private static function rejection_hint( $reason ): string {
		$hints = array(
			'no-session'      => 'The web server cannot read the session file. If PHP runs as a different user than this command, check the permissions of wp-content/mu-plugins/wp-bisect/.',
			'host'            => 'The Host header did not match. Pass the URL with the exact host the site answers on.',
			'binding'         => 'The request URI was changed on the way (a proxy rewrote it?).',
			'token-expired'   => 'The token expired: the web server clock differs from this machine, or the request took over two minutes.',
			'session-expired' => 'The session expired.',
			'bad-signature'   => 'The session file changed under this run (another wp bisect command?).',
		);
		return isset( $hints[ $reason ] ) ? $hints[ $reason ] : '';
	}

	/**
	 * @param array<string, string> $headers
	 * @param string                $body
	 * @return array<string, mixed>|null
	 */
	public static function extract_fatal( array $headers, $body ): ?array {
		$enc = isset( $headers['x-wp-bisect-fatal'] ) ? $headers['x-wp-bisect-fatal'] : '';
		if ( '' === $enc && preg_match( '/<!-- wp-bisect-fatal:([A-Za-z0-9_-]+) -->/', $body, $m ) ) {
			$enc = $m[1];
		}
		if ( '' === $enc ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $enc, '-_', '+/' ) ), true );
		return is_array( $data ) && isset( $data['message'], $data['file'], $data['line'], $data['source'] ) ? $data : null;
	}

	/**
	 * @param string   $url
	 * @param string[] $headers
	 * @return array{status: int, headers: array<string, string>, body: string, ttfb_ms: float}
	 */
	public function curl( $url, array $headers ): array {
		if ( ! function_exists( 'curl_init' ) ) {
			throw new \RuntimeException( 'HTTP checks need the PHP curl extension in the CLI. Use --cli=<command> instead, or enable ext-curl.' );
		}
		$resp = array();
		$ch   = curl_init( $url );
		$opts = array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_HTTPHEADER     => array_merge( $headers, array( 'User-Agent: wp-bisect/' . \WP_Bisect_Loader::VERSION ) ),
			CURLOPT_TIMEOUT        => (int) $this->o['timeout'],
			CURLOPT_CONNECTTIMEOUT => min( 10, (int) $this->o['timeout'] ),
			CURLOPT_ENCODING       => '',
			CURLOPT_HEADERFUNCTION => function ( $ch, $line ) use ( &$resp ) {
				$p = explode( ':', $line, 2 );
				if ( 2 === count( $p ) ) {
					$resp[ strtolower( trim( $p[0] ) ) ] = trim( $p[1] );
				}
				return strlen( $line );
			},
		);
		if ( $this->o['insecure'] ) {
			$opts[ CURLOPT_SSL_VERIFYPEER ] = false;
			$opts[ CURLOPT_SSL_VERIFYHOST ] = 0;
		}
		if ( '' !== (string) $this->o['connect_to'] ) {
			$p                          = parse_url( $url );
			$host                       = is_array( $p ) && isset( $p['host'] ) ? $p['host'] : '';
			$port                       = self::port_for_url( $url );
			$opts[ CURLOPT_CONNECT_TO ] = array( $host . ':' . $port . ':' . $this->o['connect_to'] );
		}
		curl_setopt_array( $ch, $opts );
		$body = curl_exec( $ch );
		if ( false === $body ) {
			$err = curl_error( $ch );
			throw new TransportError( "Request to $url failed: $err" );
		}
		$info = curl_getinfo( $ch );
		return array(
			'status'  => (int) $info['http_code'],
			'headers' => $resp,
			'body'    => (string) $body,
			// Server think time: first byte minus connection/TLS setup.
			'ttfb_ms' => max( 0.0, ( (float) $info['starttransfer_time'] - (float) $info['pretransfer_time'] ) * 1000 ),
		);
	}

	/**
	 * @param array{plugins: string[], slugs: string[], theme: bool} $skip
	 * @return array{failed: bool, evidence: string, ttfb_ms: float|null, fatal: array<string, mixed>|null, status: int|null}
	 */
	private function attempt_cli( array $skip ): array {
		// Always pass both flags: an empty value also overrides a global --skip-plugins
		// the user gave to this command, which WP-CLI would otherwise pass on.
		$cmd = $this->o['cli']
			. ' --skip-plugins=' . implode( ',', $skip['slugs'] )
			. ( $skip['theme'] ? ' --skip-themes' : ' --skip-themes=' );
		$this->requests++;
		$launch = $this->launcher ? $this->launcher : function ( $c ) {
			return \WP_CLI::runcommand( $c, array( 'launch' => true, 'exit_error' => false, 'return' => 'all' ) );
		};
		$r      = call_user_func( $launch, $cmd );
		$out    = (string) $r->stdout . "\n" . (string) $r->stderr;
		$why    = array();
		if ( 0 !== (int) $r->return_code ) {
			$first = trim( (string) strtok( trim( (string) $r->stderr ) . "\n", "\n" ) );
			$why[] = 'exit ' . $r->return_code . ( '' !== $first ? ': ' . self::clip( $first, 200 ) : '' );
		}
		foreach ( (array) $this->o['contains'] as $t ) {
			if ( false === strpos( $out, (string) $t ) ) {
				$why[] = 'output lacks "' . $t . '"';
			}
		}
		foreach ( (array) $this->o['not_contains'] as $t ) {
			if ( false !== strpos( $out, (string) $t ) ) {
				$why[] = 'output contains "' . $t . '"';
			}
		}
		return array(
			'failed'   => (bool) $why,
			'evidence' => $why ? implode( '; ', $why ) : 'exit 0',
			'ttfb_ms'  => null,
			'fatal'    => null,
			'status'   => null,
		);
	}

	/**
	 * @param float[] $xs
	 */
	public static function median( array $xs ): float {
		if ( ! $xs ) {
			return 0.0;
		}
		sort( $xs );
		$n = count( $xs );
		return 1 === $n % 2 ? (float) $xs[ intdiv( $n, 2 ) ] : ( $xs[ $n / 2 - 1 ] + $xs[ $n / 2 ] ) / 2;
	}

	/** @param float|int $ms */
	private static function format_ms( $ms ): string {
		return rtrim( rtrim( sprintf( '%.6F', (float) $ms ), '0' ), '.' );
	}

	/** @param string $url */
	private static function port_for_url( $url ): int {
		$parts = parse_url( (string) $url );
		if ( ! is_array( $parts ) ) {
			return 80;
		}
		if ( isset( $parts['port'] ) ) {
			return (int) $parts['port'];
		}
		return isset( $parts['scheme'] ) && 'https' === strtolower( (string) $parts['scheme'] ) ? 443 : 80;
	}

	/** @param string $s */
	private static function clip( $s, int $max = 200 ): string {
		$s = (string) $s;
		if ( preg_match( '/^.{0,' . $max . '}/us', $s, $m ) ) {
			return $m[0];
		}
		return strlen( $s ) > $max ? substr( $s, 0, $max ) : $s;
	}
}

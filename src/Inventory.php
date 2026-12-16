<?php
/**
 * Works out what can be skipped: active plugins (per site and network), their
 * dependencies, and optionally the theme. The pure part (build) is unit tested;
 * collect() reads WordPress.
 *
 * @package WPBisect
 */

namespace WPBisect;

final class Inventory {

	/** @var array<string, array<string, mixed>> Candidate id => record, in load order. */
	public $candidates = array();

	/** @var array<string, string[]> Candidate id => candidate ids it requires. */
	public $deps = array();

	/** @var string[] Plugin ids that stay active (--keep, or outside --only). */
	public $kept = array();

	/** @var string[] */
	public $warnings = array();

	/** @var array{template: string, stylesheet: string}|null */
	public $fallback_theme = null;

	/**
	 * @param string $file Plugin file relative to the plugins folder.
	 * @return string The slug WordPress uses for "Requires Plugins" and --skip-plugins.
	 */
	public static function slug( $file ): string {
		return false === strpos( $file, '/' ) ? (string) preg_replace( '/\.php$/', '', $file ) : (string) strtok( $file, '/' );
	}

	/**
	 * @param string[]                            $site_files    active_plugins (raw, unfiltered).
	 * @param string[]                            $network_files Keys of active_sitewide_plugins.
	 * @param array<string, array<string,string>> $headers       File => Name, Version, RequiresPlugins, WC, Woo.
	 * @param string[]                            $keep          Slugs or files never skipped.
	 * @param string[]                            $only          If set, only these are candidates.
	 */
	public static function build( array $site_files, array $network_files, array $headers, array $keep = array(), array $only = array() ): self {
		$inv   = new self();
		$files = array();
		foreach ( $network_files as $f ) {
			$files[ $f ] = true;
		}
		foreach ( $site_files as $f ) {
			$files[ $f ] = isset( $files[ $f ] ) ? $files[ $f ] : false;
		}
		$match = function ( array $list, $file ) {
			return in_array( $file, $list, true ) || in_array( self::slug( $file ), $list, true );
		};
		$by_slug = array();
		foreach ( $files as $file => $network ) {
			$file = (string) $file;
			if ( ! isset( $headers[ $file ] ) ) {
				$inv->warnings[] = "$file is listed as active but its file is missing; WordPress does not load it either.";
				continue;
			}
			$h  = $headers[ $file ];
			$id = self::slug( $file );
			if ( isset( $by_slug[ $id ] ) ) {
				$inv->warnings[] = "Two active plugins share the slug $id; keeping $file active.";
				$inv->kept[]     = $id;
				continue;
			}
			$by_slug[ $id ] = $file;
			$requires       = self::requirements( $h );
			if ( 'woocommerce' === $id ) {
				$requires = array_values( array_diff( $requires, array( 'woocommerce' ) ) );
			}
			$record = array(
				'id'       => $id,
				'kind'     => 'plugin',
				'file'     => $file,
				'name'     => isset( $h['Name'] ) && '' !== $h['Name'] ? $h['Name'] : $id,
				'version'  => isset( $h['Version'] ) ? $h['Version'] : '',
				'network'  => $network,
				'requires' => $requires,
			);
			if ( $match( $keep, $file ) || ( $only && ! $match( $only, $file ) ) ) {
				$inv->kept[] = $id;
				continue;
			}
			$inv->candidates[ $id ] = $record;
		}
		foreach ( $inv->candidates as $id => $c ) {
			$inv->deps[ $id ] = array_values( array_filter( $c['requires'], function ( $r ) use ( $inv ) {
				return isset( $inv->candidates[ $r ] );
			} ) );
			foreach ( $c['requires'] as $r ) {
				if ( ! isset( $by_slug[ $r ] ) ) {
					$inv->warnings[] = "$id requires $r, which is not active.";
				}
			}
		}
		foreach ( array_merge( $keep, $only ) as $want ) {
			if ( ! isset( $by_slug[ $want ] ) && ! in_array( $want, array_values( $by_slug ), true ) ) {
				$inv->warnings[] = "--keep/--only: no active plugin matches \"$want\".";
			}
		}
		return $inv;
	}

	/**
	 * Slugs a plugin needs: the WordPress 6.5+ "Requires Plugins" header, plus
	 * WooCommerce for extensions that only declare "WC requires at least" or "Woo".
	 *
	 * @param array<string, string> $h
	 * @return string[]
	 */
	public static function requirements( array $h ): array {
		$out = array();
		foreach ( explode( ',', isset( $h['RequiresPlugins'] ) ? (string) $h['RequiresPlugins'] : '' ) as $slug ) {
			$slug = strtolower( trim( $slug ) );
			if ( preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug ) ) {
				$out[] = $slug;
			}
		}
		if ( ( ! empty( $h['WC'] ) || ! empty( $h['Woo'] ) ) && ! in_array( 'woocommerce', $out, true ) ) {
			$out[] = 'woocommerce';
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Adds the active theme as a candidate; skipping it swaps in $fallback for the request.
	 *
	 * @param string                                  $template   Parent theme folder.
	 * @param string                                  $stylesheet Active (child) theme folder.
	 * @param string                                  $label
	 * @param array{template: string, stylesheet: string} $fallback
	 */
	public function add_theme( $template, $stylesheet, $label, array $fallback ): void {
		$id                      = 'theme:' . $stylesheet;
		$this->candidates        = array(
			$id => array(
				'id'       => $id,
				'kind'     => 'theme',
				'file'     => $stylesheet,
				'name'     => $label . ( $template !== $stylesheet ? " (child of $template)" : '' ),
				'version'  => '',
				'network'  => false,
				'requires' => array(),
			),
		) + $this->candidates;
		$this->deps[ $id ]       = array();
		$this->fallback_theme    = $fallback;
	}

	/** @return string[] Candidate ids. */
	public function ids(): array {
		return array_keys( $this->candidates );
	}

	/**
	 * Plugin files to skip for a given active set (the theme is handled separately).
	 *
	 * @param string[] $active Candidate ids kept active.
	 * @return array{plugins: string[], slugs: string[], theme: bool}
	 */
	public function skip_for( array $active ): array {
		$plugins = array();
		$slugs   = array();
		$theme   = false;
		foreach ( $this->candidates as $id => $c ) {
			if ( in_array( $id, $active, true ) ) {
				continue;
			}
			if ( 'theme' === $c['kind'] ) {
				$theme = true;
				continue;
			}
			$plugins[] = $c['file'];
			$slugs[]   = $id;
		}
		return array( 'plugins' => $plugins, 'slugs' => $slugs, 'theme' => $theme );
	}

	/**
	 * Reads WordPress. Values come from the raw autoloaded options (what WordPress
	 * itself loads), not get_option(), so `wp --skip-plugins bisect ...` still sees
	 * every active plugin.
	 *
	 * @param string[] $keep
	 * @param string[] $only
	 * @param bool     $theme
	 */
	public static function collect( array $keep, array $only, $theme ): self {
		global $wpdb;
		$warnings = array();

		$all = wp_load_alloptions();
		$raw = isset( $all['active_plugins'] ) ? $all['active_plugins'] : $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins' ) );
		$db  = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins' ) );
		if ( null !== $db && maybe_unserialize( $db ) != maybe_unserialize( $raw ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- order-insensitive compare is intended.
			$warnings[] = 'The object cache and the database disagree about active_plugins. Requests use the cached value; this run uses it too.';
		}
		$site = array_values( (array) maybe_unserialize( $raw ) );

		$network = array();
		if ( is_multisite() ) {
			$val     = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", 'active_sitewide_plugins', get_current_network_id() ) );
			$network = array_keys( (array) maybe_unserialize( (string) $val ) );
		}

		$headers = array();
		foreach ( array_unique( array_merge( $site, $network ) ) as $file ) {
			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( 0 !== validate_file( $file ) || ! is_file( $path ) ) {
				continue;
			}
			$headers[ $file ] = get_file_data( $path, array(
				'Name'            => 'Plugin Name',
				'Version'         => 'Version',
				'RequiresPlugins' => 'Requires Plugins',
				'WC'              => 'WC requires at least',
				'Woo'             => 'Woo',
			) );
		}

		$inv           = self::build( $site, $network, $headers, $keep, $only );
		$inv->warnings = array_merge( $warnings, $inv->warnings );

		if ( $theme ) {
			$template   = (string) ( isset( $all['template'] ) ? $all['template'] : get_option( 'template' ) );
			$stylesheet = (string) ( isset( $all['stylesheet'] ) ? $all['stylesheet'] : get_option( 'stylesheet' ) );
			$fallback   = self::fallback_theme( $template, $stylesheet );
			if ( null === $fallback ) {
				throw new \RuntimeException( '--theme needs another theme to fall back to. Install a default theme (it does not need to be active), e.g. `wp theme install twentytwentyfive`.' );
			}
			$t = wp_get_theme( $stylesheet );
			$inv->add_theme( $template, $stylesheet, $t->exists() ? (string) $t->get( 'Name' ) : $stylesheet, $fallback );
		}
		return $inv;
	}

	/**
	 * WP_DEFAULT_THEME if installed, else the newest installed Twenty Twenty* theme, never the active one.
	 *
	 * @return array{template: string, stylesheet: string}|null
	 */
	private static function fallback_theme( string $template, string $stylesheet ): ?array {
		$names = array();
		foreach ( wp_get_themes( array( 'errors' => false ) ) as $slug => $t ) {
			if ( $slug !== $template && $slug !== $stylesheet && $t->get_template() === $slug ) {
				$names[] = (string) $slug;
			}
		}
		if ( defined( 'WP_DEFAULT_THEME' ) && in_array( WP_DEFAULT_THEME, $names, true ) ) {
			return array( 'template' => WP_DEFAULT_THEME, 'stylesheet' => WP_DEFAULT_THEME );
		}
		// Newest default theme first; alphabetical order would be wrong (twentytwentythree > twentytwentyfive).
		$years = array( 'six', 'five', 'four', 'three', 'two', 'one', '' );
		foreach ( $years as $y ) {
			$slug = 'twentytwenty' . $y;
			if ( in_array( $slug, $names, true ) ) {
				return array( 'template' => $slug, 'stylesheet' => $slug );
			}
		}
		return null;
	}
}

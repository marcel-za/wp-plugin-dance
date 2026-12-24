<?php
/**
 * Plugin Name: WP-CLI Plugin Dance (Advanced)
 * Description: Isolates fatal errors and plugin conflicts using isolated PHP CLI boot checks and/or HTTP loopback verification.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

// Behave like --skip-plugins for this command only, so a broken plugin can't crash it.
// This works because mu-plugins load before regular plugins.
if ( array( 'plugin-dance' ) === array_slice( WP_CLI::get_runner()->arguments, 0, 1 ) ) {
	$plugin_dance_skip = static function () {
		return array();
	};
	add_filter( 'pre_option_active_plugins', $plugin_dance_skip );
	add_action(
		'plugins_loaded',
		static function () use ( $plugin_dance_skip ) {
			remove_filter( 'pre_option_active_plugins', $plugin_dance_skip );
		},
		0
	);
}

class Standalone_Plugin_Dance_Command {

	const BACKUP_OPTION = 'plugin_dance_backup';

	/** Original active_plugins while they are temporarily changed, otherwise null. */
	private $pending_restore = null;

	/** File (and trace) named by the last CLI boot fatal. */
	private $last_fatal = '';

	/** HTTP status of the last loopback check. */
	private $last_http_code = 0;

	/** Text the page must contain to count as healthy. */
	private $expect = '';

	/**
	 * Finds the plugins causing a fatal error, and leaves them deactivated.
	 *
	 * The error message is checked first for a suspect. If that doesn't resolve it, all
	 * plugins are deactivated and then reactivated one at a time, keeping only those that
	 * leave the site healthy.
	 *
	 * ## OPTIONS
	 *
	 * [--method=<method>]
	 * : How to verify site health: 'both' (default), 'cli' (PHP/WP boot via wp eval), or 'http' (loopback request).
	 *
	 * [--url-to-check=<url>]
	 * : Specific URL to test for HTTP checks. Defaults to home_url('/').
	 *
	 * [--expect=<text>]
	 * : Text the page must contain to count as healthy (HTTP checks only).
	 *
	 * [--find-all]
	 * : Diagnose only: list every plugin whose removal alone resolves the error (identifies two-way conflicts), then restore the original state.
	 *
	 * [--exclude=<plugins>]
	 * : Comma-separated list of plugin slugs to leave active (e.g., woocommerce,elementor). Plugins they require stay active too.
	 *
	 * [--dry-run]
	 * : List the plugins that would be tested without checking or changing anything.
	 *
	 * [--restore]
	 * : Restore the plugins saved by a run that was killed before it could clean up.
	 *
	 * ## EXAMPLES
	 *
	 *     wp plugin-dance
	 *     wp plugin-dance --method=cli
	 *     wp plugin-dance --find-all
	 *     wp plugin-dance --url-to-check=https://example.com --expect="Add to cart"
	 *     wp plugin-dance --restore
	 *
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc_args ) {
		$backup = get_option( self::BACKUP_OPTION );

		if ( isset( $assoc_args['restore'] ) ) {
			if ( ! is_array( $backup ) ) {
				WP_CLI::success( 'Nothing to restore.' );
				return;
			}
			update_option( 'active_plugins', $backup );
			delete_option( self::BACKUP_OPTION );
			WP_CLI::success( 'Restored ' . count( $backup ) . ' active plugins.' );
			return;
		}

		if ( is_multisite() ) {
			WP_CLI::warning( 'Multisite detected: This script tests site-level active_plugins and will not toggle network-activated plugins.' );
		}

		$method       = isset( $assoc_args['method'] ) ? strtolower( $assoc_args['method'] ) : 'both';
		$test_url     = isset( $assoc_args['url-to-check'] ) ? esc_url_raw( $assoc_args['url-to-check'] ) : home_url( '/' );
		$find_all     = isset( $assoc_args['find-all'] );
		$this->expect = isset( $assoc_args['expect'] ) ? (string) $assoc_args['expect'] : '';
		$exclude      = isset( $assoc_args['exclude'] )
			? array_map( 'trim', explode( ',', $assoc_args['exclude'] ) )
			: array();

		if ( ! in_array( $method, array( 'both', 'cli', 'http' ), true ) ) {
			WP_CLI::error( "Invalid --method '{$method}'. Choose 'both', 'cli', or 'http'." );
		}

		$original = array_values( (array) get_option( 'active_plugins', array() ) );
		$requires = $this->get_requirements( $original );
		$original = $this->sort_by_requirements( $original, $requires );

		// Excluded plugins, and whatever they require, stay active throughout.
		$keep = array();
		foreach ( array_reverse( $original ) as $plugin ) {
			if ( in_array( $this->slug( $plugin ), $exclude, true ) || in_array( $plugin, $keep, true ) ) {
				$keep = array_merge( $keep, array( $plugin ), $this->required_files( $plugin, $original, $requires ) );
			}
		}
		$keep       = array_values( array_unique( $keep ) );
		$candidates = array_values( array_diff( $original, $keep ) );

		if ( isset( $assoc_args['dry-run'] ) ) {
			WP_CLI::log( 'Dry run mode. Candidate plugins, in test order:' );
			foreach ( $candidates as $candidate ) {
				$needs = $requires[ $candidate ] ? ' (requires ' . implode( ', ', $requires[ $candidate ] ) . ')' : '';
				WP_CLI::log( " - {$candidate}{$needs}" );
			}
			return;
		}

		if ( is_array( $backup ) ) {
			WP_CLI::error( 'A previous run did not finish. Run "wp plugin-dance --restore" first.' );
		}

		// Auto-detect if HTTP loopback is blocked when using 'both'.
		if ( 'both' === $method && $this->is_loopback_blocked( $test_url ) ) {
			WP_CLI::warning( 'HTTP loopback requests appear blocked or timed out on this server. Falling back to --method=cli.' );
			$method = 'cli';
		}
		if ( 'cli' === $method && '' !== $this->expect ) {
			WP_CLI::warning( '--expect is ignored without HTTP checks.' );
		}

		// 1. Verify the site is currently failing before touching anything.
		WP_CLI::log( "Running initial health check (method: {$method})..." );
		$initial_check = $this->check_health( $method, $test_url );

		if ( true === $initial_check ) {
			WP_CLI::success( 'Site passed all health checks! No fatal error detected.' );
			return;
		}

		WP_CLI::warning( "Unhealthy state detected: {$initial_check}" );

		if ( in_array( $this->last_http_code, array( 401, 403 ), true ) ) {
			WP_CLI::error( 'The URL requires authentication or blocks this server, so plugins cannot be judged by it. Use --url-to-check or --method=cli.' );
		}
		if ( empty( $candidates ) ) {
			WP_CLI::error( 'No plugins to test. Check your active theme, mu-plugins, core files or excluded plugins.' );
		}

		$suspect = $this->find_suspect( $candidates );

		// 2. Save the original state, and make sure it comes back however this process ends.
		$this->protect( $original );

		if ( $find_all ) {
			$this->find_all( $method, $test_url, $original, $keep, $candidates, $requires );
			return;
		}

		// 3. Fast path: the error message usually names the culprit.
		if ( $suspect ) {
			$off = $this->with_dependents( $suspect, $candidates, $requires );
			WP_CLI::log( "The error points at {$suspect}. Testing without it first..." );
			$this->set_active( array_diff( $original, $off ) );

			if ( true === $this->check_health( $method, $test_url ) ) {
				$this->finish( $off );
				return;
			}
		}

		// 4. Confirm it is a plugin problem at all.
		WP_CLI::log( 'Testing with all candidate plugins deactivated...' );
		$this->set_active( $keep );
		$baseline = $this->check_health( $method, $test_url );

		if ( true !== $baseline ) {
			$this->restore();
			WP_CLI::error(
				"Still broken with plugins off: {$baseline}. Your original active plugins have been restored. " .
				'Check your active theme, mu-plugins, excluded plugins or PHP error logs.'
			);
		}

		// 5. Reactivate one at a time, keeping only the plugins that leave the site healthy.
		$good = $keep;
		$off  = array();

		foreach ( $candidates as $plugin ) {
			$missing = array_intersect( $this->required_files( $plugin, $original, $requires ), $off );
			if ( $missing ) {
				WP_CLI::log( "Leaving off {$plugin}: it requires " . implode( ', ', $missing ) . '.' );
				$off[] = $plugin;
				continue;
			}

			WP_CLI::log( "Testing with: {$plugin}..." );
			$this->set_active( array_merge( $good, array( $plugin ) ) );
			$result = $this->check_health( $method, $test_url );

			if ( true === $result ) {
				$good[] = $plugin;
			} else {
				WP_CLI::warning( "{$plugin} breaks the site: {$result}" );
				$off[] = $plugin;
			}
		}

		if ( empty( $off ) ) {
			$this->restore();
			WP_CLI::error( 'Every plugin passed when reactivated, so the error may be intermittent. Your original active plugins have been restored.' );
		}

		$this->set_active( $good );
		$this->finish( $off );
	}

	/**
	 * Lists every plugin whose removal alone resolves the error, then restores the original state.
	 */
	private function find_all( $method, $test_url, $original, $keep, $candidates, $requires ) {
		$culprits = array();

		foreach ( $candidates as $plugin ) {
			WP_CLI::log( "Testing without: {$plugin}..." );
			$this->set_active( array_diff( $original, $this->with_dependents( $plugin, $candidates, $requires ) ) );

			if ( true === $this->check_health( $method, $test_url ) ) {
				$culprits[] = $plugin;
			}
		}

		$this->restore();

		if ( empty( $culprits ) ) {
			WP_CLI::error( 'No single plugin resolves the error. Run without --find-all to isolate several broken plugins. Your original plugins have been restored.' );
		}

		WP_CLI::success( 'Deactivating ANY of the following (with the plugins that require it) resolves the error:' );
		foreach ( $culprits as $culprit ) {
			WP_CLI::log( " - {$culprit}" );
		}
		WP_CLI::log( 'Your original plugin state was restored.' );
	}

	/**
	 * Keeps the current state: the listed plugins stay deactivated.
	 */
	private function finish( $off ) {
		$this->pending_restore = null;
		delete_option( self::BACKUP_OPTION );

		WP_CLI::success( 'Site is healthy. Left deactivated:' );
		foreach ( $off as $plugin ) {
			WP_CLI::log( " - {$plugin}" );
		}
	}

	private function set_active( $plugins ) {
		// Written directly so that no (possibly broken) activation or deactivation hooks fire.
		$plugins = array_values( $plugins );
		sort( $plugins );
		update_option( 'active_plugins', $plugins );
	}

	private function protect( $original ) {
		$sorted = $original;
		sort( $sorted );
		update_option( self::BACKUP_OPTION, $sorted, false );
		$this->pending_restore = $sorted;

		register_shutdown_function( array( $this, 'restore' ) );

		if ( function_exists( 'pcntl_signal' ) && function_exists( 'pcntl_async_signals' ) ) {
			pcntl_async_signals( true );
			foreach ( array( SIGINT, SIGTERM, SIGHUP ) as $signal ) {
				// Exiting runs the shutdown function above.
				pcntl_signal(
					$signal,
					static function ( $number ) {
						exit( 128 + $number );
					}
				);
			}
		}
	}

	public function restore() {
		if ( null === $this->pending_restore ) {
			return;
		}
		update_option( 'active_plugins', $this->pending_restore );
		delete_option( self::BACKUP_OPTION );
		$this->pending_restore = null;
	}

	private function slug( $plugin_file ) {
		$slug = dirname( $plugin_file );
		return '.' === $slug ? basename( $plugin_file, '.php' ) : $slug;
	}

	/**
	 * Maps each plugin file to the slugs it requires, based on its headers.
	 */
	private function get_requirements( $plugins ) {
		$requires = array();

		foreach ( $plugins as $plugin ) {
			$path = WP_PLUGIN_DIR . '/' . $plugin;
			$data = is_readable( $path )
				? get_file_data(
					$path,
					array(
						'requires'  => 'Requires Plugins',
						'wc'        => 'WC requires at least',
						'wc_tested' => 'WC tested up to',
						'elementor' => 'Elementor tested up to',
					)
				)
				: array();

			$slugs = empty( $data['requires'] ) ? array() : array_map( 'trim', explode( ',', $data['requires'] ) );
			// Many add-ons predate "Requires Plugins" but declare compatibility headers.
			if ( ! empty( $data['wc'] ) || ! empty( $data['wc_tested'] ) ) {
				$slugs[] = 'woocommerce';
			}
			if ( ! empty( $data['elementor'] ) ) {
				$slugs[] = 'elementor';
			}

			$requires[ $plugin ] = array_values( array_diff( array_unique( array_filter( $slugs ) ), array( $this->slug( $plugin ) ) ) );
		}

		return $requires;
	}

	/**
	 * Returns the active plugin files that a plugin directly requires.
	 */
	private function required_files( $plugin, $plugins, $requires ) {
		$files = array();
		foreach ( $plugins as $other ) {
			if ( in_array( $this->slug( $other ), $requires[ $plugin ], true ) ) {
				$files[] = $other;
			}
		}
		return $files;
	}

	/**
	 * Orders plugins so that requirements come before the plugins needing them.
	 */
	private function sort_by_requirements( $plugins, $requires ) {
		$sorted = array();
		$seen   = array();
		$visit  = function ( $plugin ) use ( &$visit, &$sorted, &$seen, $plugins, $requires ) {
			if ( isset( $seen[ $plugin ] ) ) {
				return;
			}
			$seen[ $plugin ] = true;
			foreach ( $this->required_files( $plugin, $plugins, $requires ) as $required ) {
				$visit( $required );
			}
			$sorted[] = $plugin;
		};
		array_map( $visit, $plugins );
		return $sorted;
	}

	/**
	 * Returns a plugin and every candidate that depends on it, directly or indirectly.
	 */
	private function with_dependents( $plugin, $candidates, $requires ) {
		$off = array( $plugin );
		// Candidates are in requirement order, so a single pass is enough.
		foreach ( $candidates as $other ) {
			if ( array_intersect( $this->required_files( $other, $candidates, $requires ), $off ) ) {
				$off[] = $other;
			}
		}
		return array_values( array_unique( $off ) );
	}

	/**
	 * Returns the candidate whose folder (or file) appears first in the last fatal error.
	 */
	private function find_suspect( $candidates ) {
		$suspect = null;
		$first   = PHP_INT_MAX;

		foreach ( $candidates as $plugin ) {
			$dir      = dirname( $plugin );
			$needle   = wp_normalize_path( WP_PLUGIN_DIR . '/' . ( '.' === $dir ? $plugin : $dir . '/' ) );
			$position = strpos( $this->last_fatal, $needle );

			if ( false !== $position && $position < $first ) {
				$suspect = $plugin;
				$first   = $position;
			}
		}

		// WP-CLI's own attribution covers errors, such as parse errors, whose message names no file.
		if ( null === $suspect && preg_match( '/caused by the plugin ([^\s]+)\./', $this->last_fatal, $match ) ) {
			foreach ( $candidates as $plugin ) {
				if ( $this->slug( $plugin ) === $match[1] ) {
					return $plugin;
				}
			}
		}

		return $suspect;
	}

	/**
	 * Executes the selected health check(s). Returns true if healthy, or an error reason string if broken.
	 */
	private function check_health( $method, $test_url ) {
		$this->last_fatal     = '';
		$this->last_http_code = 0;

		if ( 'cli' === $method || 'both' === $method ) {
			$cli_status = $this->check_cli_boot();
			if ( true !== $cli_status ) {
				return $cli_status;
			}
		}

		if ( 'http' === $method || 'both' === $method ) {
			$http_status = $this->check_http_loopback( $test_url );
			if ( true !== $http_status ) {
				return $http_status;
			}
		}

		return true;
	}

	/**
	 * Spawns an isolated PHP/WP-CLI process that loads all active plugins and themes,
	 * fires 'init' and 'wp_loaded', and checks for PHP fatal errors.
	 */
	private function check_cli_boot() {
		// The child inherits the parent's --skip-plugins flag if one was passed, so override it or no plugins get tested.
		// The --exec code makes older WP-CLI versions print the real error instead of the critical error screen.
		$cmd = 'eval ' . escapeshellarg( 'do_action("wp_loaded"); echo "WP_BOOT_OK";' )
			. ' --skip-plugins=__plugin_dance_none__'
			. ' --exec=' . escapeshellarg( 'define("WP_DISABLE_FATAL_ERROR_HANDLER", true); ini_set("display_errors", "stderr");' );

		$process = WP_CLI::runcommand(
			$cmd,
			array(
				'return'     => 'all',
				'launch'     => true, // Force a fresh isolated PHP subprocess.
				'exit_error' => false,
			)
		);

		if ( 0 === $process->return_code && false !== strpos( $process->stdout, 'WP_BOOT_OK' ) ) {
			return true;
		}

		$output = trim( $process->stderr . "\n" . $process->stdout );

		// Skip past any earlier notices, which may name unrelated plugins.
		if ( preg_match( '/critical error|Fatal error|Parse error|Uncaught /', $output, $match, PREG_OFFSET_CAPTURE ) ) {
			$output = substr( $output, $match[0][1] );
		}
		$this->last_fatal = wp_normalize_path( $output );

		// The first line that says something more useful than "critical error".
		$reason = '';
		foreach ( explode( "\n", $output ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && false === stripos( $line, 'critical error' ) ) {
				$reason = $line;
				break;
			}
		}

		return 'PHP/CLI Fatal Error' . ( $reason ? " ({$reason})" : '' );
	}

	/**
	 * Performs a cache-busted HTTP loopback request to verify frontend rendering.
	 */
	private function check_http_loopback( $url ) {
		$bust_url = add_query_arg( 'plugin_dance_check', time() . wp_rand( 100, 999 ), $url );

		$response = wp_remote_get(
			$bust_url,
			array(
				'timeout'     => 15,
				'sslverify'   => false,
				'redirection' => 3,
				'headers'     => array(
					'Cache-Control' => 'no-cache, no-store, must-revalidate',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return 'HTTP Request Error: ' . $response->get_error_message();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		$this->last_http_code = $code;

		if ( $code >= 500 || 0 === $code ) {
			return "HTTP {$code} Server Error";
		}

		if ( false !== strpos( $body, 'There has been a critical error on this website' ) ) {
			return 'WordPress Critical Error screen detected in HTML';
		}

		if ( $code >= 200 && $code < 400 ) {
			if ( '' === trim( $body ) ) {
				return "HTTP {$code} with an empty page (white screen)";
			}
			if ( '' !== $this->expect && false === strpos( $body, $this->expect ) ) {
				return "HTTP {$code} but the page does not contain the --expect text";
			}
			return true;
		}

		return "Unexpected HTTP {$code} response";
	}

	/**
	 * Detects if the server blocks loopback HTTP connections entirely (e.g., cURL error 6, 7, or 28)
	 * so we don't falsely treat a firewall block as a fatal error.
	 */
	private function is_loopback_blocked( $url ) {
		$response = wp_remote_head(
			$url,
			array(
				'timeout'   => 5,
				'sslverify' => false,
			)
		);

		if ( is_wp_error( $response ) ) {
			$msg = $response->get_error_message();
			if ( false !== stripos( $msg, 'cURL error 7' ) || false !== stripos( $msg, 'cURL error 28' ) || false !== stripos( $msg, 'cURL error 6' ) ) {
				return true;
			}
		}

		return false;
	}
}

WP_CLI::add_command( 'plugin-dance', 'Standalone_Plugin_Dance_Command' );

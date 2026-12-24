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

	/**
	 * Deactivates active plugins one by one to isolate fatal errors or plugin conflicts.
	 *
	 * ## OPTIONS
	 *
	 * [--method=<method>]
	 * : How to verify site health: 'both' (default), 'cli' (PHP/WP boot via wp eval), or 'http' (loopback request).
	 *
	 * [--url-to-check=<url>]
	 * : Specific URL to test for HTTP checks. Defaults to home_url('/').
	 *
	 * [--find-all]
	 * : Keep testing all plugins even after finding a match (identifies two-way plugin conflicts), then restore original state.
	 *
	 * [--exclude=<plugins>]
	 * : Comma-separated list of plugin slugs to skip (e.g., woocommerce,elementor).
	 *
	 * [--dry-run]
	 * : List the plugins that would be tested without modifying the database.
	 *
	 * ## EXAMPLES
	 *
	 *     wp plugin-dance
	 *     wp plugin-dance --method=cli
	 *     wp plugin-dance --find-all
	 *     wp plugin-dance --url-to-check=https://example.com
	 *
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc_args ) {
		if ( is_multisite() ) {
			WP_CLI::warning( 'Multisite detected: This script tests site-level active_plugins and will not toggle network-activated plugins.' );
		}

		$method   = isset( $assoc_args['method'] ) ? strtolower( $assoc_args['method'] ) : 'both';
		$test_url = isset( $assoc_args['url-to-check'] ) ? esc_url_raw( $assoc_args['url-to-check'] ) : home_url( '/' );
		$find_all = isset( $assoc_args['find-all'] );
		$dry_run  = isset( $assoc_args['dry-run'] );
		$exclude  = isset( $assoc_args['exclude'] )
			? array_map( 'trim', explode( ',', $assoc_args['exclude'] ) )
			: array();

		if ( ! in_array( $method, array( 'both', 'cli', 'http' ), true ) ) {
			WP_CLI::error( "Invalid --method '{$method}'. Choose 'both', 'cli', or 'http'." );
		}

		// Auto-detect if HTTP loopback is blocked when using 'both'.
		if ( 'both' === $method && $this->is_loopback_blocked( $test_url ) ) {
			WP_CLI::warning( 'HTTP loopback requests appear blocked or timed out on this server. Falling back to --method=cli.' );
			$method = 'cli';
		}

		// 1. Verify the site is currently failing before touching anything.
		WP_CLI::log( "Running initial health check (method: {$method})..." );
		$initial_check = $this->check_health( $method, $test_url );

		if ( true === $initial_check ) {
			WP_CLI::success( 'Site passed all health checks! No fatal error detected.' );
			return;
		}

		WP_CLI::warning( "Unhealthy state detected: {$initial_check}" );

		// 2. Snapshot original active_plugins so we can safely restore state if needed.
		$original_plugins = get_option( 'active_plugins', array() );
		if ( empty( $original_plugins ) ) {
			WP_CLI::error( 'No active plugins found. The fatal error is likely in your active theme, an mu-plugin, or core files.' );
		}

		$candidates = array();
		foreach ( $original_plugins as $plugin_file ) {
			$slug = dirname( $plugin_file );
			if ( '.' === $slug ) {
				$slug = basename( $plugin_file, '.php' );
			}
			if ( ! in_array( $slug, $exclude, true ) ) {
				$candidates[] = $plugin_file;
			}
		}

		if ( $dry_run ) {
			WP_CLI::log( 'Dry run mode. Candidate plugins queued for testing:' );
			foreach ( $candidates as $candidate ) {
				WP_CLI::log( " - {$candidate}" );
			}
			return;
		}

		// 3. Run the plugin dance.
		$culprits = array();

		foreach ( $candidates as $plugin_file ) {
			WP_CLI::log( "Testing without: {$plugin_file}..." );

			// Update active_plugins directly without firing plugin deactivation hooks
			// (avoids triggering fatal errors inside broken uninstall/deactivation routines).
			$temp_active = array_values( array_diff( $original_plugins, array( $plugin_file ) ) );
			update_option( 'active_plugins', $temp_active );

			$result = $this->check_health( $method, $test_url );

			if ( true === $result ) {
				WP_CLI::success( "Match found! Deactivating '{$plugin_file}' resolved the error." );
				$culprits[] = $plugin_file;

				// Stop immediately in standard mode, leaving the broken plugin deactivated.
				if ( ! $find_all ) {
					WP_CLI::log( "Left '{$plugin_file}' deactivated so your site remains online." );
					return;
				}
			}
		}

		// 4. Restore original active_plugins if running in --find-all mode or if nothing worked.
		update_option( 'active_plugins', $original_plugins );

		if ( ! empty( $culprits ) ) {
			WP_CLI::line( '' );
			WP_CLI::success( 'Conflict scan complete! Deactivating ANY of the following plugins resolved the fatal error:' );
			foreach ( $culprits as $c ) {
				WP_CLI::log( " - {$c}" );
			}
			WP_CLI::log( 'Note: Your original plugin state was restored so you can decide which conflicting plugin to disable.' );
			return;
		}

		WP_CLI::error(
			'No single plugin resolved the error. Your original active plugins have been restored. ' .
			'Check your active theme, mu-plugins, or PHP error logs (or try running with --method=cli).'
		);
	}

	/**
	 * Executes the selected health check(s). Returns true if healthy, or an error reason string if broken.
	 */
	private function check_health( $method, $test_url ) {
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
		$cmd = 'eval ' . escapeshellarg( 'do_action("wp_loaded"); echo "WP_BOOT_OK";' ) . ' --skip-plugins=__plugin_dance_none__';

		$process = WP_CLI::runcommand(
			$cmd,
			array(
				'return'     => 'all',
				'launch'     => true, // Force a fresh isolated PHP subprocess.
				'exit_error' => false,
			)
		);

		if ( 0 !== $process->return_code || false === strpos( $process->stdout, 'WP_BOOT_OK' ) ) {
			$err        = trim( $process->stderr ?: $process->stdout );
			$first_line = strtok( $err, "\n" );
			return 'PHP/CLI Fatal Error' . ( $first_line ? " ({$first_line})" : '' );
		}

		return true;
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

		if ( $code >= 500 || 0 === $code ) {
			return "HTTP {$code} Server Error";
		}

		if ( false !== strpos( $body, 'There has been a critical error on this website' ) ) {
			return 'WordPress Critical Error screen detected in HTML';
		}

		if ( $code >= 200 && $code < 400 ) {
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

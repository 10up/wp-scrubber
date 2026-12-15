<?php
/**
 * Main WP CLI command integration
 *
 * @package TenUpWPScrubber
 */

namespace TenUpWPScrubber;

use WP_CLI;
use WP_CLI_Command;

/**
 * Register migration commands.
 *
 * @phpstan-import-type Config from JSONScrubber
 */
class Command extends WP_CLI_Command {


	/**
	 * Run scrubbing functions.
	 *
	 * @param string[]                   $modes      Areas to scrub
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	protected function scrub( array $modes, array $args, array $assoc_args ): void {
		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true );
		}

		if ( ! defined( 'WP_ADMIN' ) ) {
			define( 'WP_ADMIN', true );
		}

		/**
		 * Filters the default arguments of the scrub commands.
		 *
		 * @param array<string, string|bool|null> $defaults Default arguments.
		 */
		$defaults = apply_filters(
			'wp_scrubber_scrub_all_defaults',
			array(
				'allowed-domains'   => '',
				'allowed-emails'    => '',
				'ignore-size-limit' => '',
				'config'            => null,
				'ignore-config'     => null,
				'ignore-db-errors'  => false,
			)
		);

		$assoc_args    = wp_parse_args( $assoc_args, $defaults );
		$use_config    = ! empty( $assoc_args['config'] );
		$ignore_config = ! empty( $assoc_args['ignore-config'] );

		$config_path = trailingslashit( WP_CONTENT_DIR ) . 'wp-scrubber.json';

		if ( ! $use_config && ! $ignore_config && file_exists( $config_path ) ) {
			$use_config = true;
		}

		$allowed_domains = [
			'get10up.com',
			'10up.com',
			'fueled.com',
		];

		$allowed_emails = [];

		// Add additional email domains which should not be scrubbed.
		if ( ! empty( $assoc_args['allowed-domains'] ) ) {
			$allowed_domains = array_merge( $allowed_domains, explode( ',', (string) $assoc_args['allowed-domains'] ) );
		}

		// Add user emails which should not be scrubbed.
		if ( ! empty( $assoc_args['allowed-emails'] ) ) {
			$allowed_emails = array_merge( $allowed_emails, explode( ',', (string) $assoc_args['allowed-emails'] ) );
		}

		do_action( 'wp_scrubber_before_scrub', $args, $assoc_args );

		/**
		 * Filters whether the scrub commands can run on production.
		 *
		 * @param bool $allow Whether to allow scrubbing on production.
		 */
		$allow_on_production = apply_filters( 'wp_scrubber_allow_on_production', false );

		if ( 'production' === wp_get_environment_type() && ! $allow_on_production ) {
			WP_CLI::error( 'This command cannot be run on a production environment.' );
		}

		/**
		 * Filters the largest database size in MB that can be scrubbed.
		 *
		 * @param int $size_limit Database size limit in MB.
		 */
		$size_limit = apply_filters( 'wp_scrubber_db_size_limit', 2000 );
		if ( $size_limit < Helpers\get_database_size() && empty( $assoc_args['ignore-size-limit'] ) ) {
			WP_CLI::error( "This database is larger than {$size_limit}MB. Ignore this warning with `--ignore-size-limit`" );
		}

		$config = $use_config ? $this->load_config( $assoc_args ) : null;

		// Run through the scrubbing process.
		if ( in_array( 'users', $modes, true ) ) {
			Helpers\scrub_users( $allowed_domains, $allowed_emails, 'WP_CLI::log' );
			Helpers\scrub_sensitive_data();
		}

		if ( in_array( 'comments', $modes, true ) ) {
			Helpers\scrub_comments( 'WP_CLI::log' );
		}

		if ( null !== $config ) {
			$this->from_config( $config, $assoc_args );
		}

		// Flush the cache.
		wp_cache_flush();

		do_action( 'wp_scrubber_after_scrub', $args, $assoc_args );
	}

	/**
	 * Run all scrubbing functions.
	 *
	 * ## OPTIONS
	 *
	 * [--allowed-domains]
	 * : Comma separated list of email domains. Any WordPress user with this email domain will be ignored by the scrubbing scripts. 10up.com and get10up.com are ignored by default.
	 *
	 * [--allowed-emails]
	 * : Comma separated list of email addresses. Any WordPress user with this email will be ignored by the scrubbing scripts.
	 *
	 * [--ignore-size-limit]
	 * : Ignore the database size limit.
	 *
	 * [--config=<file>]
	 * : Path to the JSON config file. A relative path is relative to wp-content/. An absolute path is used as is. Defaults to wp-scrubber.json in wp-content/.
	 *
	 * [--ignore-config]
	 * : Do not use the wp-scrubber.json file in wp-content/.
	 *
	 * [--ignore-db-errors]
	 * : Ignore scrubbing errors during runtime.
	 *
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	public function all( array $args, array $assoc_args ): void {
		$this->scrub( [ 'users', 'comments' ], $args, $assoc_args );
	}

	/**
	 * Run user scrubbing functions.
	 *
	 * ## OPTIONS
	 *
	 * [--allowed-domains]
	 * : Comma separated list of email domains. Any WordPress user with this email domain will be ignored by the scrubbing scripts. 10up.com and get10up.com are ignored by default.
	 *
	 * [--allowed-emails]
	 * : Comma separated list of email addresses. Any WordPress user with this email will be ignored by the scrubbing scripts.
	 *
	 * [--ignore-size-limit]
	 * : Ignore the database size limit.
	 *
	 * [--config=<file>]
	 * : Path to the JSON config file. A relative path is relative to wp-content/. An absolute path is used as is. Defaults to wp-scrubber.json in wp-content/.
	 *
	 * [--ignore-config]
	 * : Do not use the wp-scrubber.json file in wp-content/.
	 *
	 * [--ignore-db-errors]
	 * : Ignore scrubbing errors during runtime.
	 *
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	public function users( array $args, array $assoc_args ): void {
		$this->scrub( [ 'users' ], $args, $assoc_args );
	}

	/**
	 * Run comment scrubbing functions.
	 *
	 * ## OPTIONS
	 *
	 * [--ignore-size-limit]
	 * : Ignore the database size limit.
	 *
	 * [--config=<file>]
	 * : Path to the JSON config file. A relative path is relative to wp-content/. An absolute path is used as is. Defaults to wp-scrubber.json in wp-content/.
	 *
	 * [--ignore-config]
	 * : Do not use the wp-scrubber.json file in wp-content/.
	 *
	 * [--ignore-db-errors]
	 * : Ignore scrubbing errors during runtime.
	 *
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	public function comments( array $args, array $assoc_args ): void {
		$this->scrub( [ 'comments' ], $args, $assoc_args );
	}

	/**
	 * Get the path to the JSON config file.
	 *
	 * @param array<string, string|bool|null> $assoc_args Associative arguments passed to the command.
	 * @return string
	 */
	protected function get_config_path( array $assoc_args ): string {
		$config_file = 'wp-scrubber.json';

		if ( isset( $assoc_args['config'] ) ) {
			if ( ! is_string( $assoc_args['config'] ) || '' === trim( $assoc_args['config'] ) ) {
				WP_CLI::error( 'The --config option needs a file path, for example --config=wp-scrubber.json.' );
			}

			$config_file = trim( $assoc_args['config'] );
		}

		if ( path_is_absolute( $config_file ) ) {
			return $config_file;
		}

		return trailingslashit( WP_CONTENT_DIR ) . $config_file;
	}

	/**
	 * Load and validate the JSON config file.
	 *
	 * @param array<string, string|bool|null> $assoc_args Associative arguments passed to the command.
	 * @return object
	 * @phpstan-return Config
	 */
	protected function load_config( array $assoc_args ): object {
		$config_path = $this->get_config_path( $assoc_args );

		if ( ! file_exists( $config_path ) ) {
			WP_CLI::error( 'File does not exist: ' . $config_path );
		}

		if ( ! is_readable( $config_path ) ) {
			WP_CLI::error( 'File is not readable: ' . $config_path );
		}

		$config = json_decode( (string) file_get_contents( $config_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( ! $config instanceof \stdClass ) {
			WP_CLI::error( 'Config file is not a JSON object: ' . $config_path );
		}

		$validation    = new JSONValidation( $config );
		$config_errors = $validation->get_errors();

		if ( ! empty( $config_errors ) ) {
			foreach ( $config_errors as $error ) {
				WP_CLI::log( WP_CLI::colorize( '%yConfig Error:%n ' ) . $error );
			}
			WP_CLI::error( 'Errors found in config file. Please correct them and try again.' );
		}

		/** @var Config $config */
		return $config;
	}

	/**
	 * Run the scrubbing rules from a loaded config.
	 *
	 * @param object                          $config     Config object.
	 * @phpstan-param Config $config
	 * @param array<string, string|bool|null> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	protected function from_config( object $config, array $assoc_args ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$show_errors = empty( $assoc_args['ignore-db-errors'] );

		if ( is_multisite() ) {
			$blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
			foreach ( array_filter( $blog_ids, 'is_numeric' ) as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				WP_CLI::log( WP_CLI::colorize( '%y' ) . 'Starting scrubbing blog ' . get_home_url() . WP_CLI::colorize( '%n' ) );
				$this->scrub_config( $config, $show_errors );
				WP_CLI::log( WP_CLI::colorize( '%y' ) . 'Finished scrubbing blog ' . get_home_url() . PHP_EOL . WP_CLI::colorize( '%n' ) );
				restore_current_blog();
			}
		} else {
			$this->scrub_config( $config, $show_errors );
		}

		WP_CLI::success( 'Scrubbing complete!' );
	}

	/**
	 * Scrub config.
	 *
	 * @param object $config      Config object.
	 * @phpstan-param Config $config
	 * @param bool   $show_errors Show errors.
	 */
	protected function scrub_config( object $config, bool $show_errors ): void {
		$scrubber = new JSONScrubber( $config, $show_errors );
		$scrubber->scrub_users();
		$scrubber->scrub_post_types();
		$scrubber->scrub_taxonomies();
		$scrubber->scrub_options();
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();
	}
}

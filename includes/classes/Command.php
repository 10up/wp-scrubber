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
 * @phpstan-import-type PlanRow from JSONScrubber
 */
class Command extends WP_CLI_Command {


	/**
	 * Run scrubbing functions.
	 *
	 * @param string[]                   $modes      Areas to scrub
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @param bool                       $verify     Report the rows that still hold unscrubbed data instead of scrubbing.
	 * @return void
	 */
	protected function scrub( array $modes, array $args, array $assoc_args, bool $verify = false ): void {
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
				'dry-run'           => false,
				'format'            => 'table',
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

		if ( $verify || ! empty( $assoc_args['dry-run'] ) ) {
			$config = $use_config ? $this->load_config( $assoc_args ) : null;
			$plan   = Helpers\get_default_plan( $modes, $allowed_domains, $allowed_emails, $verify, $config->user_data ?? null, array_column( $config->options ?? [], 'name' ) );

			if ( null !== $config ) {
				$plan = array_merge( $plan, $this->from_config( $config, $assoc_args, $verify ) );
			}

			$this->report( $plan, (string) $assoc_args['format'] );

			if ( $verify ) {
				$this->check( $plan, (string) $assoc_args['format'] );
			}

			return;
		}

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

		if ( null !== $config ) {
			$missing = $this->get_missing_tables( $config, $this->get_blog_ids() );

			if ( ! empty( $missing ) ) {
				WP_CLI::error( 'Could not find these tables on any site: ' . implode( ', ', $missing ) . '. Nothing was scrubbed.' );
			}
		}

		do_action( 'wp_scrubber_before_scrub', $args, $assoc_args );

		if ( in_array( 'users', $modes, true ) ) {
			$this->warn_about_scrubbed_admins( $allowed_domains, $allowed_emails );
		}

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
	 * Warn about administrators who will be scrubbed and lose their login.
	 *
	 * @param string[] $allowed_domains Allowed email domains.
	 * @param string[] $allowed_emails  Allowed email addresses.
	 * @return void
	 */
	protected function warn_about_scrubbed_admins( array $allowed_domains, array $allowed_emails ): void {
		/** @var \WP_User[] $users */
		$users = get_users( [ 'role' => 'administrator' ] );

		if ( is_multisite() ) {
			foreach ( get_super_admins() as $login ) {
				$super_admin = get_user_by( 'login', $login );

				if ( $super_admin ) {
					$users[] = $super_admin;
				}
			}
		}

		$logins = [];

		foreach ( $users as $user ) {
			$data = [
				'user_email' => $user->user_email,
				'user_login' => $user->user_login,
			];

			if ( Helpers\should_scrub_user( $data, $allowed_domains, $allowed_emails ) ) {
				$logins[ $user->user_login ] = $user->user_login;
			}
		}

		if ( ! empty( $logins ) ) {
			WP_CLI::warning( 'These administrators will get a new login, email and password and will lose access: ' . implode( ', ', $logins ) );
		}
	}

	/**
	 * Run all scrubbing functions.
	 *
	 * ## OPTIONS
	 *
	 * [--allowed-domains]
	 * : Comma separated list of email domains. Any WordPress user with this email domain will be ignored by the scrubbing scripts. 10up.com, get10up.com, and fueled.com are ignored by default.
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
	 * [--dry-run]
	 * : Report the tables, columns, meta keys and options that would change, with row counts, and write nothing. Values are never shown.
	 *
	 * [--format=<format>]
	 * : Output format of the dry run report. Ignored without --dry-run.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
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
	 * : Comma separated list of email domains. Any WordPress user with this email domain will be ignored by the scrubbing scripts. 10up.com, get10up.com, and fueled.com are ignored by default.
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
	 * [--dry-run]
	 * : Report the tables, columns, meta keys and options that would change, with row counts, and write nothing. Values are never shown.
	 *
	 * [--format=<format>]
	 * : Output format of the dry run report. Ignored without --dry-run.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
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
	 * [--dry-run]
	 * : Report the tables, columns, meta keys and options that would change, with row counts, and write nothing. Values are never shown.
	 *
	 * [--format=<format>]
	 * : Output format of the dry run report. Ignored without --dry-run.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	public function comments( array $args, array $assoc_args ): void {
		$this->scrub( [ 'comments' ], $args, $assoc_args );
	}

	/**
	 * Check that a scrub left no unscrubbed data, with the same rules as `all`. Writes nothing.
	 *
	 * Lists every rule with the rows that still hold unscrubbed data. Exits with an error when any rule has rows left or a count query fails. Rules that write random values (faker) are listed as not checked. On a multisite, comments are checked on the current site only; use --url for each site, as with the scrub.
	 *
	 * ## OPTIONS
	 *
	 * [--allowed-domains]
	 * : Comma separated list of email domains. Users with this email domain are kept by the scrub and are not checked. 10up.com, get10up.com, and fueled.com are allowed by default.
	 *
	 * [--allowed-emails]
	 * : Comma separated list of email addresses. Users with this email are kept by the scrub and are not checked.
	 *
	 * [--config=<file>]
	 * : Path to the JSON config file. A relative path is relative to wp-content/. An absolute path is used as is. Defaults to wp-scrubber.json in wp-content/.
	 *
	 * [--ignore-config]
	 * : Do not use the wp-scrubber.json file in wp-content/.
	 *
	 * [--format=<format>]
	 * : Output format of the report.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrub verify
	 *     wp scrub verify --format=json
	 *
	 * @param string[]                   $args       Positional arguments passed to the command.
	 * @param array<string, string|bool> $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	public function verify( array $args, array $assoc_args ): void {
		$this->scrub( [ 'users', 'comments' ], $args, $assoc_args, true );
	}

	/**
	 * Exit with an error when any report row has rows left or could not be counted.
	 *
	 * @param array  $plan   Report rows.
	 * @phpstan-param list<PlanRow> $plan
	 * @param string $format Output format.
	 */
	protected function check( array $plan, string $format ): void {
		$failed = array_unique( array_column( array_filter( $plan, fn( array $row ): bool => 'error' === $row['rows'] ), 'table' ) );

		if ( ! empty( $failed ) ) {
			WP_CLI::error( 'Could not check ' . implode( ', ', $failed ) . '. The table or a column in the config may not exist.' );
		}

		$remaining = array_sum( array_filter( array_column( $plan, 'rows' ), 'is_int' ) );

		if ( 0 < $remaining ) {
			WP_CLI::error( "{$remaining} rows still hold unscrubbed data." );
		}

		if ( 'json' !== $format ) {
			WP_CLI::success( 'No unscrubbed data found.' );
		}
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
	 * @param bool                            $verify     Count only the rows that still hold unscrubbed data.
	 * @return list<PlanRow> Dry run report rows.
	 */
	protected function from_config( object $config, array $assoc_args, bool $verify = false ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$show_errors = empty( $assoc_args['ignore-db-errors'] );
		$dry_run     = $verify || ! empty( $assoc_args['dry-run'] );
		$plan        = [];

		$blog_ids = $this->get_blog_ids();
		$missing  = $dry_run ? $this->get_missing_tables( $config, $blog_ids ) : [];

		if ( is_multisite() ) {
			foreach ( $blog_ids as $blog_id ) {
				switch_to_blog( (int) $blog_id );

				if ( ! $dry_run ) {
					WP_CLI::log( WP_CLI::colorize( '%y' ) . 'Starting scrubbing blog ' . get_home_url() . WP_CLI::colorize( '%n' ) );
				}

				$plan = array_merge( $plan, $this->scrub_config( $config, $show_errors, $dry_run, $verify ) );

				if ( ! $dry_run ) {
					WP_CLI::log( WP_CLI::colorize( '%y' ) . 'Finished scrubbing blog ' . get_home_url() . PHP_EOL . WP_CLI::colorize( '%n' ) );
				}

				restore_current_blog();
			}
		} else {
			$plan = $this->scrub_config( $config, $show_errors, $dry_run, $verify );
		}

		foreach ( empty( $blog_ids ) ? [] : $missing as $name ) {
			$plan[] = Helpers\get_plan_row( $name, '*', 'missing', false );
		}

		if ( ! $dry_run ) {
			WP_CLI::success( 'Scrubbing complete!' );
		}

		return $plan;
	}

	/**
	 * Get the site IDs of the network, or an empty array on a single site.
	 *
	 * @return array<float|int|string>
	 */
	protected function get_blog_ids(): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		return is_multisite() ? array_filter( $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" ), 'is_numeric' ) : [];
	}

	/**
	 * Get the custom and truncate tables from the config that exist on no site.
	 *
	 * @param object $config   Config object.
	 * @phpstan-param Config $config
	 * @param array  $blog_ids Site IDs of the network, or an empty array on a single site.
	 * @phpstan-param array<float|int|string> $blog_ids
	 * @return list<string> Table names as written in the config.
	 */
	protected function get_missing_tables( object $config, array $blog_ids ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$names = array_merge( array_column( $config->custom_tables ?? [], 'name' ), $config->truncate_tables ?? [] );

		if ( empty( $names ) ) {
			return [];
		}

		/** @var list<string> $tables */
		$tables   = $wpdb->get_col( 'SHOW TABLES' );
		$existing = array_flip( array_map( 'strtolower', $tables ) );
		$prefixes = empty( $blog_ids ) ? [ $wpdb->prefix ] : array_map( fn( $blog_id ): string => $wpdb->get_blog_prefix( (int) $blog_id ), $blog_ids );
		$scrubber = new JSONScrubber( $config, false );

		return array_values(
			array_filter(
				$names,
				function ( string $name ) use ( $existing, $prefixes, $scrubber ): bool {
					foreach ( $prefixes as $prefix ) {
						if ( isset( $existing[ strtolower( $scrubber->get_table_name( $name, $prefix ) ) ] ) ) {
							return false;
						}
					}

					return true;
				}
			)
		);
	}

	/**
	 * Scrub config.
	 *
	 * @param object $config      Config object.
	 * @phpstan-param Config $config
	 * @param bool   $show_errors Show errors.
	 * @param bool   $dry_run     Count the rows each rule would change instead of changing them.
	 * @param bool   $verify      Count only the rows that still hold unscrubbed data.
	 * @return list<PlanRow> Dry run report rows.
	 */
	protected function scrub_config( object $config, bool $show_errors, bool $dry_run = false, bool $verify = false ): array {
		$scrubber = new JSONScrubber( $config, $show_errors, $dry_run, $verify );
		$scrubber->scrub_users();
		$scrubber->scrub_post_types();
		$scrubber->scrub_taxonomies();
		$scrubber->scrub_options();
		$scrubber->scrub_custom_tables();
		$scrubber->truncate_tables();

		return $scrubber->get_plan();
	}

	/**
	 * Print the dry run report.
	 *
	 * @param array  $plan   Report rows.
	 * @phpstan-param list<PlanRow> $plan
	 * @param string $format Output format.
	 */
	protected function report( array $plan, string $format ): void {
		\WP_CLI\Utils\format_items( $format, $plan, [ 'table', 'name', 'action', 'rows' ] );
	}
}

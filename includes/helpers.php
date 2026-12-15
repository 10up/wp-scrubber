<?php
/**
 * Plugin specific helpers.
 *
 * @package TenUpWPScrubber
 */

namespace TenUpWPScrubber\Helpers;

/**
 * Get the size of the current database.
 *
 * @return int
 */
function get_database_size(): int {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$size = $wpdb->get_var(
		'SELECT SUM(data_length + index_length) / 1024 / 1024
		FROM information_schema.TABLES
		WHERE table_schema = DATABASE()'
	);

	return intval( $size );
}

/**
 * Logging helper function
 *
 * @param string        $message Message to log
 * @param callable|null $logger Logging function
 */
function log( string $message, ?callable $logger = null ): void {
	if ( is_callable( $logger ) ) {
		$logger( $message );
	}
}

/**
 * Scrub comments
 *
 * Remove any comment data from the database.
 *
 * @param callable|null $logger         Logging function
 * @param boolean       $replace_tables Replace tables with temp ones
 */
function scrub_comments( ?callable $logger = null, bool $replace_tables = true ): void {
	/** @var \wpdb $wpdb */
	global $wpdb;

	// Drop tables if they exist.
	log( "Scrubbing comments on {$wpdb->comments}...", $logger );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->comments}_temp" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->commentmeta}_temp" );

	log( ' - Duplicating comments table into temp table...', $logger );
	$wpdb->query( "CREATE TABLE {$wpdb->comments}_temp LIKE $wpdb->comments" );
	$wpdb->query( "INSERT INTO {$wpdb->comments}_temp SELECT * FROM $wpdb->comments" );

	log( ' - Duplicating comment meta table into temp table...', $logger );
	$wpdb->query( "CREATE TABLE {$wpdb->commentmeta}_temp LIKE $wpdb->commentmeta" );
	$wpdb->query( "INSERT INTO {$wpdb->commentmeta}_temp SELECT * FROM $wpdb->commentmeta" );

	// TODO: We may want more sophisticated scrubbing of comments later, but right now we'll just truncate the tables.
	log( ' - Scrubbing comments table...', $logger );
	$wpdb->query( "TRUNCATE TABLE {$wpdb->comments}_temp" );
	$wpdb->query( "TRUNCATE TABLE {$wpdb->commentmeta}_temp" );

	if ( $replace_tables ) {
		log( ' - Replacing comment tables with the scrubbed versions...', $logger );
		$wpdb->query( "DROP TABLE {$wpdb->comments}" );
		$wpdb->query( "DROP TABLE {$wpdb->commentmeta}" );
		$wpdb->query( "RENAME TABLE {$wpdb->comments}_temp TO {$wpdb->comments}" );
		$wpdb->query( "RENAME TABLE {$wpdb->commentmeta}_temp TO {$wpdb->commentmeta}" );
	}
}

/**
 * Scrub WordPress Users
 *
 * @param string[]      $allowed_domains Allowed email domains
 * @param string[]      $allowed_emails  Allowed email addresses
 * @param callable|null $logger          Logging function
 * @param boolean       $replace_tables  Replace user tables with temp ones
 * @return void
 */
function scrub_users( array $allowed_domains = [], array $allowed_emails = [], ?callable $logger = null, bool $replace_tables = true ): void {
	/** @var \wpdb $wpdb */
	global $wpdb;

	// Drop tables if they exist.
	log( 'Scrubbing users...', $logger );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->usermeta}_temp" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->users}_temp" );

	log( ' - Duplicating users table into temp tables...', $logger );
	$wpdb->query( "CREATE TABLE {$wpdb->users}_temp LIKE $wpdb->users" );
	$wpdb->query( "INSERT INTO {$wpdb->users}_temp SELECT * FROM $wpdb->users" );

	log( ' - Scrubbing each user record...', $logger );
	$dummy_users = get_dummy_users();

	$offset   = 0;
	$user_ids = [];
	$progress = null;

	if ( class_exists( 'WP_CLI' ) ) {
		$progress = \WP_CLI\Utils\make_progress_bar( 'Scrubbing users', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}_temp" ) );
	}

	while ( true ) {
		/** @var array<int, array{ID: string, user_login: string, user_email: string}>|null $users */
		$users = $wpdb->get_results( (string) $wpdb->prepare( 'SELECT ID, user_login, user_email FROM %i LIMIT 1000 OFFSET %d', $wpdb->users . '_temp', $offset ), 'ARRAY_A' );

		if ( empty( $users ) ) {
			break;
		}

		foreach ( $users as $user ) {
			$user_id    = (int) $user['ID'];
			$user_ids[] = $user_id;
			$dummy_user = $dummy_users[ $user_id % 1000 ];

			scrub_user( $user, $dummy_user, $allowed_domains, $allowed_emails );

			if ( $progress ) {
				$progress->tick();
			}
		}

		$offset += 1000;
	}

	if ( $progress ) {
		$progress->finish();
	}

	log( ' - Duplicating user meta table into temp table...', $logger );

	$wpdb->query( "CREATE TABLE {$wpdb->usermeta}_temp LIKE $wpdb->usermeta" );
	$wpdb->query( "INSERT INTO {$wpdb->usermeta}_temp SELECT * FROM $wpdb->usermeta" );

	// Just truncate user description and session tokens.
	$wpdb->query( "UPDATE {$wpdb->usermeta}_temp SET meta_value='' WHERE meta_key='description' OR meta_key='session_tokens'" );
	$wpdb->query( "DELETE FROM {$wpdb->usermeta}_temp WHERE meta_key IN ('_application_passwords','community-events-location','_new_email')" );

	$user_ids_count = count( $user_ids );
	$meta_progress  = null;

	if ( class_exists( 'WP_CLI' ) ) {
		$meta_progress = \WP_CLI\Utils\make_progress_bar( 'Scrubbing user meta', $user_ids_count );
	}

	for ( $i = 0; $i < $user_ids_count; $i++ ) {
		$user_id = $user_ids[ $i ];

		$dummy_user = $dummy_users[ $user_id % 1000 ];

		$wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i SET meta_value=%s WHERE meta_key='first_name' AND user_id=%d",
				$wpdb->usermeta . '_temp',
				$dummy_user['first_name'],
				(int) $user_id
			)
		);

		$wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i SET meta_value=%s WHERE meta_key='last_name' AND user_id=%d",
				$wpdb->usermeta . '_temp',
				$dummy_user['last_name'],
				$user_id
			)
		);

		$wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i SET meta_value=%s WHERE meta_key='nickname' AND user_id=%d",
				$wpdb->usermeta . '_temp',
				$dummy_user['first_name'],
				$user_id
			)
		);

		if ( $meta_progress ) {
			$meta_progress->tick();
		}
	}

	if ( $meta_progress ) {
		$meta_progress->finish();
	}

	if ( $replace_tables ) {
		log( ' - Replacing user tables with the scrubbed versions...', $logger );

		$wpdb->query( "DROP TABLE {$wpdb->usermeta}" );
		$wpdb->query( "DROP TABLE {$wpdb->users}" );
		$wpdb->query( "RENAME TABLE {$wpdb->usermeta}_temp TO {$wpdb->usermeta}" );
		$wpdb->query( "RENAME TABLE {$wpdb->users}_temp TO {$wpdb->users}" );
	}
}

/**
 * Scrub sensitive Core options
 *
 * @return void
 */
function scrub_sensitive_data() {
	/** @var \wpdb $wpdb */
	global $wpdb;

	if ( ! is_multisite() ) {
		scrub_site_options();
		return;
	}

	$wpdb->update( (string) $wpdb->sitemeta, [ 'meta_value' => 'admin@example.com' ], [ 'meta_key' => 'admin_email' ] );
	$wpdb->query( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key IN ('network_admin_hash','new_admin_email')" );
	$wpdb->query( "TRUNCATE TABLE {$wpdb->registration_log}" );
	$wpdb->query( "TRUNCATE TABLE {$wpdb->signups}" );

	foreach ( array_filter( $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" ), 'is_numeric' ) as $blog_id ) {
		switch_to_blog( (int) $blog_id );
		scrub_site_options();
		restore_current_blog();
	}
}

/**
 * Replace the admin email and remove pending admin email changes on the current site
 *
 * @return void
 */
function scrub_site_options() {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$wpdb->update( $wpdb->options, [ 'option_value' => 'admin@example.com' ], [ 'option_name' => 'admin_email' ] );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('new_admin_email','adminhash')" );
}

/**
 * Scrub the user data
 *
 * @param array{ID: string, user_login: string, user_email: string}                     $user            User array from wpdb query.
 * @param array{username: string, first_name: string, last_name: string, email: string} $dummy_user      User array from dummy user csv.
 * @param string[]                                                                      $allowed_domains Allowed email domains
 * @param string[]                                                                      $allowed_emails  Allowed email addresses
 * @return int|bool
 */
function scrub_user( array $user, array $dummy_user, array $allowed_domains = [], array $allowed_emails = [] ): int|bool {

	/** @var \wpdb $wpdb */
	global $wpdb;

	if ( ! should_scrub_user( $user, $allowed_domains, $allowed_emails ) ) {
		return false;
	}

	/**
	 * Filters the hashed password given to scrubbed users.
	 *
	 * Return false to hash a password from wp_generate_password(), which can be slow on sites with many users.
	 *
	 * @param string|false $password Hashed password, or false to generate one.
	 */
	$password = apply_filters( 'wp_scrubber_scrubbed_password', false );
	if ( false === $password ) {
		$password = wp_hash_password( wp_generate_password() );
	}

	return $wpdb->query(
		(string) $wpdb->prepare(
			"UPDATE %i SET user_pass=%s, user_email=%s, user_url='', user_activation_key='', user_login=%s, user_nicename=%s, display_name=%s WHERE ID=%d",
			$wpdb->users . '_temp',
			$password,
			$dummy_user['email'],
			$dummy_user['username'],
			$dummy_user['username'],
			$dummy_user['first_name'] . ' ' . $dummy_user['last_name'],
			$user['ID']
		)
	);
}

/**
 * Add conditions to check whether a user should be scrubbed or not.
 *
 * @param array{ID: string, user_login: string, user_email: string} $user            User array from wpdb query.
 * @param string[]                                                  $allowed_domains Allowed email domains
 * @param string[]                                                  $allowed_emails  Allowed email addresses
 * @return boolean
 */
function should_scrub_user( array $user, array $allowed_domains = [], array $allowed_emails = [] ): bool {

	$scrub = true;

	/**
	 * Filters the email domains whose users are not scrubbed.
	 *
	 * @param string[] $allowed_domains Allowed email domains.
	 */
	$allowed_email_domains = apply_filters( 'wp_scrubber_allowed_email_domains', $allowed_domains );

	foreach ( $allowed_email_domains as $domain ) {
		if ( str_contains( $user['user_email'], '@' . $domain ) ) {
			$scrub = false;
		}
	}

	/**
	 * Filters the email addresses whose users are not scrubbed.
	 *
	 * @param string[] $allowed_emails Allowed email addresses.
	 */
	$allowed_emails = apply_filters( 'wp_scrubber_allowed_emails', $allowed_emails );
	foreach ( $allowed_emails as $email ) {
		if ( $user['user_email'] === $email ) {
			$scrub = false;
		}
	}

	/**
	 * Filters whether a user is scrubbed.
	 *
	 * @param bool                                                      $scrub Whether to scrub the user.
	 * @param array{ID: string, user_login: string, user_email: string} $user  User row.
	 */
	return apply_filters( 'wp_scrubber_should_scrub_user', $scrub, $user );
}

/**
 * Get dummy users from csv file.
 *
 * @return array<int, array{username: string, first_name: string, last_name: string, email: string}>
 */
function get_dummy_users(): array {
	/** @var array<int, array{username: string, first_name: string, last_name: string, email: string}> $users */
	static $users = [];

	if ( empty( $users ) ) {
		// We use __DIR__ here because this file is loaded via Composer outside the context of plugin constants
		$file = fopen( __DIR__ . '/data/users.csv', 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( false === $file ) {
			return $users;
		}

		$line = fgetcsv( $file, null, ',', '"', '\\' );
		while ( false !== $line ) {

			$user = [
				'username'   => (string) $line[0],
				'first_name' => (string) $line[1],
				'last_name'  => (string) $line[2],
				'email'      => (string) $line[3],
			];

			$users[] = $user;

			$line = fgetcsv( $file, null, ',', '"', '\\' );
		}

		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	return $users;
}

/**
 * Retrieves an array of all user IDs from the database.
 *
 * @return int[] An array of user IDs.
 */
function get_all_user_ids(): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$query = "SELECT ID
		FROM {$wpdb->users}";

	$ids = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	return array_map( intval( ... ), array_filter( $ids, 'is_numeric' ) );
}

/**
 * Retrieves an array of all post IDs of a given post type.
 *
 * @param string $post_type The post type to retrieve post IDs for.
 *
 * @return int[] An array of post IDs.
 */
function get_all_post_ids_of_post_type( string $post_type ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$ids = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, $post_type ) );

	return array_map( intval( ... ), array_filter( $ids, 'is_numeric' ) );
}

/**
 * Retrieves an array of all revision IDs of a given post type.
 *
 * @param int[] $post_ids The post IDs to retrieve revision IDs for.
 *
 * @return int[] An array of revision IDs.
 */
function get_all_revision_ids_from_post_ids( array $post_ids ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$post_ids = array_map( 'intval', $post_ids );

	if ( empty( $post_ids ) ) {
		return [];
	}

	$ids_string = implode( ',', $post_ids );

	$query = "SELECT ID
		FROM {$wpdb->posts}
		WHERE post_type = 'revision'
		AND post_parent IN ({$ids_string});";

	$ids = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	return array_map( intval( ... ), array_filter( $ids, 'is_numeric' ) );
}

/**
 * Retrieves an array of all term IDs of a given taxonomy.
 *
 * @param string $taxonomy The taxonomy to retrieve term IDs for.
 *
 * @return int[] An array of term IDs.
 */
function get_all_term_ids_of_taxonomy( string $taxonomy ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$ids = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT term_id FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $taxonomy ) );

	return array_map( intval( ... ), array_filter( $ids, 'is_numeric' ) );
}

/**
 * Get fake data based on the specified type.
 *
 * @param string $type The type of fake data to generate.
 *
 * @return mixed The generated fake data.
 */
function get_fake_data( string $type ): mixed {
	static $faker;

	if ( ! $faker ) {
		$faker = \Faker\Factory::create();
	}

	try {
		$data = $faker->$type();
	} catch ( \Exception $e ) {
		$data = new \WP_Error( 'invalid_faker_type', 'Invalid faker type.' );
	}

	return $data;
}

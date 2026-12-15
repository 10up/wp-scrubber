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
 * Apply_filters wrapper in case it's not defined
 *
 * @param non-empty-string $hook_name The name of the filter hook.
 * @param mixed            $value     The value to filter.
 * @param mixed            ...$args   Additional parameters to pass to the callback functions.
 * @return mixed The filtered value after all hooked functions are applied to it.
 */
function wp_scrubber_apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
	if ( function_exists( 'apply_filters' ) ) {
		return apply_filters( $hook_name, $value, ...$args );
	}

	return $value;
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

	while ( true ) {
		/** @var array<int, array{ID: string, user_login: string, user_email: string}>|null $users */
		$users = $wpdb->get_results( (string) $wpdb->prepare( 'SELECT ID, user_login, user_email FROM %i LIMIT 1000 OFFSET %d', $wpdb->users . '_temp', $offset ), 'ARRAY_A' );

		if ( empty( $users ) ) {
			break;
		}

		if ( 1000 <= $offset ) {
			usleep( 100 );
		}

		foreach ( $users as $user ) {
			$user_id    = (int) $user['ID'];
			$user_ids[] = $user_id;
			$dummy_user = $dummy_users[ $user_id % 1000 ];

			scrub_user( $user, $dummy_user, $allowed_domains, $allowed_emails );
		}

		$offset += 1000;
	}

	log( ' - Duplicating user meta table into temp table...', $logger );

	$wpdb->query( "CREATE TABLE {$wpdb->usermeta}_temp LIKE $wpdb->usermeta" );
	$wpdb->query( "INSERT INTO {$wpdb->usermeta}_temp SELECT * FROM $wpdb->usermeta" );

	// Just truncate user description and session tokens.
	$wpdb->query( "UPDATE {$wpdb->usermeta}_temp SET meta_value='' WHERE meta_key='description' OR meta_key='session_tokens'" );

	$user_ids_count = count( $user_ids );
	for ( $i = 0; $i < $user_ids_count; $i++ ) {
		if ( 1 < $i && 0 === $i % 1000 ) {
			usleep( 100 );
		}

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

	$scrub_user = true;

	if ( ! should_scrub_user( $user, $allowed_domains, $allowed_emails ) ) {
		return false;
	}

	/**
	 * Allow site owners to define their own user password ruleset.
	 * Otherwise, use the WordPress generated password.
	 * wp_generate_password() could potentially have performance
	 * issues on sites with a large user base.
	 */
	$password = wp_scrubber_apply_filters( 'wp_scrubber_scrubbed_password', false );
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

	// Check if the user is part of list of allowed email domains.
	/** @var string[] $allowed_email_domains */
	$allowed_email_domains = wp_scrubber_apply_filters( 'wp_scrubber_allowed_email_domains', $allowed_domains );

	foreach ( $allowed_email_domains as $domain ) {
		if ( str_contains( $user['user_email'], '@' . $domain ) ) {
			$scrub = false;
		}
	}

	// Check if the user has been specifically allowed.
	/** @var string[] $allowed_emails */
	$allowed_emails = wp_scrubber_apply_filters( 'wp_scrubber_allowed_emails', $allowed_emails );
	foreach ( $allowed_emails as $email ) {
		if ( $user['user_email'] === $email ) {
			$scrub = false;
		}
	}

	return (bool) wp_scrubber_apply_filters( 'wp_scrubber_should_scrub_user', $scrub, $user );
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

		$line = fgetcsv( $file );
		while ( false !== $line ) {

			$user = [
				'username'   => (string) $line[0],
				'first_name' => (string) $line[1],
				'last_name'  => (string) $line[2],
				'email'      => (string) $line[3],
			];

			$users[] = $user;

			$line = fgetcsv( $file );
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

	/** @var numeric-string[] $ids */
	$ids = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	return array_map( intval( ... ), $ids );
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

	/** @var numeric-string[] $ids */
	$ids = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, $post_type ) );

	return array_map( intval( ... ), $ids );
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

	$post_ids   = array_map( 'intval', $post_ids );
	$ids_string = implode( ',', $post_ids );

	$query = "SELECT *
		FROM wp_posts
		WHERE post_type = 'revision'
		AND post_parent IN ({$ids_string});";

	/** @var numeric-string[] $ids */
	$ids = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	return array_map( intval( ... ), $ids );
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

	/** @var numeric-string[] $ids */
	$ids = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT term_id FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $taxonomy ) );

	return array_map( intval( ... ), $ids );
}

/**
 * Get fake data based on the specified type.
 *
 * @param string $type The type of fake data to generate.
 *
 * @return mixed The generated fake data.
 */
function get_fake_data( string $type ): mixed {
	/** @var \Faker\Generator|null $faker */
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

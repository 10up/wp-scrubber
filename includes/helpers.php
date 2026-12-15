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
function get_database_size() {
	global $wpdb;

	$database_name = $wpdb->dbname;

	$result = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT table_schema AS 'Database',
			SUM(data_length + index_length) / 1024 / 1024 AS 'Size (MB)'
			FROM information_schema.TABLES
			WHERE table_schema = %s
			GROUP BY table_schema;",
			$database_name
		)
	);

	if ( ! empty( $result ) ) {
		// Round to an integer.
		return intval( $result[0]->{'Size (MB)'} );
	}

	return 0;
}

/**
 * Logging helper function
 *
 * @param mixed         $message Message to log
 * @param callable|null $logger Logging function
 */
function log( $message, $logger = null ) {
	if ( is_callable( $logger ) ) {
		$logger( $message );
	}
}

/**
 * Scrub comments
 *
 * Remove any comment data from the database.
 *
 * @param callable $logger Logging function
 * @param boolean  $replace_tables  Replace tables with temp ones
 */
function scrub_comments( $logger = null, $replace_tables = true ) {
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
 * @param array    $allowed_domains Allowed email domains
 * @param array    $allowed_emails  Allowed email addresses
 * @param callable $logger Logging function
 * @param boolean  $replace_tables  Replace user tables with temp ones
 * @return void
 */
function scrub_users( $allowed_domains = [], $allowed_emails = [], $logger = null, $replace_tables = true ) {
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
		$users = $wpdb->get_results( $wpdb->prepare( "SELECT ID, user_login, user_email FROM {$wpdb->users}_temp LIMIT 1000 OFFSET %d", $offset ), 'ARRAY_A' );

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
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta}_temp SET meta_value=%s WHERE meta_key='first_name' AND user_id=%d",
				$dummy_user['first_name'],
				(int) $user_id
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta}_temp SET meta_value=%s WHERE meta_key='last_name' AND user_id=%d",
				$dummy_user['last_name'],
				$user_id
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta}_temp SET meta_value=%s WHERE meta_key='nickname' AND user_id=%d",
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
	global $wpdb;

	if ( ! is_multisite() ) {
		scrub_site_options();
		return;
	}

	$wpdb->update( $wpdb->sitemeta, [ 'meta_value' => 'admin@example.com' ], [ 'meta_key' => 'admin_email' ] );
	$wpdb->query( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key IN ('network_admin_hash','new_admin_email')" );
	$wpdb->query( "TRUNCATE TABLE {$wpdb->registration_log}" );
	$wpdb->query( "TRUNCATE TABLE {$wpdb->signups}" );

	foreach ( $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" ) as $blog_id ) {
		switch_to_blog( $blog_id );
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
	global $wpdb;

	$wpdb->update( $wpdb->options, [ 'option_value' => 'admin@example.com' ], [ 'option_name' => 'admin_email' ] );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('new_admin_email','adminhash')" );
}

/**
 * Scrub the user data
 *
 * @param array $user User array from wpdb query.
 * @param array $dummy_user User array from dummy user csv.
 * @param array $allowed_domains Allowed email domains
 * @param array $allowed_emails  Allowed email addresses
 */
function scrub_user( $user, $dummy_user, $allowed_domains = [], $allowed_emails = [] ) {

	global $wpdb;

	if ( ! should_scrub_user( $user, $allowed_domains, $allowed_emails ) ) {
		return false;
	}

	/**
	 * Allow site owners to define their own user password ruleset.
	 * Otherwise, use the WordPress generated password.
	 * wp_generate_password() could potentially have performance
	 * issues on sites with a large user base.
	 */
	$password = apply_filters( 'wp_scrubber_scrubbed_password', false );
	if ( false === $password ) {
		$password = wp_hash_password( wp_generate_password() );
	}

	return $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->users}_temp SET user_pass=%s, user_email=%s, user_url='', user_activation_key='', user_login=%s, user_nicename=%s, display_name=%s WHERE ID=%d",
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
 * @param array $user User array from wpdb query.
 * @param array $allowed_domains Allowed email domains
 * @param array $allowed_emails  Allowed email addresses
 * @return boolean
 */
function should_scrub_user( $user, $allowed_domains = [], $allowed_emails = [] ) {

	$scrub = true;

	// Check if the user is part of list of allowed email domains.
	$allowed_email_domains = apply_filters( 'wp_scrubber_allowed_email_domains', $allowed_domains );

	foreach ( $allowed_email_domains as $domain ) {
		if ( str_contains( $user['user_email'], '@' . $domain ) ) {
			$scrub = false;
		}
	}

	// Check if the user has been specifically allowed.
	$allowed_emails = apply_filters( 'wp_scrubber_allowed_emails', $allowed_emails );
	foreach ( $allowed_emails as $email ) {
		if ( $user['user_email'] === $email ) {
			$scrub = false;
		}
	}

	return apply_filters( 'wp_scrubber_should_scrub_user', $scrub, $user );
}

/**
 * Build one row of the dry run report.
 *
 * @param string $table  Table name.
 * @param string $name   Column, meta key, option name or "*".
 * @param string $action Action the scrub would take.
 * @param int    $rows   Number of rows the scrub would touch.
 * @return array
 */
function get_plan_row( $table, $name, $action, $rows ) {
	return [
		'table'  => $table,
		'name'   => $name,
		'action' => $action,
		'rows'   => (int) $rows,
	];
}

/**
 * Count the rows in a table.
 *
 * @param string $table Table name.
 * @return int
 */
function count_table_rows( $table ) {
	global $wpdb;

	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Count the rows of a meta table with a given meta key.
 *
 * @param string $table    Meta table name.
 * @param string $meta_key Meta key.
 * @return int
 */
function count_meta_rows( $table, $meta_key ) {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE meta_key = %s", $meta_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Get what the default scrub would change, without changing anything.
 *
 * @param array $modes           Areas to scrub.
 * @param array $allowed_domains Allowed email domains.
 * @param array $allowed_emails  Allowed email addresses.
 * @return array Report rows.
 */
function get_default_plan( $modes, $allowed_domains = [], $allowed_emails = [] ) {
	global $wpdb;

	$plan = [];

	if ( in_array( 'users', $modes, true ) ) {
		$users = $wpdb->get_results( "SELECT ID, user_login, user_email FROM {$wpdb->users}", 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = 0;

		foreach ( $users as $user ) {
			if ( should_scrub_user( $user, $allowed_domains, $allowed_emails ) ) {
				++$count;
			}
		}

		$plan[] = get_plan_row( $wpdb->users, '*', 'replace', $count );

		foreach ( [ 'description', 'session_tokens' ] as $meta_key ) {
			$plan[] = get_plan_row( $wpdb->usermeta, $meta_key, 'remove', count_meta_rows( $wpdb->usermeta, $meta_key ) );
		}

		foreach ( [ 'first_name', 'last_name', 'nickname' ] as $meta_key ) {
			$plan[] = get_plan_row( $wpdb->usermeta, $meta_key, 'replace', count_meta_rows( $wpdb->usermeta, $meta_key ) );
		}
	}

	if ( in_array( 'comments', $modes, true ) ) {
		$plan[] = get_plan_row( $wpdb->comments, '*', 'truncate', count_table_rows( $wpdb->comments ) );
		$plan[] = get_plan_row( $wpdb->commentmeta, '*', 'truncate', count_table_rows( $wpdb->commentmeta ) );
	}

	return $plan;
}

/**
 * Get dummy users from csv file.
 *
 * @return array
 */
function get_dummy_users() {
	static $users = [];

	if ( empty( $users ) ) {
		// We use __DIR__ here because this file is loaded via Composer outside the context of plugin constants
		$file = fopen( __DIR__ . '/data/users.csv', 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$line = fgetcsv( $file, null, ',', '"', '\\' );
		while ( false !== $line ) {

			$user = [
				'username'   => $line[0],
				'first_name' => $line[1],
				'last_name'  => $line[2],
				'email'      => $line[3],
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
 * @return array An array of user IDs.
 */
function get_all_user_ids() {
	global $wpdb;

	$query = "SELECT ID
		FROM {$wpdb->users}";

	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	return $wpdb->get_col( $query );
}

/**
 * Retrieves an array of all post IDs of a given post type.
 *
 * @param string $post_type The post type to retrieve post IDs for.
 *
 * @return array An array of post IDs.
 */
function get_all_post_ids_of_post_type( $post_type ) {
	global $wpdb;

	$query = "SELECT ID
		FROM {$wpdb->posts}
		WHERE post_type = %s";

	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	return $wpdb->get_col( $wpdb->prepare( $query, $post_type ) );
}

/**
 * Retrieves an array of all revision IDs of a given post type.
 *
 * @param array $post_ids The post IDs to retrieve revision IDs for.
 *
 * @return array An array of revision IDs.
 */
function get_all_revision_ids_from_post_ids( $post_ids ) {
	global $wpdb;

	$post_ids   = array_map( 'intval', $post_ids );
	$ids_string = implode( ',', $post_ids );

	$query = "SELECT *
		FROM wp_posts
		WHERE post_type = 'revision'
		AND post_parent IN ({$ids_string});";

	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	return $wpdb->get_col( $query );
}

/**
 * Retrieves an array of all term IDs of a given taxonomy.
 *
 * @param string $taxonomy The taxonomy to retrieve term IDs for.
 *
 * @return array An array of term IDs.
 */
function get_all_term_ids_of_taxonomy( $taxonomy ) {
	global $wpdb;

	$query = "SELECT term_id
		FROM {$wpdb->term_taxonomy}
		WHERE taxonomy = %s";

	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	return $wpdb->get_col( $wpdb->prepare( $query, $taxonomy ) );
}

/**
 * Get fake data based on the specified type.
 *
 * @param string $type The type of fake data to generate.
 *
 * @return mixed The generated fake data.
 */
function get_fake_data( string $type ) {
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

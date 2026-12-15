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
 * Comment tables the default scrub truncates, as $wpdb properties.
 */
const COMMENT_TABLES = [ 'comments', 'commentmeta' ];

/**
 * User meta keys the default scrub sets to an empty string.
 */
const USER_META_CLEAR = [ 'description', 'session_tokens' ];

/**
 * User meta keys the default scrub deletes.
 */
const USER_META_DELETE = [ '_application_passwords', 'community-events-location', '_new_email' ];

/**
 * User meta keys the default scrub replaces, mapped to the dummy user field used as the new value.
 */
const USER_META_REPLACE = [
	'first_name' => 'first_name',
	'last_name'  => 'last_name',
	'nickname'   => 'first_name',
];

/**
 * Site options and network meta the default scrub replaces, with the new value.
 */
const ADMIN_EMAILS_REPLACE = [ 'admin_email' => 'admin@example.com' ];

/**
 * Site options the default scrub deletes.
 */
const SITE_OPTIONS_DELETE = [ 'new_admin_email', 'adminhash' ];

/**
 * Network meta keys the default scrub deletes.
 */
const NETWORK_META_DELETE = [ 'network_admin_hash', 'new_admin_email' ];

/**
 * Network tables the default scrub truncates, as $wpdb properties.
 */
const NETWORK_TABLES_TRUNCATE = [ 'registration_log', 'signups' ];

/**
 * Quote a list of fixed names for a SQL IN clause.
 *
 * @param array $names Names.
 * @return string
 */
function sql_in( $names ) {
	return "'" . implode( "','", $names ) . "'";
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

	$tables = array_map( fn( $table ) => $wpdb->$table, COMMENT_TABLES );

	// Drop tables if they exist.
	log( "Scrubbing comments on {$wpdb->comments}...", $logger );
	foreach ( $tables as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$table}_temp" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	foreach ( $tables as $table ) {
		log( " - Duplicating {$table} table into temp table...", $logger );
		$wpdb->query( "CREATE TABLE {$table}_temp LIKE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "INSERT INTO {$table}_temp SELECT * FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// TODO: We may want more sophisticated scrubbing of comments later, but right now we'll just truncate the tables.
	log( ' - Scrubbing comments table...', $logger );
	foreach ( $tables as $table ) {
		$wpdb->query( "TRUNCATE TABLE {$table}_temp" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	if ( $replace_tables ) {
		log( ' - Replacing comment tables with the scrubbed versions...', $logger );
		foreach ( $tables as $table ) {
			$wpdb->query( "DROP TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		foreach ( $tables as $table ) {
			$wpdb->query( "RENAME TABLE {$table}_temp TO {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}

/**
 * Read users in batches of 1,000.
 *
 * @param string $table Users table name.
 * @return \Generator Batches of users with ID, user_login, user_nicename and user_email.
 */
function get_user_batches( $table ) {
	global $wpdb;

	$last_id = 0;

	while ( true ) {
		$users = $wpdb->get_results( $wpdb->prepare( "SELECT ID, user_login, user_nicename, user_email FROM {$table} WHERE ID > %d ORDER BY ID LIMIT 1000", $last_id ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $users ) ) {
			return;
		}

		yield $users;

		$last_id = (int) end( $users )['ID'];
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

	$user_ids = [];
	$progress = null;

	if ( class_exists( 'WP_CLI' ) ) {
		$progress = \WP_CLI\Utils\make_progress_bar( 'Scrubbing users', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}_temp" ) );
	}

	foreach ( get_user_batches( "{$wpdb->users}_temp" ) as $users ) {
		foreach ( $users as $user ) {
			$user_id    = (int) $user['ID'];
			$user_ids[] = $user_id;
			$dummy_user = $dummy_users[ $user_id % 1000 ];

			scrub_user( $user, $dummy_user, $allowed_domains, $allowed_emails );

			if ( $progress ) {
				$progress->tick();
			}
		}
	}

	if ( $progress ) {
		$progress->finish();
	}

	log( ' - Duplicating user meta table into temp table...', $logger );

	$wpdb->query( "CREATE TABLE {$wpdb->usermeta}_temp LIKE $wpdb->usermeta" );
	$wpdb->query( "INSERT INTO {$wpdb->usermeta}_temp SELECT * FROM $wpdb->usermeta" );

	$wpdb->query( "UPDATE {$wpdb->usermeta}_temp SET meta_value='' WHERE meta_key IN (" . sql_in( USER_META_CLEAR ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( "DELETE FROM {$wpdb->usermeta}_temp WHERE meta_key IN (" . sql_in( USER_META_DELETE ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	$user_ids_count = count( $user_ids );
	$meta_progress  = null;

	if ( class_exists( 'WP_CLI' ) ) {
		$meta_progress = \WP_CLI\Utils\make_progress_bar( 'Scrubbing user meta', $user_ids_count );
	}

	for ( $i = 0; $i < $user_ids_count; $i++ ) {
		$user_id = $user_ids[ $i ];

		$dummy_user = $dummy_users[ $user_id % 1000 ];

		foreach ( USER_META_REPLACE as $meta_key => $dummy_field ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->usermeta}_temp SET meta_value=%s WHERE meta_key=%s AND user_id=%d",
					$dummy_user[ $dummy_field ],
					$meta_key,
					$user_id
				)
			);
		}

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

	foreach ( ADMIN_EMAILS_REPLACE as $meta_key => $value ) {
		$wpdb->update( $wpdb->sitemeta, [ 'meta_value' => $value ], [ 'meta_key' => $meta_key ] );
	}

	$wpdb->query( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key IN (" . sql_in( NETWORK_META_DELETE ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	foreach ( NETWORK_TABLES_TRUNCATE as $table ) {
		$wpdb->query( "TRUNCATE TABLE {$wpdb->$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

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

	foreach ( ADMIN_EMAILS_REPLACE as $option_name => $value ) {
		$wpdb->update( $wpdb->options, [ 'option_value' => $value ], [ 'option_name' => $option_name ] );
	}

	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN (" . sql_in( SITE_OPTIONS_DELETE ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * Get the new column values of a scrubbed user.
 *
 * @param array  $dummy_user User array from dummy user csv.
 * @param string $password   Hashed password.
 * @return array Values keyed by column of the users table.
 */
function get_scrubbed_user_data( $dummy_user, $password ) {
	return [
		'user_pass'           => $password,
		'user_email'          => $dummy_user['email'],
		'user_url'            => '',
		'user_activation_key' => '',
		'user_login'          => $dummy_user['username'],
		'user_nicename'       => $dummy_user['username'],
		'display_name'        => $dummy_user['first_name'] . ' ' . $dummy_user['last_name'],
	];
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

	return $wpdb->update( "{$wpdb->users}_temp", get_scrubbed_user_data( $dummy_user, $password ), [ 'ID' => $user['ID'] ] );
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
 * @param string         $table  Table name.
 * @param string         $name   Column, meta key, option name or "*".
 * @param string         $action Action the scrub would take.
 * @param int|false|null $rows Number of rows the scrub would touch, false when the count failed, or null when the rule cannot be checked.
 * @return array
 */
function get_plan_row( $table, $name, $action, $rows ) {
	return [
		'table'  => $table,
		'name'   => $name,
		'action' => $action,
		'rows'   => match ( $rows ) {
			null    => 'not checked',
			false   => 'error',
			default => (int) $rows,
		},
	];
}

/**
 * Count the rows of a table.
 *
 * @param string $table Table name.
 * @param string $where Optional SQL condition.
 * @return int|false Row count, or false when the query failed.
 */
function count_rows( $table, $where = '' ) {
	global $wpdb;

	$where = '' === $where ? '' : " WHERE {$where}";
	$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}{$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return empty( $wpdb->last_error ) ? (int) $count : false;
}

/**
 * Build one report row per name, counting the rows where a column holds that name.
 *
 * @param string $table  Table name.
 * @param string $column Column that holds the name.
 * @param array  $names  Meta keys or option names.
 * @param string $action Action the scrub would take.
 * @param string $where  Optional SQL condition every counted row must also match.
 * @return array
 */
function get_plan_rows( $table, $column, $names, $action, $where = '' ) {
	global $wpdb;

	$plan  = [];
	$where = '' === $where ? '' : " AND {$where}";

	foreach ( $names as $name ) {
		$plan[] = get_plan_row( $table, $name, $action, count_rows( $table, $wpdb->prepare( "{$column} = %s", $name ) . $where ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	return $plan;
}

/**
 * Get what the default scrub would change, without changing anything.
 *
 * @param array $modes           Areas to scrub.
 * @param array $allowed_domains Allowed email domains.
 * @param array $allowed_emails  Allowed email addresses.
 * @param bool  $verify          Count only the rows that still hold unscrubbed data.
 * @param mixed $user_data       The config user_data rules. On verify, the columns and meta keys they write are not checked here.
 * @return array Report rows.
 */
function get_default_plan( $modes, $allowed_domains = [], $allowed_emails = [], $verify = false, $user_data = null ) {
	global $wpdb;

	$plan = [];

	if ( in_array( 'users', $modes, true ) ) {
		$count       = 0;
		$dummy_users = get_dummy_users();
		$skip_fields = $verify ? array_column( $user_data->fields ?? [], 'name' ) : [];
		$skip_meta   = $verify ? array_column( $user_data->meta_fields ?? [], 'name' ) : [];
		$checks      = array_diff_key(
			[
				'user_email'    => 'email',
				'user_login'    => 'username',
				'user_nicename' => 'username',
			],
			array_flip( $skip_fields )
		);
		$check       = array_key_first( $checks ) ?? 'user_email';

		foreach ( get_user_batches( $wpdb->users ) as $users ) {
			foreach ( $users as $user ) {
				if ( should_scrub_user( $user, $allowed_domains, $allowed_emails ) && ( ! $verify || ( ! empty( $checks ) && $dummy_users[ $user['ID'] % 1000 ][ $checks[ $check ] ] !== $user[ $check ] ) ) ) {
					++$count;
				}
			}
		}

		$columns = $verify ? [ $check ] : array_keys( get_scrubbed_user_data( $dummy_users[0], '' ) );

		foreach ( $columns as $column ) {
			$plan[] = get_plan_row( $wpdb->users, $column, 'replace', $verify && empty( $checks ) ? null : $count );
		}

		$plan = array_merge(
			$plan,
			get_plan_rows( $wpdb->usermeta, 'meta_key', array_diff( USER_META_CLEAR, $skip_meta ), 'clear', $verify ? "meta_value <> ''" : '' ),
			get_plan_rows( $wpdb->usermeta, 'meta_key', USER_META_DELETE, 'delete' ),
			$verify ? get_user_meta_replace_check( $skip_meta ) : get_plan_rows( $wpdb->usermeta, 'meta_key', array_keys( USER_META_REPLACE ), 'replace' ),
			get_sensitive_data_plan( $verify )
		);
	}

	if ( in_array( 'comments', $modes, true ) ) {
		foreach ( COMMENT_TABLES as $table ) {
			$plan[] = get_plan_row( $wpdb->$table, '*', 'truncate', count_rows( $wpdb->$table ) );
		}
	}

	return $plan;
}

/**
 * Count the replaced user meta rows of existing users whose value is not the dummy value the scrub writes, reading 1,000 rows at a time.
 *
 * @param array $skip Meta keys not to check.
 * @return array Report rows.
 */
function get_user_meta_replace_check( $skip = [] ) {
	global $wpdb;

	$dummy_users = get_dummy_users();
	$plan        = [];

	foreach ( array_diff_key( USER_META_REPLACE, array_flip( $skip ) ) as $meta_key => $dummy_field ) {
		$count   = 0;
		$last_id = 0;

		while ( true ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT umeta_id, user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id IN (SELECT ID FROM {$wpdb->users}) AND umeta_id > %d ORDER BY umeta_id LIMIT 1000", $meta_key, $last_id ), 'ARRAY_A' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( empty( $rows ) ) {
				break;
			}

			$count  += count( array_filter( $rows, fn( $row ) => $dummy_users[ $row['user_id'] % 1000 ][ $dummy_field ] !== $row['meta_value'] ) );
			$last_id = (int) end( $rows )['umeta_id'];
		}

		$plan[] = get_plan_row( $wpdb->usermeta, $meta_key, 'replace', $count );
	}

	return $plan;
}

/**
 * Get the rows a table holds for the admin emails the default scrub replaces.
 *
 * @param string $table  Table name.
 * @param string $column Column that holds the option name or meta key.
 * @param string $value  Column that holds the value.
 * @param bool   $verify Count only the rows that do not hold the replacement yet.
 * @return array Report rows.
 */
function get_admin_emails_plan( $table, $column, $value, $verify ) {
	global $wpdb;

	$plan = [];

	foreach ( ADMIN_EMAILS_REPLACE as $name => $replacement ) {
		$plan = array_merge( $plan, get_plan_rows( $table, $column, [ $name ], 'replace', $verify ? $wpdb->prepare( "{$value} <> %s", $replacement ) : '' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	return $plan;
}

/**
 * Get what scrub_sensitive_data() would change, without changing anything.
 *
 * @param bool $verify Count only the rows that still hold unscrubbed data.
 * @return array Report rows.
 */
function get_sensitive_data_plan( $verify = false ) {
	global $wpdb;

	if ( ! is_multisite() ) {
		return get_site_options_plan( $verify );
	}

	$plan = array_merge(
		get_admin_emails_plan( $wpdb->sitemeta, 'meta_key', 'meta_value', $verify ),
		get_plan_rows( $wpdb->sitemeta, 'meta_key', NETWORK_META_DELETE, 'delete' )
	);

	foreach ( NETWORK_TABLES_TRUNCATE as $table ) {
		$plan[] = get_plan_row( $wpdb->$table, '*', 'truncate', count_rows( $wpdb->$table ) );
	}

	foreach ( $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" ) as $blog_id ) {
		switch_to_blog( $blog_id );
		$plan = array_merge( $plan, get_site_options_plan( $verify ) );
		restore_current_blog();
	}

	return $plan;
}

/**
 * Get what scrub_site_options() would change on the current site, without changing anything.
 *
 * @param bool $verify Count only the rows that still hold unscrubbed data.
 * @return array Report rows.
 */
function get_site_options_plan( $verify = false ) {
	global $wpdb;

	return array_merge(
		get_admin_emails_plan( $wpdb->options, 'option_name', 'option_value', $verify ),
		get_plan_rows( $wpdb->options, 'option_name', SITE_OPTIONS_DELETE, 'delete' )
	);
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

	$post_ids = array_map( 'intval', $post_ids );

	if ( empty( $post_ids ) ) {
		return [];
	}

	$ids_string = implode( ',', $post_ids );

	$query = "SELECT ID
		FROM {$wpdb->posts}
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

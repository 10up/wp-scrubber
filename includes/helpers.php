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
 * @param string[] $names Names.
 * @return string
 */
function sql_in( array $names ): string {
	return "'" . implode( "','", $names ) . "'";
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

	$tables = array_map( fn( string $table ): string => $wpdb->$table, COMMENT_TABLES );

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
 * @return \Generator<int, non-empty-list<array{ID: numeric-string, user_login: string, user_email: string}>> Batches of users with ID, user_login and user_email.
 */
function get_user_batches( string $table ): \Generator {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$last_id = 0;

	while ( true ) {
		/** @var list<array{ID: numeric-string, user_login: string, user_email: string}>|null $users */
		$users = $wpdb->get_results( (string) $wpdb->prepare( 'SELECT ID, user_login, user_email FROM %i WHERE ID > %d ORDER BY ID LIMIT 1000', $table, $last_id ), 'ARRAY_A' );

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
				(string) $wpdb->prepare(
					'UPDATE %i SET meta_value=%s WHERE meta_key=%s AND user_id=%d',
					$wpdb->usermeta . '_temp',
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
	/** @var \wpdb $wpdb */
	global $wpdb;

	if ( ! is_multisite() ) {
		scrub_site_options();
		return;
	}

	foreach ( ADMIN_EMAILS_REPLACE as $meta_key => $value ) {
		$wpdb->update( (string) $wpdb->sitemeta, [ 'meta_value' => $value ], [ 'meta_key' => $meta_key ] );
	}

	$wpdb->query( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key IN (" . sql_in( NETWORK_META_DELETE ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	foreach ( NETWORK_TABLES_TRUNCATE as $table ) {
		$wpdb->query( "TRUNCATE TABLE {$wpdb->$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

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

	foreach ( ADMIN_EMAILS_REPLACE as $option_name => $value ) {
		$wpdb->update( $wpdb->options, [ 'option_value' => $value ], [ 'option_name' => $option_name ] );
	}

	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN (" . sql_in( SITE_OPTIONS_DELETE ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * Get the new column values of a scrubbed user.
 *
 * @param array{username: string, first_name: string, last_name: string, email: string} $dummy_user User array from dummy user csv.
 * @param string                                                                        $password   Hashed password.
 * @return array<string, string> Values keyed by column of the users table.
 */
function get_scrubbed_user_data( array $dummy_user, string $password ): array {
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

	return $wpdb->update( "{$wpdb->users}_temp", get_scrubbed_user_data( $dummy_user, $password ), [ 'ID' => $user['ID'] ] );
}

/**
 * Trim, lowercase and drop empty values from an allowed domains or emails list.
 *
 * @param string[] $values Allowed domains or emails.
 * @return string[]
 */
function normalize_allowed_list( array $values ): array {
	$values = array_map(
		static fn( $value ): string => ltrim( strtolower( trim( (string) $value ) ), '@' ),
		$values
	);

	return array_values( array_filter( $values, static fn( string $value ): bool => '' !== $value ) );
}

/**
 * Add conditions to check whether a user should be scrubbed or not.
 *
 * @param array{user_login: string, user_email: string} $user            User array from wpdb query.
 * @param string[]                                      $allowed_domains Allowed email domains
 * @param string[]                                      $allowed_emails  Allowed email addresses
 * @return boolean
 */
function should_scrub_user( array $user, array $allowed_domains = [], array $allowed_emails = [] ): bool {

	/**
	 * Filters the email domains whose users are not scrubbed.
	 *
	 * @param string[] $allowed_domains Allowed email domains.
	 */
	$allowed_email_domains = normalize_allowed_list( apply_filters( 'wp_scrubber_allowed_email_domains', $allowed_domains ) );

	/**
	 * Filters the email addresses whose users are not scrubbed.
	 *
	 * @param string[] $allowed_emails Allowed email addresses.
	 */
	$allowed_emails = normalize_allowed_list( apply_filters( 'wp_scrubber_allowed_emails', $allowed_emails ) );

	$email  = strtolower( trim( $user['user_email'] ) );
	$at     = strrpos( $email, '@' );
	$domain = false === $at ? '' : substr( $email, $at + 1 );
	$scrub  = ! in_array( $email, $allowed_emails, true ) && ( '' === $domain || ! in_array( $domain, $allowed_email_domains, true ) );

	/**
	 * Filters whether a user is scrubbed.
	 *
	 * @param bool                                          $scrub Whether to scrub the user.
	 * @param array{user_login: string, user_email: string} $user  User row.
	 */
	return apply_filters( 'wp_scrubber_should_scrub_user', $scrub, $user );
}

/**
 * Build one row of the dry run report.
 *
 * @param string         $table  Table name.
 * @param string         $name   Column, meta key, option name or "*".
 * @param string         $action Action the scrub would take.
 * @param int|false|null $rows Number of rows the scrub would touch, false when the count failed, or null when the rule cannot be checked.
 * @return array{table: string, name: string, action: string, rows: int|'error'|'not checked'}
 */
function get_plan_row( string $table, string $name, string $action, int|false|null $rows ): array {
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
function count_rows( string $table, string $where = '' ): int|false {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$where = '' === $where ? '' : " WHERE {$where}";
	$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}{$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return empty( $wpdb->last_error ) ? (int) $count : false;
}

/**
 * Build one report row per name, counting the rows where a column holds that name.
 *
 * @param string   $table  Table name.
 * @param string   $column Column that holds the name.
 * @param string[] $names  Meta keys or option names.
 * @param string   $action Action the scrub would take.
 * @param string   $where  Optional SQL condition every counted row must also match.
 * @return list<array{table: string, name: string, action: string, rows: int|'error'|'not checked'}>
 */
function get_plan_rows( string $table, string $column, array $names, string $action, string $where = '' ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$plan  = [];
	$where = '' === $where ? '' : " AND {$where}";

	foreach ( $names as $name ) {
		$plan[] = get_plan_row( $table, $name, $action, count_rows( $table, (string) $wpdb->prepare( '%i = %s', $column, $name ) . $where ) );
	}

	return $plan;
}

/**
 * Get what the default scrub would change, without changing anything.
 *
 * @param string[]    $modes           Areas to scrub.
 * @param string[]    $allowed_domains Allowed email domains.
 * @param string[]    $allowed_emails  Allowed email addresses.
 * @param bool        $verify          Count only the rows that still hold unscrubbed data.
 * @param object|null $user_data       The config user_data rules. On verify, the columns and meta keys they write are not checked here.
 * @phpstan-param object{fields?: list<object{name: string}>, meta_fields?: list<object{name: string}>}|null $user_data
 * @param string[]    $skip_options    The option names the config options rules write. On verify, they are not checked here.
 * @return list<array{table: string, name: string, action: string, rows: int|'error'|'not checked'}> Report rows.
 */
function get_default_plan( array $modes, array $allowed_domains = [], array $allowed_emails = [], bool $verify = false, ?object $user_data = null, array $skip_options = [] ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$plan = [];

	if ( in_array( 'users', $modes, true ) ) {
		$count       = 0;
		$dummy_users = get_dummy_users();
		$skip_fields = $verify ? array_column( $user_data->fields ?? [], 'name' ) : [];
		$skip_meta   = $verify ? array_column( $user_data->meta_fields ?? [], 'name' ) : [];
		$skip_email  = in_array( 'user_email', $skip_fields, true );

		foreach ( get_user_batches( $wpdb->users ) as $users ) {
			foreach ( $users as $user ) {
				if ( should_scrub_user( $user, $allowed_domains, $allowed_emails ) && ( ! $verify || $dummy_users[ $user['ID'] % 1000 ]['email'] !== $user['user_email'] ) ) {
					++$count;
				}
			}
		}

		$columns = $verify ? [ 'user_email' ] : array_keys( get_scrubbed_user_data( $dummy_users[0], '' ) );

		foreach ( $columns as $column ) {
			$plan[] = get_plan_row( $wpdb->users, $column, 'replace', $skip_email ? null : $count );
		}

		$plan = array_merge(
			$plan,
			get_plan_rows( $wpdb->usermeta, 'meta_key', array_diff( USER_META_CLEAR, $skip_meta ), 'clear', $verify ? "meta_value <> ''" : '' ),
			get_plan_rows( $wpdb->usermeta, 'meta_key', USER_META_DELETE, 'delete' ),
			$verify ? get_user_meta_replace_check( $skip_meta ) : get_plan_rows( $wpdb->usermeta, 'meta_key', array_keys( USER_META_REPLACE ), 'replace' ),
			get_sensitive_data_plan( $verify, $verify ? $skip_options : [] )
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
 * @param string[] $skip Meta keys not to check.
 * @return list<array{table: string, name: string, action: string, rows: int|'error'|'not checked'}> Report rows.
 */
function get_user_meta_replace_check( array $skip = [] ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$dummy_users = get_dummy_users();
	$plan        = [];

	foreach ( array_diff_key( USER_META_REPLACE, array_flip( $skip ) ) as $meta_key => $dummy_field ) {
		$count   = 0;
		$last_id = 0;

		while ( true ) {
			/** @var list<array{umeta_id: numeric-string, user_id: numeric-string, meta_value: string|null}>|null $rows */
			$rows = $wpdb->get_results( (string) $wpdb->prepare( 'SELECT umeta_id, user_id, meta_value FROM %i WHERE meta_key = %s AND user_id IN (SELECT ID FROM %i) AND umeta_id > %d ORDER BY umeta_id LIMIT 1000', $wpdb->usermeta, $meta_key, $wpdb->users, $last_id ), 'ARRAY_A' );

			if ( empty( $rows ) ) {
				break;
			}

			$count  += count( array_filter( $rows, fn( array $row ): bool => $dummy_users[ $row['user_id'] % 1000 ][ $dummy_field ] !== $row['meta_value'] ) );
			$last_id = (int) end( $rows )['umeta_id'];
		}

		$plan[] = get_plan_row( $wpdb->usermeta, $meta_key, 'replace', $count );
	}

	return $plan;
}

/**
 * Get the rows a table holds for the admin emails the default scrub replaces.
 *
 * @param string   $table  Table name.
 * @param string   $column Column that holds the option name or meta key.
 * @param string   $value  Column that holds the value.
 * @param bool     $verify Count only the rows that do not hold the replacement yet.
 * @param string[] $skip Names to leave out.
 * @return list<array{table: string, name: string, action: string, rows: int|'error'|'not checked'}> Report rows.
 */
function get_admin_emails_plan( string $table, string $column, string $value, bool $verify, array $skip = [] ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	$plan = [];

	foreach ( array_diff_key( ADMIN_EMAILS_REPLACE, array_flip( $skip ) ) as $name => $replacement ) {
		$plan = array_merge( $plan, get_plan_rows( $table, $column, [ $name ], 'replace', $verify ? (string) $wpdb->prepare( '%i <> %s', $value, $replacement ) : '' ) );
	}

	return $plan;
}

/**
 * Get what scrub_sensitive_data() would change, without changing anything.
 *
 * @param bool     $verify Count only the rows that still hold unscrubbed data.
 * @param string[] $skip   Option names to leave out of the site options. The network meta is always checked.
 * @return list<array{table: string, name: string, action: string, rows: int|'error'|'not checked'}> Report rows.
 */
function get_sensitive_data_plan( bool $verify = false, array $skip = [] ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	if ( ! is_multisite() ) {
		return get_site_options_plan( $verify, $skip );
	}

	$plan = array_merge(
		get_admin_emails_plan( (string) $wpdb->sitemeta, 'meta_key', 'meta_value', $verify ),
		get_plan_rows( (string) $wpdb->sitemeta, 'meta_key', NETWORK_META_DELETE, 'delete' )
	);

	foreach ( NETWORK_TABLES_TRUNCATE as $table ) {
		$plan[] = get_plan_row( (string) $wpdb->$table, '*', 'truncate', count_rows( (string) $wpdb->$table ) );
	}

	foreach ( array_filter( $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" ), 'is_numeric' ) as $blog_id ) {
		switch_to_blog( (int) $blog_id );
		$plan = array_merge( $plan, get_site_options_plan( $verify, $skip ) );
		restore_current_blog();
	}

	return $plan;
}

/**
 * Get what scrub_site_options() would change on the current site, without changing anything.
 *
 * @param bool     $verify Count only the rows that still hold unscrubbed data.
 * @param string[] $skip   Option names to leave out.
 * @return list<array{table: string, name: string, action: string, rows: int|'error'|'not checked'}> Report rows.
 */
function get_site_options_plan( bool $verify = false, array $skip = [] ): array {
	/** @var \wpdb $wpdb */
	global $wpdb;

	return array_merge(
		get_admin_emails_plan( $wpdb->options, 'option_name', 'option_value', $verify, $skip ),
		get_plan_rows( $wpdb->options, 'option_name', array_diff( SITE_OPTIONS_DELETE, $skip ), 'delete' )
	);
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
	} catch ( \Throwable $e ) {
		$data = new \WP_Error( 'invalid_faker_type', 'Invalid faker type.' );
	}

	return $data;
}

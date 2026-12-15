<?php
/**
 * JSONScrubber class file
 *
 * @package TenUpWPScrubber
 */

namespace TenUpWPScrubber;

use WP_CLI;

/**
 * Class JSONScrubber
 * Handles scrubbing for the JSON config.
 *
 * @phpstan-type Field object{name: string, action: string, value?: mixed, faker_type?: string, fields?: list<string>}
 * @phpstan-type ObjectConfig object{name: string, action?: string, fields?: list<Field>, meta_fields?: list<Field>}
 * @phpstan-type TableConfig object{name: string, primary_key: string, columns: list<Field>}
 * @phpstan-type Config \stdClass&object{user_data?: ObjectConfig, post_types?: list<ObjectConfig>, taxonomies?: list<ObjectConfig>, options?: list<Field>, custom_tables?: list<TableConfig>, truncate_tables?: list<string>}
 */
class JSONScrubber {

	/**
	 * JSON config.
	 *
	 * @var Config
	 */
	protected object $config;

	/**
	 * Show errors.
	 *
	 * @var bool
	 */
	protected bool $show_errors;

	/**
	 * Constructor.
	 *
	 * @param object $config      JSON config.
	 * @phpstan-param Config $config
	 * @param bool   $show_errors Show DB errors.
	 */
	public function __construct( object $config, bool $show_errors = true ) {
		$this->config      = $config;
		$this->show_errors = $show_errors;
	}

	/**
	 * Scrub user data.
	 */
	public function scrub_users(): void {
		if ( empty( $this->config->user_data ) ) {
			return;
		}

		$user_ids = Helpers\get_all_user_ids();
		$progress = \WP_CLI\Utils\make_progress_bar( 'Scrubbing user data', count( $user_ids ) );

		foreach ( $user_ids as $user_id ) {
			$scrub = $this->scrub_object_by_type( $user_id, $this->config->user_data, 'user' );

			if ( $this->show_errors && ( false === $scrub || is_wp_error( $scrub ) ) ) {
				WP_CLI::error( "Unable to scrub user ID: {$user_id}" );
			}

			$progress->tick();
		}

		$progress->finish();
	}

	/**
	 * Scrub post types.
	 */
	public function scrub_post_types(): void {
		if ( empty( $this->config->post_types ) ) {
			return;
		}

		foreach ( $this->config->post_types as $post_type ) {
			if ( isset( $post_type->action ) && 'delete' === $post_type->action ) {
				$this->delete_posts_of_post_type( $post_type->name );
				continue;
			}

			$post_ids = Helpers\get_all_post_ids_of_post_type( $post_type->name );
			$progress = \WP_CLI\Utils\make_progress_bar( "Scrubbing {$post_type->name} posts", count( $post_ids ) );

			foreach ( $post_ids as $post_id ) {
				$scrub = $this->scrub_object_by_type( $post_id, $post_type, 'post' );

				if ( $this->show_errors && ( false === $scrub || is_wp_error( $scrub ) ) ) {
					WP_CLI::error( "Unable to scrub post ID: {$post_id}" );
				}

				$progress->tick();
			}

			$progress->finish();

			$revision_ids = Helpers\get_all_revision_ids_from_post_ids( $post_ids );
			$progress     = \WP_CLI\Utils\make_progress_bar( "Scrubbing {$post_type->name} revisions", count( $revision_ids ) );

			foreach ( $revision_ids as $revision_id ) {
				$scrub = $this->scrub_object_by_type( $revision_id, $post_type, 'revision' );

				if ( $this->show_errors && ( false === $scrub || is_wp_error( $scrub ) ) ) {
					WP_CLI::error( "Unable to scrub revision ID: {$revision_id}" );
				}

				$progress->tick();
			}

			$progress->finish();
		}
	}

	/**
	 * Delete every post of a post type with SQL, in batches.
	 *
	 * @param string $post_type The post type.
	 */
	protected function delete_posts_of_post_type( string $post_type ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( ! post_type_exists( $post_type ) ) {
			WP_CLI::warning( "Post type {$post_type} is not registered. Its posts are deleted, but their term relationships are kept and term counts are not updated." );
		}

		$total      = (int) $wpdb->get_var( (string) $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, $post_type ) );
		$progress   = \WP_CLI\Utils\make_progress_bar( "Deleting {$post_type} posts", $total );
		$taxonomies = get_object_taxonomies( $post_type );
		$terms      = [];
		$last_id    = 0;

		while ( true ) {
			$post_ids = array_map( intval( ... ), array_filter( $wpdb->get_col( (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT 1000', $wpdb->posts, $post_type, $last_id ) ), 'is_numeric' ) );

			if ( empty( $post_ids ) ) {
				break;
			}

			if ( 0 < $last_id ) {
				usleep( 100 );
			}

			$last_id = end( $post_ids );
			$post_in = implode( ',', $post_ids );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$revision_ids = array_map( intval( ... ), array_filter( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent IN ({$post_in})" ), 'is_numeric' ) );
			$ids          = array_merge( $post_ids, $revision_ids );
			$ids_in       = implode( ',', $ids );
			$tt_ids       = [];

			if ( ! empty( $taxonomies ) ) {
				$obj_in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$tax_in = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

				/** @var list<object{term_taxonomy_id: numeric-string, taxonomy: string}>|null $rows */
				$rows = $wpdb->get_results( (string) $wpdb->prepare( "SELECT DISTINCT tt.term_taxonomy_id, tt.taxonomy FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ({$obj_in}) AND tt.taxonomy IN ({$tax_in})", $wpdb->term_relationships, $wpdb->term_taxonomy, ...$ids, ...$taxonomies ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

				foreach ( $rows ?? [] as $row ) {
					$tt_id                             = (int) $row->term_taxonomy_id;
					$tt_ids[]                          = $tt_id;
					$terms[ $row->taxonomy ][ $tt_id ] = $tt_id;
				}
			}

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$results = [
				$wpdb->query( "UPDATE {$wpdb->posts} SET post_parent = 0 WHERE post_type = 'attachment' AND post_parent IN ({$post_in})" ),
				$wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN (SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$ids_in}))" ),
				$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_post_ID IN ({$ids_in})" ),
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$ids_in})" ),
			];

			if ( ! empty( $tt_ids ) ) {
				$results[] = $wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$ids_in}) AND term_taxonomy_id IN (" . implode( ',', $tt_ids ) . ')' );
			}

			$results[] = $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$ids_in})" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

			if ( $this->show_errors && in_array( false, $results, true ) ) {
				WP_CLI::error( "Unable to delete {$post_type} posts." );
			}

			$progress->tick( count( $post_ids ) );
		}

		$this->recount_terms( $terms );

		$progress->finish();
	}

	/**
	 * Recount terms with SQL, like _update_post_term_count() but without hooks.
	 *
	 * @param array<string, array<int, int>> $terms Term taxonomy IDs, keyed by taxonomy.
	 */
	protected function recount_terms( array $terms ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		foreach ( $terms as $taxonomy => $tt_ids ) {
			$taxonomy_object = get_taxonomy( $taxonomy );
			$object_types    = [];

			if ( ! $taxonomy_object ) {
				continue;
			}

			foreach ( (array) $taxonomy_object->object_type as $object_type ) {
				$object_types[] = explode( ':', $object_type )[0];
			}

			$object_types = array_values( array_unique( $object_types ) );
			$post_types   = array_values( array_diff( $object_types, [ 'attachment' ] ) );
			$counts       = [];

			if ( '_update_generic_term_count' === $taxonomy_object->update_count_callback || count( array_filter( $object_types, 'post_type_exists' ) ) !== count( $object_types ) ) {
				$counts[] = "SELECT COUNT(*) FROM {$wpdb->term_relationships} tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id";

			} else {
				if ( ! empty( $post_types ) ) {
					$types_in = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					$counts[] = (string) $wpdb->prepare( "SELECT COUNT(*) FROM %i tr INNER JOIN %i p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = tt.term_taxonomy_id AND p.post_status = 'publish' AND p.post_type IN ({$types_in})", $wpdb->term_relationships, $wpdb->posts, ...$post_types );
				}

				if ( in_array( 'attachment', $object_types, true ) ) {
					$counts[] = "SELECT COUNT(*) FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tr.term_taxonomy_id = tt.term_taxonomy_id AND p.post_type = 'attachment' AND ( p.post_status = 'publish' OR ( p.post_status = 'inherit' AND p.post_parent > 0 AND ( SELECT p2.post_status FROM {$wpdb->posts} p2 WHERE p2.ID = p.post_parent ) = 'publish' ) )";
				}
			}

			$count_sql = '(' . implode( ') + (', $counts ) . ')';

			foreach ( array_chunk( array_values( $tt_ids ), 1000 ) as $chunk ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "UPDATE {$wpdb->term_taxonomy} tt SET tt.count = {$count_sql} WHERE tt.term_taxonomy_id IN (" . implode( ',', $chunk ) . ')' );
			}
		}
	}

	/**
	 * Scrub taxonomies.
	 */
	public function scrub_taxonomies(): void {
		if ( empty( $this->config->taxonomies ) ) {
			return;
		}

		foreach ( $this->config->taxonomies as $taxonomy ) {
			$term_ids = Helpers\get_all_term_ids_of_taxonomy( $taxonomy->name );
			$progress = \WP_CLI\Utils\make_progress_bar( "Scrubbing {$taxonomy->name} terms", count( $term_ids ) );

			foreach ( $term_ids as $term_id ) {
				$scrub = $this->scrub_object_by_type( $term_id, $taxonomy, 'term' );

				if ( $this->show_errors && ( false === $scrub || is_wp_error( $scrub ) ) ) {
					WP_CLI::error( "Unable to scrub term ID: {$term_id}" );
				}

				$progress->tick();
			}

			$progress->finish();
		}
	}

	/**
	 * Scrub options.
	 */
	public function scrub_options(): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( empty( $this->config->options ) ) {
			return;
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Scrubbing options', count( $this->config->options ) );

		foreach ( $this->config->options as $option ) {
			foreach ( $this->get_option_names( $option->name ) as $option_name ) {
				if ( 'clear_fields' === $option->action ) {
					$this->clear_option_fields( $option_name, $option->fields ?? [] );

				} elseif ( 'remove' === $option->action ) {
					$wpdb->delete( $wpdb->options, [ 'option_name' => $option_name ] );

				} else {
					$wpdb->update(
						$wpdb->options,
						[ 'option_value' => $this->get_field_data_by_action( $option ) ],
						[ 'option_name' => $option_name ]
					);
				}
			}

			$progress->tick();
		}

		$progress->finish();
	}

	/**
	 * Get the option names that match a rule name.
	 *
	 * A name that contains `%` is a LIKE pattern where `%` is the only wildcard. Any other name matches itself.
	 *
	 * @param string $name Option name or pattern.
	 *
	 * @return string[] Option names.
	 */
	protected function get_option_names( string $name ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( false === strpos( $name, '%' ) ) {
			return [ $name ];
		}

		$like = implode( '%', array_map( [ $wpdb, 'esc_like' ], explode( '%', $name ) ) );

		return array_filter( $wpdb->get_col( (string) $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $like ) ), 'is_string' );
	}

	/**
	 * Clear fields inside a serialized or JSON option value and keep the rest.
	 *
	 * @param string   $option_name Option name.
	 * @param string[] $fields      Keys to set to an empty string at any depth.
	 */
	protected function clear_option_fields( string $option_name, array $fields ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$value = $wpdb->get_var( (string) $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option_name ) );

		if ( ! is_string( $value ) ) {
			return;
		}

		$serialized = is_serialized( $value );
		$data       = $serialized ? unserialize( $value, [ 'allowed_classes' => [ 'stdClass' ] ] ) : json_decode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		if ( $data instanceof \__PHP_Incomplete_Class ) {
			$this->warn_unreadable_objects( $option_name );

			return;
		}

		if ( ! is_array( $data ) && ! $data instanceof \stdClass ) {
			return;
		}

		$changed    = false;
		$incomplete = false;
		$data       = $this->clear_fields( $data, $fields, $changed, $incomplete );

		if ( $incomplete ) {
			$this->warn_unreadable_objects( $option_name );
		}

		if ( ! $changed ) {
			return;
		}

		$wpdb->update(
			$wpdb->options,
			[ 'option_value' => $serialized ? serialize( $data ) : wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) ], // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			[ 'option_name' => $option_name ]
		);
	}

	/**
	 * Warn that an option holds objects that clear_fields cannot read.
	 *
	 * @param string $option_name Option name.
	 */
	protected function warn_unreadable_objects( string $option_name ): void {
		WP_CLI::warning( "Option {$option_name} contains objects that clear_fields cannot read. Keys inside them were not cleared." );
	}

	/**
	 * Set matching keys to an empty string at any depth.
	 *
	 * @param array<mixed>|\stdClass $data       Decoded value.
	 * @param string[]               $fields     Keys to clear.
	 * @param bool                   $changed    Set to true when a value changed.
	 * @param bool                   $incomplete Set to true when an unreadable object was skipped.
	 *
	 * @return array<mixed>|\stdClass
	 */
	protected function clear_fields( array|\stdClass $data, array $fields, bool &$changed = false, bool &$incomplete = false ): array|\stdClass {
		foreach ( is_array( $data ) ? $data : get_object_vars( $data ) as $key => $value ) {
			if ( in_array( (string) $key, $fields, true ) ) {
				if ( '' === $value ) {
					continue;
				}

				$value   = '';
				$changed = true;
			} elseif ( is_array( $value ) || $value instanceof \stdClass ) {
				$value = $this->clear_fields( $value, $fields, $changed, $incomplete );
			} else {
				if ( $value instanceof \__PHP_Incomplete_Class ) {
					$incomplete = true;
				}

				continue;
			}

			if ( is_array( $data ) ) {
				$data[ $key ] = $value;
			} else {
				$data->$key = $value;
			}
		}

		return $data;
	}

	/**
	 * Scrub custom tables.
	 */
	public function scrub_custom_tables(): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( empty( $this->config->custom_tables ) ) {
			return;
		}

		foreach ( $this->config->custom_tables as $table ) {
			$name = $table->name;

			// For multisite, replace the table prefix, otherwise we need to list all tables for all sites and that's a pain.
			if ( str_starts_with( $name, 'wp_' ) ) {
				$name = (string) preg_replace( '/^wp_/', $wpdb->prefix, $name );
			}

			$pk       = $table->primary_key;
			$query    = "SELECT {$pk} FROM {$name}";
			$ids      = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$progress = \WP_CLI\Utils\make_progress_bar( "Scrubbing {$name} table", count( $ids ) );

			foreach ( $ids as $id ) {
				$new_data = [];

				foreach ( $table->columns as $field ) {
					$new_data[ $field->name ] = $this->get_field_data_by_action( $field );
				}

				$wpdb->update( $name, $new_data, [ $pk => $id ] );

				$progress->tick();
			}

			$progress->finish();
		}
	}

	/**
	 * Truncate tables.
	 */
	public function truncate_tables(): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( empty( $this->config->truncate_tables ) ) {
			return;
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Truncating tables', count( $this->config->truncate_tables ) );

		foreach ( $this->config->truncate_tables as $table ) {
			// For multisite, replace the table prefix, otherwise we need to list all tables for all sites and that's a pain.
			if ( str_starts_with( $table, 'wp_' ) ) {
				$table = preg_replace( '/^wp_/', $wpdb->prefix, $table );
			}

			$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$progress->tick();
		}

		$progress->finish();
	}

	/**
	 * Scrubs an object by type.
	 *
	 * @param int    $object_id     The ID of the object to scrub.
	 * @param object $object_config The configuration object for the object.
	 * @param string $object_type   The type of the object. Defaults to 'post'.
	 *
	 * TODO: add error messages instead of false returns
	 *
	 * @phpstan-param ObjectConfig $object_config
	 *
	 * @return bool|\WP_Error The result of the scrub operation. True on success, false or WP_Error on failure.
	 */
	protected function scrub_object_by_type( int $object_id, object $object_config, string $object_type ): bool|\WP_Error {
		/** @var \wpdb $wpdb */
		global $wpdb;

		switch ( $object_type ) {
			case 'user':
				$table = $wpdb->users;
				$pk    = 'ID';
				break;

			case 'term':
				$table = $wpdb->terms;
				$pk    = 'term_id';
				break;

			case 'revision':
			case 'post':
			default:
				$table = $wpdb->posts;
				$pk    = 'ID';
				break;
		}

		if ( ! empty( $object_config->fields ) ) {
			$new_data = [];

			foreach ( $object_config->fields as $field ) {
				$new_value = $this->get_field_data_by_action( $field );

				if ( is_wp_error( $new_value ) ) {
					return $new_value;
				}

				if ( 'term' === $object_type && 'description' === $field->name ) {
					$wpdb->update(
						$wpdb->term_taxonomy,
						[ 'description' => $new_value ],
						[
							'term_id'  => $object_id,
							'taxonomy' => $object_config->name,
						]
					);

				} else {
					$new_data[ $field->name ] = $new_value;
				}
			}

			$wpdb->update( $table, $new_data, [ $pk => $object_id ] );
		}

		if ( 'revision' !== $object_type && ! empty( $object_config->meta_fields ) ) {

			foreach ( $object_config->meta_fields as $meta_field ) {
				$result = $this->scrub_meta_field( $object_id, $meta_field, $object_type );

				if ( false === $result || is_wp_error( $result ) ) {
					return $result;
				}
			}
		}

		return true;
	}

	/**
	 * Scrub the meta field.
	 *
	 * @param int    $object_id    The object ID.
	 * @param object $field_config The field configuration object.
	 * @param string $object_type  The object type.
	 *
	 * @phpstan-param Field $field_config
	 *
	 * @return bool|\WP_Error The result of the scrub operation. True on success, false or WP_Error on failure.
	 */
	protected function scrub_meta_field( int $object_id, object $field_config, string $object_type ): bool|\WP_Error {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$meta_key = $field_config->name;

		switch ( $object_type ) {
			case 'user':
				$table      = $wpdb->usermeta;
				$object_key = 'user_id';
				break;

			case 'term':
				$table      = $wpdb->termmeta;
				$object_key = 'term_id';
				break;

			case 'post':
			default:
				$table      = $wpdb->postmeta;
				$object_key = 'post_id';
				break;
		}

		if ( 'remove' === $field_config->action ) {
			return false !== $wpdb->delete(
				$table,
				[
					$object_key => $object_id,
					'meta_key'  => $meta_key,
				]
			);

		} else {
			$meta_value = $this->get_field_data_by_action( $field_config );

			if ( is_wp_error( $meta_value ) ) {
				return $meta_value;
			}

			return false !== $wpdb->update(
				$table,
				[ 'meta_value' => $meta_value ],
				[
					$object_key => $object_id,
					'meta_key'  => $meta_key,
				]
			);
		}
	}

	/**
	 * Retrieves the data for a given field based on its action.
	 *
	 * @param object $field The field object.
	 *
	 * @phpstan-param Field $field
	 *
	 * @return mixed The data for the field.
	 */
	protected function get_field_data_by_action( object $field ): mixed {
		$data = null;

		switch ( $field->action ) {
			case 'remove':
				$data = '';
				break;

			case 'replace':
				$data = $field->value ?? null;
				break;

			case 'faker':
				$data = Helpers\get_fake_data( $field->faker_type ?? '' );
				break;
		}

		return $data;
	}
}

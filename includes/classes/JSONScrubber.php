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
 * @phpstan-type PlanRow array{table: string, name: string, action: string, rows: int|'error'|'not checked'}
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
	 * Count the rows each rule would change instead of changing them.
	 *
	 * @var bool
	 */
	protected bool $dry_run;

	/**
	 * Count only the rows that still hold unscrubbed data, and write nothing.
	 *
	 * @var bool
	 */
	protected bool $verify;

	/**
	 * Dry run report rows.
	 *
	 * @var list<PlanRow>
	 */
	protected array $plan = [];

	/**
	 * Constructor.
	 *
	 * @param object $config      JSON config.
	 * @phpstan-param Config $config
	 * @param bool   $show_errors Show DB errors.
	 * @param bool   $dry_run     Count the rows each rule would change instead of changing them.
	 * @param bool   $verify      Count only the rows that still hold unscrubbed data, and write nothing.
	 */
	public function __construct( object $config, bool $show_errors = true, bool $dry_run = false, bool $verify = false ) {
		$this->config      = $config;
		$this->show_errors = $show_errors;
		$this->dry_run     = $dry_run || $verify;
		$this->verify      = $verify;
	}

	/**
	 * Get the dry run report rows.
	 *
	 * @return list<PlanRow> Report rows with table, name, action and rows.
	 */
	public function get_plan(): array {
		return $this->plan;
	}

	/**
	 * Scrub user data.
	 */
	public function scrub_users(): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( empty( $this->config->user_data ) ) {
			return;
		}

		if ( $this->dry_run ) {
			$this->plan_object( $this->config->user_data, 'user', "SELECT ID FROM {$wpdb->users}" );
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
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( empty( $this->config->post_types ) ) {
			return;
		}

		foreach ( $this->config->post_types as $post_type ) {
			if ( isset( $post_type->action ) && 'delete' === $post_type->action && $this->verify ) {
				$this->plan[] = Helpers\get_plan_row( $wpdb->posts, $post_type->name, 'delete', Helpers\count_rows( $wpdb->posts, (string) $wpdb->prepare( 'post_type = %s', $post_type->name ) ) );
				continue;
			}

			if ( isset( $post_type->action ) && 'delete' === $post_type->action ) {
				$this->delete_posts_of_post_type( $post_type->name );
				continue;
			}

			if ( $this->dry_run ) {
				$this->plan_object( $post_type, 'post', (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, $post_type->name ) );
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
			WP_CLI::warning( "Post type {$post_type} is not registered. Its posts are deleted, but term counts for its unregistered taxonomies are not recounted." );
		}

		$total      = (int) $wpdb->get_var( (string) $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, $post_type ) );
		$progress   = $this->dry_run ? null : \WP_CLI\Utils\make_progress_bar( "Deleting {$post_type} posts", $total );
		$taxonomies = get_object_taxonomies( $post_type );
		$terms      = [];
		$plan       = [];
		$last_id    = 0;

		while ( true ) {
			$post_ids = array_map( intval( ... ), array_filter( $wpdb->get_col( (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT 1000', $wpdb->posts, $post_type, $last_id ) ), 'is_numeric' ) );

			if ( empty( $post_ids ) ) {
				break;
			}

			$last_id = end( $post_ids );
			$post_in = implode( ',', $post_ids );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$revision_ids = array_map( intval( ... ), array_filter( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent IN ({$post_in})" ), 'is_numeric' ) );
			$ids          = array_merge( $post_ids, $revision_ids );
			$ids_in       = implode( ',', $ids );

			if ( ! empty( $taxonomies ) ) {
				$obj_in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$tax_in = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

				/** @var list<object{term_taxonomy_id: numeric-string, taxonomy: string}>|null $rows */
				$rows = $wpdb->get_results( (string) $wpdb->prepare( "SELECT DISTINCT tt.term_taxonomy_id, tt.taxonomy FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ({$obj_in}) AND tt.taxonomy IN ({$tax_in})", $wpdb->term_relationships, $wpdb->term_taxonomy, ...$ids, ...$taxonomies ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

				foreach ( $rows ?? [] as $row ) {
					$tt_id                             = (int) $row->term_taxonomy_id;
					$terms[ $row->taxonomy ][ $tt_id ] = $tt_id;
				}
			}

			$tr_from    = "{$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id";
			$statements = [
				[ $wpdb->posts, 'post_parent', 'replace', "UPDATE {$wpdb->posts} SET post_parent = 0", $wpdb->posts, "post_type = 'attachment' AND post_parent IN ({$post_in})" ],
				[ $wpdb->commentmeta, '*', 'delete', "DELETE FROM {$wpdb->commentmeta}", $wpdb->commentmeta, "comment_id IN (SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$ids_in}))" ],
				[ $wpdb->comments, '*', 'delete', "DELETE FROM {$wpdb->comments}", $wpdb->comments, "comment_post_ID IN ({$ids_in})" ],
				[ $wpdb->postmeta, '*', 'delete', "DELETE FROM {$wpdb->postmeta}", $wpdb->postmeta, "post_id IN ({$ids_in})" ],
				[ $wpdb->term_relationships, '*', 'delete', "DELETE tr FROM {$tr_from}", $tr_from, "tr.object_id IN ({$ids_in}) AND tt.taxonomy <> 'link_category'" ],
				[ $wpdb->posts, '*', 'delete', "DELETE FROM {$wpdb->posts}", $wpdb->posts, "ID IN ({$ids_in})" ],
			];
			$results    = [];

			foreach ( $statements as [ $table, $name, $action, $sql, $from, $where ] ) {
				if ( $this->dry_run ) {
					$rows                       = (int) ( $plan[ "{$table} {$name}" ]['rows'] ?? 0 ) + (int) Helpers\count_rows( $from, $where );
					$plan[ "{$table} {$name}" ] = Helpers\get_plan_row( $table, $name, $action, $rows );
					continue;
				}

				$results[] = $wpdb->query( "{$sql} WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}

			if ( $this->show_errors && in_array( false, $results, true ) ) {
				WP_CLI::error( "Unable to delete {$post_type} posts." );
			}

			$progress?->tick( count( $post_ids ) );
		}

		if ( $this->dry_run ) {
			if ( ! empty( $terms ) ) {
				$plan[] = Helpers\get_plan_row( $wpdb->term_taxonomy, 'count', 'replace', array_sum( array_map( 'count', $terms ) ) );
			}

			$this->plan = array_merge( $this->plan, array_values( $plan ) );
			return;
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
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( empty( $this->config->taxonomies ) ) {
			return;
		}

		foreach ( $this->config->taxonomies as $taxonomy ) {
			if ( $this->dry_run ) {
				$this->plan_object( $taxonomy, 'term', (string) $wpdb->prepare( 'SELECT term_id FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $taxonomy->name ) );
				continue;
			}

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

		$progress = $this->dry_run ? null : \WP_CLI\Utils\make_progress_bar( 'Scrubbing options', count( $this->config->options ) );

		foreach ( $this->config->options as $option ) {
			$rows = 0;

			foreach ( $this->get_option_names( $option->name ) as $option_name ) {
				if ( 'clear_fields' === $option->action ) {
					$rows += (int) $this->clear_option_fields( $option_name, $option->fields ?? [] );

				} elseif ( $this->dry_run ) {
					$count = $this->count_rows( $wpdb->options, (string) $wpdb->prepare( 'option_name = %s', $option_name ), $option, 'remove' === $option->action ? '' : 'option_value' );
					$rows  = false === $count || false === $rows ? false : $rows + $count;

				} elseif ( 'remove' === $option->action ) {
					$wpdb->delete( $wpdb->options, [ 'option_name' => $option_name ] );

				} else {
					$updated = $wpdb->update(
						$wpdb->options,
						[ 'option_value' => $this->get_field_data_by_action( $option ) ],
						[ 'option_name' => $option_name ]
					);

					if ( false === $updated ) {
						$this->fail_on_db_error( $wpdb->options );
					}
				}
			}

			if ( $this->dry_run ) {
				$this->add_plan_row( $wpdb->options, $option->name, $option, $rows );
			}

			$progress?->tick();
		}

		$progress?->finish();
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
	 *
	 * @return bool Whether the option changed, or would change on a dry run.
	 */
	protected function clear_option_fields( string $option_name, array $fields ): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$value = $wpdb->get_var( (string) $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option_name ) );

		if ( ! is_string( $value ) ) {
			return false;
		}

		$serialized = is_serialized( $value );
		$data       = $serialized ? unserialize( $value, [ 'allowed_classes' => [ 'stdClass' ] ] ) : json_decode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		if ( $data instanceof \__PHP_Incomplete_Class ) {
			$this->warn_unreadable_objects( $option_name );

			return false;
		}

		if ( ! is_array( $data ) && ! $data instanceof \stdClass ) {
			return false;
		}

		$changed    = false;
		$incomplete = false;
		$data       = $this->clear_fields( $data, $fields, $changed, $incomplete );

		if ( $incomplete ) {
			$this->warn_unreadable_objects( $option_name );
		}

		if ( ! $changed || $this->dry_run ) {
			return $changed;
		}

		return false !== $wpdb->update(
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
			$name = $this->get_table_name( $table->name );

			if ( $this->is_missing_on_site( $name ) ) {
				continue;
			}

			if ( $this->dry_run ) {
				$pk_check = (string) $wpdb->prepare( '( %i IS NULL OR %i IS NOT NULL )', $table->primary_key, $table->primary_key );

				foreach ( $table->columns as $column ) {
					$this->add_plan_row( $name, $column->name, $column, $this->count_rows( $name, $pk_check, $column, $column->name ) );
				}

				continue;
			}

			$pk    = $table->primary_key;
			$query = "SELECT `{$pk}` FROM {$name}";
			$ids   = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

			if ( ! empty( $wpdb->last_error ) ) {
				$this->fail_on_db_error( $name );
			}

			$progress = \WP_CLI\Utils\make_progress_bar( "Scrubbing {$name} table", count( $ids ) );

			foreach ( $ids as $id ) {
				$new_data = [];

				foreach ( $table->columns as $field ) {
					$new_data[ $field->name ] = $this->get_field_data_by_action( $field );
				}

				if ( false === $wpdb->update( $name, $new_data, [ $pk => $id ] ) ) {
					$this->fail_on_db_error( $name );
				}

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

		$progress = $this->dry_run ? null : \WP_CLI\Utils\make_progress_bar( 'Truncating tables', count( $this->config->truncate_tables ) );

		foreach ( $this->config->truncate_tables as $table ) {
			$table = $this->get_table_name( $table );

			if ( $this->is_missing_on_site( $table ) ) {
				continue;
			}

			if ( $this->dry_run ) {
				$this->plan[] = Helpers\get_plan_row( $table, '*', 'truncate', Helpers\count_rows( $table ) );
				continue;
			}

			if ( false === $wpdb->query( "TRUNCATE TABLE {$table}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				$this->fail_on_db_error( $table );
			}

			$progress->tick();
		}

		$progress?->finish();
	}

	/**
	 * Add the report rows for one user, post type or taxonomy rule.
	 *
	 * @param object $object_config Rule from the config.
	 * @param string $object_type   One of user, post or term.
	 * @param string $ids           SQL that selects the IDs of the objects the rule scrubs.
	 *
	 * @phpstan-param ObjectConfig $object_config
	 */
	protected function plan_object( object $object_config, string $object_type, string $ids ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		[ $table, $pk ]              = $this->get_object_table( $object_type );
		[ $meta_table, $object_key ] = $this->get_meta_table( $object_type );

		$where = "{$pk} IN ({$ids})";

		if ( 'post' === $object_type ) {
			$where .= " OR ( post_type = 'revision' AND post_parent IN ({$ids}) )";
		}

		foreach ( $object_config->fields ?? [] as $field ) {
			if ( 'term' === $object_type && 'description' === $field->name ) {
				$this->add_plan_row( $wpdb->term_taxonomy, $field->name, $field, $this->count_rows( $wpdb->term_taxonomy, (string) $wpdb->prepare( 'taxonomy = %s', $object_config->name ), $field, $field->name ) );
			} else {
				$this->add_plan_row( $table, $field->name, $field, $this->count_rows( $table, $where, $field, $field->name ) );
			}
		}

		foreach ( $object_config->meta_fields ?? [] as $meta_field ) {
			$this->add_plan_row( $meta_table, $meta_field->name, $meta_field, $this->count_rows( $meta_table, (string) $wpdb->prepare( 'meta_key = %s', $meta_field->name ) . " AND {$object_key} IN ({$ids})", $meta_field, 'remove' === $meta_field->action ? '' : 'meta_value' ) );
		}
	}

	/**
	 * Count the rows a rule touches. On verify, count only the rows whose column does not hold the scrubbed value yet. The count query always names the column so a missing column fails.
	 *
	 * @param string $table  Table name.
	 * @param string $where  SQL condition, or an empty string for every row.
	 * @param object $rule   Field, column or option rule from the config.
	 * @param string $column Column the rule writes, or an empty string when the rule deletes rows.
	 * @return int|false Row count, or false when the query failed.
	 *
	 * @phpstan-param Field $rule
	 */
	protected function count_rows( string $table, string $where, object $rule, string $column = '' ): int|false {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( $this->verify && 'faker' === $rule->action ) {
			return 0;
		}

		if ( '' !== $column ) {
			$check = $this->verify
				? (string) $wpdb->prepare( '%i <> %s', $column, 'replace' === $rule->action ? $rule->value ?? null : '' )
				: (string) $wpdb->prepare( '( %i IS NULL OR %i IS NOT NULL )', $column, $column );
			$where = '' === $where ? $check : "( {$where} ) AND {$check}";
		}

		return Helpers\count_rows( $table, $where );
	}

	/**
	 * Stop the run with the last database error, unless database errors are ignored.
	 *
	 * @param string $table Table the failed query used.
	 */
	protected function fail_on_db_error( string $table ): void {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( $this->show_errors ) {
			WP_CLI::error( "Database error on {$table}: {$wpdb->last_error}" );
		}
	}

	/**
	 * Add a report row for a rule. On verify, a faker rule is not checked because its new value is random.
	 *
	 * @param string    $table Table name.
	 * @param string    $name  Column, meta key or option name.
	 * @param object    $rule  Field, column or option rule from the config.
	 * @param int|false $rows  Row count, or false when the count failed.
	 *
	 * @phpstan-param Field $rule
	 */
	protected function add_plan_row( string $table, string $name, object $rule, int|false $rows ): void {
		$this->plan[] = Helpers\get_plan_row( $table, $name, $rule->action, $this->verify && 'faker' === $rule->action ? null : $rows );
	}

	/**
	 * Whether a table does not exist on the current site of a multisite network.
	 *
	 * @param string $table Table name with the site prefix.
	 * @return bool
	 */
	protected function is_missing_on_site( string $table ): bool {
		return is_multisite() && ! $this->table_exists( $table );
	}

	/**
	 * Whether a table exists on the current site.
	 *
	 * @param string $table Table name with the site prefix.
	 * @return bool
	 */
	protected function table_exists( string $table ): bool {
		/** @var \wpdb $wpdb */
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Replace the base table prefix, or the default wp_ prefix, with a site prefix.
	 *
	 * @param string      $name   Table name.
	 * @param string|null $prefix Site prefix. Defaults to the current site prefix.
	 * @return string
	 */
	public function get_table_name( string $name, ?string $prefix = null ): string {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$prefixes = [ $wpdb->base_prefix, 'wp_' ];

		usort( $prefixes, fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		foreach ( $prefixes as $base ) {
			if ( '' !== $base && str_starts_with( $name, $base ) ) {
				return ( $prefix ?? $wpdb->prefix ) . substr( $name, strlen( $base ) );
			}
		}

		return $name;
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

		[ $table, $pk ] = $this->get_object_table( $object_type );

		if ( ! empty( $object_config->fields ) ) {
			$new_data = [];

			foreach ( $object_config->fields as $field ) {
				$new_value = $this->get_field_data_by_action( $field );

				if ( is_wp_error( $new_value ) ) {
					return $new_value;
				}

				if ( 'term' === $object_type && 'description' === $field->name ) {
					$updated = $wpdb->update(
						$wpdb->term_taxonomy,
						[ 'description' => $new_value ],
						[
							'term_id'  => $object_id,
							'taxonomy' => $object_config->name,
						]
					);

					if ( false === $updated ) {
						$this->fail_on_db_error( $wpdb->term_taxonomy );
					}
				} else {
					$new_data[ $field->name ] = $new_value;
				}
			}

			if ( ! empty( $new_data ) && false === $wpdb->update( $table, $new_data, [ $pk => $object_id ] ) ) {
				$this->fail_on_db_error( $table );
			}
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

		[ $table, $object_key ] = $this->get_meta_table( $object_type );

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
	 * Get the table and primary key of an object type.
	 *
	 * @param string $object_type One of user, term, post or revision.
	 *
	 * @return array{string, string} Table name and primary key.
	 */
	protected function get_object_table( string $object_type ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		switch ( $object_type ) {
			case 'user':
				return [ $wpdb->users, 'ID' ];

			case 'term':
				return [ $wpdb->terms, 'term_id' ];

			default:
				return [ $wpdb->posts, 'ID' ];
		}
	}

	/**
	 * Get the meta table and object ID column of an object type.
	 *
	 * @param string $object_type One of user, term or post.
	 *
	 * @return array{string, string} Meta table name and object ID column.
	 */
	protected function get_meta_table( string $object_type ): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		switch ( $object_type ) {
			case 'user':
				return [ $wpdb->usermeta, 'user_id' ];

			case 'term':
				return [ $wpdb->termmeta, 'term_id' ];

			default:
				return [ $wpdb->postmeta, 'post_id' ];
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

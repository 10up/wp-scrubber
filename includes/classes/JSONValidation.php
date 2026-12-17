<?php
/**
 * JSONValidation class file
 *
 * @package TenUpWPScrubber
 */

namespace TenUpWPScrubber;

/**
 * Class JSONValidation
 * Handles validation for the JSON config.
 */
class JSONValidation {

	/**
	 * The JSON config.
	 *
	 * @var \stdClass
	 */
	protected \stdClass $config;

	/**
	 * Validation errors.
	 *
	 * @var string[]
	 */
	protected array $errors = [];

	/**
	 * Constructor.
	 *
	 * @param \stdClass $config JSON config.
	 */
	public function __construct( \stdClass $config ) {
		$this->config = $config;

		$this->validate_top_level_keys();
		$this->validate_user_config();
		$this->validate_post_types_config();
		$this->validate_taxonomies_config();
		$this->validate_options_config();
		$this->validate_custom_tables_config();
		$this->validate_truncate_config();
	}

	/**
	 * Get errors.
	 *
	 * @return string[]
	 */
	public function get_errors(): array {
		return $this->errors;
	}

	/**
	 * Validate the top-level keys.
	 */
	protected function validate_top_level_keys(): void {
		$this->validate_keys( $this->config, [ 'post_types', 'taxonomies', 'user_data', 'options', 'custom_tables', 'truncate_tables' ], 'Invalid configuration' );
	}

	/**
	 * Add an error for each key that is not allowed.
	 *
	 * @param object   $obj_config The configuration object.
	 * @param string[] $allowed    Allowed keys.
	 * @param string   $label      The error prefix.
	 *
	 * @return void
	 */
	protected function validate_keys( object $obj_config, array $allowed, string $label ): void {
		foreach ( array_diff( array_keys( get_object_vars( $obj_config ) ), $allowed ) as $key ) {
			$this->errors[] = sprintf( '%s - Unknown key "%s".', $label, $key );
		}
	}

	/**
	 * Validate user data configuration.
	 */
	protected function validate_user_config(): void {
		if ( empty( $this->config->user_data ) ) {
			return;
		}

		$user_data = $this->config->user_data;

		if ( ! $user_data instanceof \stdClass ) {
			$this->errors[] = 'Invalid user_data configuration - Must be an object.';

		} else {
			$this->validate_keys( $user_data, [ 'fields', 'meta_fields' ], 'Invalid user_data configuration' );
			$this->validate_object_config( $user_data, 'user_data' );
		}
	}

	/**
	 * Validate post types configuration.
	 */
	protected function validate_post_types_config(): void {
		if ( empty( $this->config->post_types ) ) {
			return;
		}

		if ( ! is_array( $this->config->post_types ) ) {
			$this->errors[] = 'Invalid post_types configuration - Must be an array.';
			return;
		}

		foreach ( $this->config->post_types as $post_type ) {
			if ( ! $post_type instanceof \stdClass ) {
				$this->errors[] = 'Invalid post_type configuration - Must be an object.';

			} else {
				if ( empty( $post_type->name ) ) {
					$this->errors[] = 'Invalid post_type configuration - Missing post type name.';
				}

				if ( isset( $post_type->action ) && 'delete' !== $post_type->action ) {
					$this->errors[] = 'Invalid post_type configuration - Unknown action.';
				}

				if ( isset( $post_type->action ) && 'delete' === $post_type->action && ( ! empty( $post_type->fields ) || ! empty( $post_type->meta_fields ) ) ) {
					$this->errors[] = 'Invalid post_type configuration - The delete action does not take fields.';
				}

				if ( isset( $post_type->action ) && 'delete' === $post_type->action && isset( $post_type->name ) && 'attachment' === $post_type->name ) {
					$this->errors[] = 'Invalid post_type configuration - The delete action does not support attachments.';
				}

				$this->validate_keys( $post_type, [ 'name', 'action', 'fields', 'meta_fields' ], 'Invalid post_type configuration' );
				$this->validate_object_config( $post_type, 'post_type' );
			}
		}
	}

	/**
	 * Validate taxonomies configuration.
	 */
	protected function validate_taxonomies_config(): void {
		if ( empty( $this->config->taxonomies ) ) {
			return;
		}

		if ( ! is_array( $this->config->taxonomies ) ) {
			$this->errors[] = 'Invalid taxonomies configuration - Must be an array.';
			return;
		}

		foreach ( $this->config->taxonomies as $taxonomy ) {
			if ( ! $taxonomy instanceof \stdClass ) {
				$this->errors[] = 'Invalid taxonomy configuration - Must be an object.';

			} else {
				if ( empty( $taxonomy->name ) ) {
					$this->errors[] = 'Invalid taxonomy configuration - Missing taxonomy name.';
				}

				$this->validate_keys( $taxonomy, [ 'name', 'fields', 'meta_fields' ], 'Invalid taxonomy configuration' );
				$this->validate_object_config( $taxonomy, 'taxonomy' );
			}
		}
	}

	/**
	 * Validate options configuration.
	 */
	protected function validate_options_config(): void {
		if ( empty( $this->config->options ) ) {
			return;
		}

		if ( ! is_array( $this->config->options ) ) {
			$this->errors[] = 'Invalid options configuration - Must be an array.';
			return;
		}

		foreach ( $this->config->options as $option ) {
			if ( ! $option instanceof \stdClass ) {
				$this->errors[] = 'Invalid option configuration - Must be an object.';

			} elseif ( isset( $option->action ) && 'clear_fields' === $option->action ) {
				$this->validate_clear_fields_config( $option );

			} elseif ( isset( $option->fields ) ) {
				$this->errors[] = 'Invalid option configuration - Fields are only allowed with the clear_fields action.';

			} else {
				$this->validate_field_config( $option, 'option' );
			}
		}
	}

	/**
	 * Validate an option that clears fields inside its value.
	 *
	 * @param object $option Option configuration.
	 */
	protected function validate_clear_fields_config( object $option ): void {
		$this->validate_keys( $option, [ 'name', 'action', 'fields' ], 'Invalid option configuration' );

		if ( empty( $option->name ) ) {
			$this->errors[] = 'Invalid option configuration - Missing field name.';
		}

		if ( empty( $option->fields ) || ! is_array( $option->fields ) || array_filter( $option->fields, 'is_string' ) !== $option->fields ) {
			$this->errors[] = 'Invalid option configuration - The clear_fields action requires a non-empty fields array of strings.';
		}
	}

	/**
	 * Validate custom tables configuration.
	 */
	protected function validate_custom_tables_config(): void {
		if ( empty( $this->config->custom_tables ) ) {
			return;

		}

		if ( ! is_array( $this->config->custom_tables ) ) {
			$this->errors[] = 'Invalid custom_tables configuration - Must be an array.';
			return;
		}

		foreach ( $this->config->custom_tables as $custom_table ) {
			if ( ! $custom_table instanceof \stdClass ) {
				$this->errors[] = 'Invalid custom_table configuration - Must be an object.';

			} else {
				if ( empty( $custom_table->name ) ) {
					$this->errors[] = 'Invalid custom_table configuration - Missing table name.';
				}

				if ( empty( $custom_table->primary_key ) ) {
					$this->errors[] = 'Invalid custom_table configuration - Missing primary key.';
				}

				$this->validate_keys( $custom_table, [ 'name', 'primary_key', 'columns' ], 'Invalid custom_table configuration' );
				$this->validate_object_config( $custom_table, 'custom_table' );
			}
		}
	}

	/**
	 * Validate truncate configuration.
	 */
	protected function validate_truncate_config(): void {
		if ( empty( $this->config->truncate_tables ) ) {
			return;
		}

		if ( ! is_array( $this->config->truncate_tables ) ) {
			$this->errors[] = 'Invalid truncate_tables configuration - Must be an array.';
			return;
		}

		foreach ( $this->config->truncate_tables as $truncate_table ) {
			if ( ! is_string( $truncate_table ) ) {
				$this->errors[] = 'Invalid table in truncate_tables - Must be a string.';
			}
		}
	}

	/**
	 * Validate the object configuration.
	 *
	 * @param \stdClass $obj_config The object configuration object.
	 * @param string    $parent     The parent object name.
	 *
	 * @return void
	 */
	protected function validate_object_config( \stdClass $obj_config, string $parent ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames

		if ( ! empty( $obj_config->fields ) ) {
			if ( ! is_array( $obj_config->fields ) ) {
				$this->errors[] = sprintf( 'Invalid %s fields configuration - Must be an array.', $parent );

			} else {
				foreach ( $obj_config->fields as $field ) {
					$this->validate_field_config( $field, $parent . ' field' );
				}
			}
		}

		if ( ! empty( $obj_config->meta_fields ) ) {
			if ( ! is_array( $obj_config->meta_fields ) ) {
				$this->errors[] = sprintf( 'Invalid %s meta_fields configuration - Must be an array.', $parent );

			} else {
				foreach ( $obj_config->meta_fields as $meta_field ) {
					$this->validate_field_config( $meta_field, $parent . ' meta_field' );
				}
			}
		}

		if ( ! empty( $obj_config->columns ) ) {
			if ( ! is_array( $obj_config->columns ) ) {
				$this->errors[] = sprintf( 'Invalid %s columns configuration - Must be an array.', $parent );

			} else {
				foreach ( $obj_config->columns as $column ) {
					$this->validate_field_config( $column, $parent . ' column' );
				}
			}
		}
	}

	/**
	 * Validate the field configuration.
	 *
	 * @param mixed  $field   The field configuration object.
	 * @param string $parent  The parent field name.
	 *
	 * @return void
	 */
	protected function validate_field_config( mixed $field, string $parent ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames

		if ( ! $field instanceof \stdClass ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Must be an object.', $parent );
			return;
		}

		$this->validate_keys( $field, [ 'name', 'action', 'value', 'faker_type' ], sprintf( 'Invalid %s configuration', $parent ) );

		if ( empty( $field->name ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Missing field name.', $parent );
		}

		if ( empty( $field->action ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Missing field action.', $parent );
			return;
		}

		if ( ! in_array( $field->action, [ 'remove', 'replace', 'faker' ], true ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Unknown action.', $parent );
			return;
		}

		if ( 'replace' === $field->action && ! isset( $field->value ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Missing replace value.', $parent );
		}

		if ( 'faker' !== $field->action ) {
			return;
		}

		if ( empty( $field->faker_type ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Missing faker type.', $parent );
			return;
		}

		if ( ! class_exists( '\Faker\Factory' ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Faker is missing. Run composer install --no-dev.', $parent );
			return;
		}

		if ( ! $this->is_valid_faker_type( $field->faker_type ) ) {
			$this->errors[] = sprintf( 'Invalid %s configuration - Unsupported faker type.', $parent );
		}
	}

	/**
	 * Check that a faker type returns a scalar value when called without arguments.
	 *
	 * @param mixed $type The faker type.
	 *
	 * @return bool
	 */
	protected function is_valid_faker_type( mixed $type ): bool {
		if ( ! is_string( $type ) ) {
			return false;
		}

		if ( in_array( strtolower( $type ), [ 'file', 'image' ], true ) ) {
			return false;
		}

		try {
			$value = $this->get_faker()->$type();
		} catch ( \Throwable $e ) {
			return false;
		}

		return is_string( $value ) || is_int( $value ) || is_float( $value );
	}

	/**
	 * Shared Faker generator.
	 *
	 * @var \Faker\Generator|null
	 */
	protected static ?\Faker\Generator $faker = null;

	/**
	 * Get the shared Faker generator.
	 *
	 * @return \Faker\Generator
	 */
	protected function get_faker(): \Faker\Generator {
		if ( ! self::$faker instanceof \Faker\Generator ) {
			self::$faker = \Faker\Factory::create();
		}

		return self::$faker;
	}
}

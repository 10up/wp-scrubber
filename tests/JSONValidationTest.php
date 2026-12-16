<?php
/**
 * Class file for JSONValidationTests.
 *
 * @package TenUpWPScrubber
 */

use WP_Mock\Tools\TestCase;
use TenUpWPScrubber\JSONValidation;

/**
 * Class JSONValidationTests
 *
 * This class contains unit tests for the JSONValidation class.
 */
final class JSONValidationTest extends TestCase {

	/**
	 * Test the instance creation of JSONValidation.
	 */
	public function test_instance() {
		$config                  = new stdClass();
		$config->truncate_tables = [ 'wp_foo' ];

		$instance    = new JSONValidation( $config );
		$config_prop = $this->getInaccessibleProperty( $instance, 'config' )->getValue( $instance );

		$this->assertEquals( $config->truncate_tables, $config_prop->truncate_tables );
		$this->assertEquals( [], $instance->get_errors() );
	}

	/**
	 * Test case for validating field configuration with no errors.
	 */
	public function test_validate_field_config_no_errors() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'name'   => 'display_name',
			'action' => 'replace',
			'value'  => 'John Doe',
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating field configuration with missing name.
	 */
	public function test_validate_field_config_missing_name() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'action' => 'replace',
			'value'  => 'John Doe',
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid test-parent configuration - Missing field name.', $errors[0] );
	}

	/**
	 * Test case for validating field configuration with missing action.
	 */
	public function test_validate_field_config_missing_action() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'name'  => 'display_name',
			'value' => 'John Doe',
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid test-parent configuration - Missing field action.', $errors[0] );
	}

	/**
	 * Test case for validating field configuration with missing replace.
	 */
	public function test_validate_field_config_missing_replace() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'name'   => 'display_name',
			'action' => 'replace',
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid test-parent configuration - Missing replace value.', $errors[0] );
	}

	/**
	 * Test case for a faker type that validates.
	 */
	public function test_validate_field_config_valid_faker_type() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'name'       => 'user_email',
			'action'     => 'faker',
			'faker_type' => 'email',
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );

		$this->assertEmpty( $validator->get_errors() );
	}

	/**
	 * Test case for faker types that are rejected.
	 *
	 * @dataProvider invalid_faker_types
	 *
	 * @param string $type Faker type.
	 */
	public function test_validate_field_config_invalid_faker_type( $type ) {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'name'       => 'display_name',
			'action'     => 'faker',
			'faker_type' => $type,
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid test-parent configuration - Unsupported faker type.', $errors[0] );
	}

	/**
	 * Test case for side-effect faker types never reaching the formatter.
	 *
	 * @dataProvider side_effect_faker_types
	 *
	 * @param string $type Faker type.
	 */
	public function test_side_effect_faker_types_do_not_call_formatter( $type ) {
		$faker = $this->createMock( \Faker\Generator::class );
		$faker->expects( $this->never() )->method( '__call' );

		$validator = new class( new stdClass(), $faker ) extends JSONValidation {
			/**
			 * Mock generator.
			 *
			 * @var \Faker\Generator
			 */
			private $mock;

			/**
			 * Constructor.
			 *
			 * @param stdClass         $config Config.
			 * @param \Faker\Generator $faker  Generator.
			 */
			public function __construct( $config, $faker ) {
				parent::__construct( $config );
				$this->mock = $faker;
			}

			/**
			 * Get the mock generator.
			 *
			 * @return \Faker\Generator
			 */
			protected function get_faker(): \Faker\Generator {
				return $this->mock;
			}
		};
		$method    = $this->getInaccessibleMethod( $validator, 'is_valid_faker_type' );

		$this->assertFalse( $method->invokeArgs( $validator, [ $type ] ) );
	}

	/**
	 * Data provider for side-effect faker types.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function side_effect_faker_types() {
		return [
			'image'      => [ 'image' ],
			'file'       => [ 'file' ],
			'mixed case' => [ 'ImAgE' ],
			'upper case' => [ 'FILE' ],
		];
	}

	/**
	 * Data provider for invalid faker types.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function invalid_faker_types() {
		return [
			'unknown'         => [ 'emial' ],
			'needs arguments' => [ 'parse' ],
			'returns array'   => [ 'paragraphs' ],
			'returns object'  => [ 'dateTime' ],
			'downloads image' => [ 'image' ],
			'copies file'     => [ 'file' ],
			'mixed case'      => [ 'Image' ],
			'upper case'      => [ 'FILE' ],
		];
	}

	/**
	 * Test case for validating field configuration with missing faker_type.
	 */
	public function test_validate_field_config_missing_faker_type() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_field_config' );

		$_config = [
			'name'   => 'display_name',
			'action' => 'faker',
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid test-parent configuration - Missing faker type.', $errors[0] );
	}

	/**
	 * Test case for validating object configuration with no errors.
	 */
	public function test_validate_object_config_no_errors() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_object_config' );

		$_config = [
			'fields'      => [
				[
					'name'   => 'display_name',
					'action' => 'replace',
					'value'  => 'John Doe',
				],
			],
			'meta_fields' => [
				[
					'name'       => 'meta_field',
					'action'     => 'faker',
					'faker_type' => 'text',
				],
			],
			'columns'     => [
				[
					'name'   => 'col',
					'action' => 'remove',
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating object configuration with array errors.
	 */
	public function test_validate_object_config_array_errors() {
		$validator = new JSONValidation( new stdClass() );
		$method    = $this->getInaccessibleMethod( $validator, 'validate_object_config' );

		$_config = [
			'fields'      => 1,
			'meta_fields' => 1,
			'columns'     => 1,
		];
		$config  = json_decode( json_encode( $_config ) );

		$method->invokeArgs( $validator, [ $config, 'test-parent' ] );
		$errors = $validator->get_errors();

		$this->assertCount( 3, $errors );
		$this->assertEquals( 'Invalid test-parent fields configuration - Must be an array.', $errors[0] );
		$this->assertEquals( 'Invalid test-parent meta_fields configuration - Must be an array.', $errors[1] );
		$this->assertEquals( 'Invalid test-parent columns configuration - Must be an array.', $errors[2] );
	}

	/**
	 * Tests the validate_user_config method.
	 * Tests case when no errors are present.
	 */
	public function test_validate_user_config_no_errors() {
		$_config = [
			'user_data' => [
				'fields' => [
					[
						'name'   => 'display_name',
						'action' => 'replace',
						'value'  => 'John Doe',
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Tests the validate_user_config method.
	 * Tests case when config is not an object.
	 */
	public function test_validate_user_config_object_error() {
		$config            = new stdClass();
		$config->user_data = [ 123 ];

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid user_data configuration - Must be an object.', $errors[0] );
	}

	/**
	 * Test case for validating post types configuration with no errors.
	 */
	public function test_validate_post_types_config_no_errors() {
		$_config = [
			'post_types' => [
				[
					'name'   => 'post',
					'fields' => [
						[
							'name'       => 'post_content',
							'action'     => 'faker',
							'faker_type' => 'text',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating post types configuration with array error.
	 */
	public function test_validate_post_types_config_array_error() {
		$_config = [
			'post_types' => 1,
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_types configuration - Must be an array.', $errors[0] );
	}

	/**
	 * Test case for validating post types configuration with object error.
	 */
	public function test_validate_post_types_config_object_error() {
		$_config = [
			'post_types' => [
				1,
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type configuration - Must be an object.', $errors[0] );
	}

	/**
	 * Test case for validating post types configuration with the delete action.
	 */
	public function test_validate_post_types_config_delete_action() {
		$_config = [
			'post_types' => [
				[
					'name'   => 'test_cpt',
					'action' => 'delete',
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );

		$this->assertCount( 0, $validator->get_errors() );
	}

	/**
	 * Test case for validating post types configuration with the delete action and fields.
	 */
	public function test_validate_post_types_config_delete_action_with_fields_error() {
		$_config = [
			'post_types' => [
				[
					'name'        => 'test_cpt',
					'action'      => 'delete',
					'meta_fields' => [
						[
							'name'   => 'secret',
							'action' => 'remove',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type configuration - The delete action does not take fields.', $errors[0] );
	}

	/**
	 * Test case for validating post types configuration with an unknown action.
	 */
	public function test_validate_post_types_config_unknown_action_error() {
		$_config = [
			'post_types' => [
				[
					'name'   => 'post',
					'action' => 'remove',
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type configuration - Unknown action.', $errors[0] );
	}

	/**
	 * Test that an unknown action with fields reports one error.
	 */
	public function test_validate_post_types_config_unknown_action_with_fields_error() {
		$_config = [
			'post_types' => [
				[
					'name'   => 'post',
					'action' => 'remove',
					'fields' => [
						[
							'name'   => 'post_title',
							'action' => 'remove',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type configuration - Unknown action.', $errors[0] );
	}

	/**
	 * Test that an unknown action on a field is rejected.
	 */
	public function test_validate_field_config_unknown_action_error() {
		$config = json_decode(
			json_encode(
				[
					'user_data' => [
						'fields' => [
							[
								'name'   => 'user_email',
								'action' => 'fakr',
							],
						],
					],
				]
			)
		);

		$errors = ( new JSONValidation( $config ) )->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid user_data field configuration - Unknown action.', $errors[0] );
	}

	/**
	 * Test that clear_fields on a meta field is rejected.
	 */
	public function test_validate_field_config_clear_fields_on_meta_field_error() {
		$config = json_decode(
			json_encode(
				[
					'post_types' => [
						[
							'name'        => 'post',
							'meta_fields' => [
								[
									'name'   => 'secret',
									'action' => 'clear_fields',
								],
							],
						],
					],
				]
			)
		);

		$errors = ( new JSONValidation( $config ) )->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type meta_field configuration - Unknown action.', $errors[0] );
	}

	/**
	 * Test that clear_fields on a custom table column is rejected.
	 */
	public function test_validate_field_config_clear_fields_on_column_error() {
		$config = json_decode(
			json_encode(
				[
					'custom_tables' => [
						[
							'name'        => 'my_table',
							'primary_key' => 'id',
							'columns'     => [
								[
									'name'   => 'col',
									'action' => 'clear_fields',
								],
							],
						],
					],
				]
			)
		);

		$errors = ( new JSONValidation( $config ) )->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid custom_table column configuration - Unknown action.', $errors[0] );
	}

	/**
	 * Test that the valid field actions pass.
	 */
	public function test_validate_field_config_valid_actions() {
		$config = json_decode(
			json_encode(
				[
					'user_data' => [
						'fields' => [
							[
								'name'   => 'a',
								'action' => 'remove',
							],
							[
								'name'   => 'b',
								'action' => 'replace',
								'value'  => 'x',
							],
							[
								'name'       => 'c',
								'action'     => 'faker',
								'faker_type' => 'email',
							],
						],
					],
				]
			)
		);

		$this->assertEquals( [], ( new JSONValidation( $config ) )->get_errors() );
	}

	/**
	 * Test that the delete action rejects attachments.
	 */
	public function test_validate_post_types_config_delete_attachment_error() {
		$_config = [
			'post_types' => [
				[
					'name'   => 'attachment',
					'action' => 'delete',
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type configuration - The delete action does not support attachments.', $errors[0] );
	}

	/**
	 * Test case for validating post types configuration with object error.
	 */
	public function test_validate_post_types_config_name_error() {
		$_config = [
			'post_types' => [
				[
					'fields' => [],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type configuration - Missing post type name.', $errors[0] );
	}

	/**
	 * Test case for validating taxonomies configuration with no errors.
	 */
	public function test_validate_taxonomies_config_no_errors() {
		$_config = [
			'taxonomies' => [
				[
					'name'   => 'test_tax',
					'fields' => [
						[
							'name'       => 'name',
							'action'     => 'faker',
							'faker_type' => 'text',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating taxonomies configuration with array error.
	 */
	public function test_validate_taxonomies_config_array_error() {
		$_config = [
			'taxonomies' => 1,
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid taxonomies configuration - Must be an array.', $errors[0] );
	}

	/**
	 * Test case for validating taxonomies configuration with object error.
	 */
	public function test_validate_taxonomies_config_object_error() {
		$_config = [
			'taxonomies' => [ 1 ],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid taxonomy configuration - Must be an object.', $errors[0] );
	}

	/**
	 * Test case for validating taxonomies configuration with object error.
	 */
	public function test_validate_taxonomies_config_name_error() {
		$_config = [
			'taxonomies' => [
				[
					'fields' => [],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid taxonomy configuration - Missing taxonomy name.', $errors[0] );
	}

	/**
	 * Test case for validating options configuration with no errors.
	 */
	public function test_validate_options_config_no_errors() {
		$_config = [
			'options' => [
				[
					'name'   => 'test_option',
					'action' => 'replace',
					'value'  => 'foobar',
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating an option with a fields array.
	 */
	public function test_validate_options_config_fields_no_errors() {
		$_config = [
			'options' => [
				[
					'name'   => 'test_%',
					'action' => 'clear_fields',
					'fields' => [ 'secret', 'token' ],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );

		$this->assertEmpty( $validator->get_errors() );
	}

	/**
	 * Test case for validating clear_fields without a usable fields array.
	 */
	public function test_validate_options_config_clear_fields_error() {
		foreach ( [ null, 'secret', [], [ 'secret', 1 ] ] as $fields ) {
			$option = [
				'name'   => 'test_option',
				'action' => 'clear_fields',
			];

			if ( null !== $fields ) {
				$option['fields'] = $fields;
			}

			$config = json_decode( json_encode( [ 'options' => [ $option ] ] ) );

			$validator = new JSONValidation( $config );
			$errors    = $validator->get_errors();

			$this->assertCount( 1, $errors );
			$this->assertEquals( 'Invalid option configuration - The clear_fields action requires a non-empty fields array of strings.', $errors[0] );
		}
	}

	/**
	 * Test case for validating fields on an action other than clear_fields.
	 */
	public function test_validate_options_config_fields_with_other_action_error() {
		$_config = [
			'options' => [
				[
					'name'   => 'test_option',
					'action' => 'remove',
					'fields' => [ 'secret' ],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid option configuration - Fields are only allowed with the clear_fields action.', $errors[0] );
	}

	/**
	 * Test case for fields on a faker action reporting only the fields error.
	 */
	public function test_validate_options_config_fields_with_invalid_action_reports_one_error() {
		$_config = [
			'options' => [
				[
					'name'   => 'test_option',
					'action' => 'faker',
					'fields' => [ 'secret' ],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid option configuration - Fields are only allowed with the clear_fields action.', $errors[0] );
	}

	/**
	 * Test case for clear_fields with a missing option name.
	 */
	public function test_validate_options_config_clear_fields_missing_name_error() {
		$_config = [
			'options' => [
				[
					'action' => 'clear_fields',
					'fields' => [ 'secret' ],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid option configuration - Missing field name.', $errors[0] );
	}

	/**
	 * Test case for validating options configuration with an array error.
	 */
	public function test_validate_options_config_array_error() {
		$_config = [
			'options' => 1,
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid options configuration - Must be an array.', $errors[0] );
	}

	/**
	 * Test case for validating options configuration with an object error.
	 */
	public function test_validate_options_config_object_error() {
		$_config = [
			'options' => [ 1 ],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid option configuration - Must be an object.', $errors[0] );
	}

	/**
	 * Test case for validating custom tables configuration with no errors.
	 */
	public function test_validate_custom_tables_config_no_errors() {
		$_config = [
			'custom_tables' => [
				[
					'name'        => 'custom_table_name',
					'primary_key' => 'id',
					'columns'     => [
						[
							'name'   => 'col',
							'action' => 'remove',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating custom tables configuration with an array error.
	 */
	public function test_validate_custom_tables_config_array_error() {
		$_config = [
			'custom_tables' => 1,
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid custom_tables configuration - Must be an array.', $errors[0] );
	}

	/**
	 * Test case for validating custom tables configuration with an object error.
	 */
	public function test_validate_custom_tables_config_object_error() {
		$_config = [
			'custom_tables' => [ 1 ],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid custom_table configuration - Must be an object.', $errors[0] );
	}

	/**
	 * Test case for validating custom tables configuration with an name error.
	 */
	public function test_validate_custom_tables_config_name_error() {
		$_config = [
			'custom_tables' => [
				[
					'primary_key' => 'id',
					'columns'     => [
						[
							'name'   => 'col',
							'action' => 'remove',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid custom_table configuration - Missing table name.', $errors[0] );
	}

	/**
	 * Test case for validating custom tables configuration with an key error.
	 */
	public function test_validate_custom_tables_config_key_error() {
		$_config = [
			'custom_tables' => [
				[
					'name'    => 'custom_table_name',
					'columns' => [
						[
							'name'   => 'col',
							'action' => 'remove',
						],
					],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid custom_table configuration - Missing primary key.', $errors[0] );
	}

	/**
	 * Test case for validating truncate configuration with no errors.
	 */
	public function test_validate_truncate_config_no_errors() {
		$_config = [
			'truncate_tables' => [
				'table1',
				'table2',
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertEmpty( $errors );
	}

	/**
	 * Test case for validating the truncate configuration with array error.
	 */
	public function test_validate_truncate_config_array_error() {
		$_config = [
			'truncate_tables' => 1,
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid truncate_tables configuration - Must be an array.', $errors[0] );
	}

	/**
	 * Test case for validating the truncate configuration with string error.
	 */
	public function test_validate_truncate_config_string_error() {
		$_config = [
			'truncate_tables' => [ 1 ],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid table in truncate_tables - Must be a string.', $errors[0] );
	}

	/**
	 * Test case for validating a field that is not an object.
	 */
	public function test_validate_field_config_not_an_object() {
		$_config = [
			'post_types' => [
				[
					'name'   => 'post',
					'fields' => [ 'post_title' ],
				],
			],
		];
		$config  = json_decode( json_encode( $_config ) );

		$validator = new JSONValidation( $config );
		$errors    = $validator->get_errors();

		$this->assertCount( 1, $errors );
		$this->assertEquals( 'Invalid post_type field configuration - Must be an object.', $errors[0] );
	}

	/**
	 * Validate a config array and return the errors.
	 *
	 * @param array $config Config.
	 *
	 * @return array
	 */
	protected function get_config_errors( array $config ): array {
		$validator = new JSONValidation( json_decode( json_encode( $config ) ) );

		return $validator->get_errors();
	}

	/**
	 * Test an unknown top-level key.
	 */
	public function test_unknown_top_level_key_error() {
		$errors = $this->get_config_errors( [ 'post_typos' => [] ] );

		$this->assertSame( [ 'Invalid configuration - Unknown key "post_typos".' ], $errors );
	}

	/**
	 * Test an unknown key in a post type rule.
	 */
	public function test_unknown_post_type_key_error() {
		$errors = $this->get_config_errors(
			[
				'post_types' => [
					[
						'nmae'  => 'post',
						'name'  => 'post',
						'extra' => true,
					],
				],
			]
		);

		$this->assertSame(
			[
				'Invalid post_type configuration - Unknown key "nmae".',
				'Invalid post_type configuration - Unknown key "extra".',
			],
			$errors
		);
	}

	/**
	 * Test an unknown key in a field.
	 */
	public function test_unknown_field_key_error() {
		$errors = $this->get_config_errors(
			[
				'post_types' => [
					[
						'name'   => 'post',
						'fields' => [
							[
								'name'   => 'post_title',
								'action' => 'remove',
								'valeu'  => 'x',
							],
						],
					],
				],
			]
		);

		$this->assertSame( [ 'Invalid post_type field configuration - Unknown key "valeu".' ], $errors );
	}

	/**
	 * Test an unknown key in an option rule.
	 */
	public function test_unknown_option_key_error() {
		$errors = $this->get_config_errors(
			[
				'options' => [
					[
						'name'   => 'opt',
						'action' => 'remove',
						'valeu'  => 'x',
					],
					[
						'name'   => 'opt2',
						'action' => 'clear_fields',
						'fields' => [ 'a' ],
						'feilds' => [ 'b' ],
					],
				],
			]
		);

		$this->assertSame(
			[
				'Invalid option configuration - Unknown key "valeu".',
				'Invalid option configuration - Unknown key "feilds".',
			],
			$errors
		);
	}

	/**
	 * Test unknown keys in the other rule types.
	 */
	public function test_unknown_keys_in_other_rules_error() {
		$errors = $this->get_config_errors(
			[
				'taxonomies'    => [
					[
						'name' => 't',
						'foo'  => 1,
					],
				],
				'user_data'     => [ 'bar' => 1 ],
				'custom_tables' => [
					[
						'name'        => 'x',
						'primary_key' => 'id',
						'baz'         => 1,
					],
				],
			]
		);

		$this->assertSame(
			[
				'Invalid user_data configuration - Unknown key "bar".',
				'Invalid taxonomy configuration - Unknown key "foo".',
				'Invalid custom_table configuration - Unknown key "baz".',
			],
			$errors
		);
	}

	/**
	 * Test that the example config has no errors.
	 */
	public function test_config_example_has_no_errors() {
		$config    = json_decode( file_get_contents( dirname( __DIR__ ) . '/config-example.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$validator = new JSONValidation( $config );

		$this->assertSame( [], $validator->get_errors() );
	}
}

<?php
/**
 * The ACFFields
 *
 * @package   MetaFieldBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2023, Phi Phan
 */

namespace MetaFieldBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( ACFFields::class ) ) :
	/**
	 * The ACFFields class.
	 */
	class ACFFields extends CoreComponent {
		/**
		 * Detect if the current request is for mfb
		 *
		 * @var array
		 */
		private $rest_types = [];

		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Get block content.
			add_filter( '_meta_field_block_get_block_content_by_provider', [ $this, 'get_block_content' ], 10, 7 );

			// Tell the access control which ACF fields are exposed to the REST API.
			add_filter( 'meta_field_block_is_rest_visible', [ $this, 'is_rest_visible_field' ], 10, 5 );

			// Register custom rest fields.
			add_action( 'rest_api_init', [ $this, 'register_rest_field' ], 20 );

			// Don't format fields for rest.
			add_filter( 'acf/settings/rest_api_format', [ $this, 'api_format' ] );

			// Format special fields for rest.
			add_filter( 'acf/rest/format_value_for_rest', [ $this, 'format_value_for_rest' ], 10, 4 );

			// Flush the server cache for ACF fields.
			add_action( 'save_post', [ $this, 'flush_acf_cache' ], 10, 2 );
		}

		/**
		 * Get the block content for the field
		 *
		 * @param string    $content
		 * @param string    $field_name
		 * @param string    $field_type
		 * @param mixed     $object_id
		 * @param string    $object_type
		 * @param array     $attributes
		 * @param \WP_Block $block
		 *
		 * @return mixed
		 */
		public function get_block_content( $content, $field_name, $field_type, $object_id, $object_type, $attributes, $block ) {
			if ( 'acf' !== $field_type ) {
				return $content;
			}

			if ( function_exists( 'get_field_object' ) ) {
				$block_value = $this->get_field_value( $field_name, $object_id, $object_type, $attributes, $block );

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				$content = apply_filters( '_meta_field_block_render_dynamic_block', $block_value['value'] ?? '', $block_value, $object_id, $object_type, $attributes, $block );
			} else {
				$content = '<code><em>' . __( 'This data type requires the ACF plugin installed and activated!', 'display-a-meta-field-as-block' ) . '</em></code>';
			}

			return $content;
		}

		/**
		 * Check whether the ACF field is exposed to the REST API
		 *
		 * The field group and the field type both have to have `show_in_rest`.
		 * This is the same rule as the ACF REST API: only the fields of the
		 * field groups that apply to the object are exposed.
		 *
		 * @param mixed      $visible     The current answer.
		 * @param string     $object_type Object type.
		 * @param string     $field_name  Field name.
		 * @param int|string $object_id   Object id.
		 * @param array      $attributes  Block attributes.
		 * @return boolean
		 */
		public function is_rest_visible_field( $visible, $object_type, $field_name, $object_id, $attributes ) {
			// Only the ACF field type is handled here.
			if ( 'acf' !== ( $attributes['fieldType'] ?? '' ) || ! function_exists( 'acf_get_field_groups' ) ) {
				return $visible;
			}

			// Get the field groups that apply to the object.
			$field_groups = $this->get_field_groups_for_object( $object_id, $object_type );

			foreach ( $field_groups as $field_group ) {
				// The field group has to be exposed to the REST API.
				if ( empty( $field_group['show_in_rest'] ) ) {
					continue;
				}

				// Get the fields of the group.
				foreach ( acf_get_fields( $field_group ) as $field ) {
					if ( ( $field['name'] ?? '' ) !== $field_name ) {
						continue;
					}

					// The field type has to be exposed to the REST API.
					$field_type = acf_get_field_type( $field['type'] ?? '' );
					if ( $field_type && ! empty( $field_type->show_in_rest ) ) {
						return true;
					}
				}
			}

			// An unknown field name, or a field that is not exposed to the REST
			// API, is never readable. The provider reads the raw meta value
			// of an unknown field name.
			return false;
		}

		/**
		 * Get the field groups that apply to the object
		 *
		 * @param int|string $object_id   Object id.
		 * @param string     $object_type Object type.
		 * @return array
		 */
		private function get_field_groups_for_object( $object_id, $object_type ) {
			switch ( $object_type ) {
				case 'term':
					$term = get_term( $object_id );
					if ( ! $term || is_wp_error( $term ) ) {
						return [];
					}

					$args = [ 'taxonomy' => $term->taxonomy ];
					break;

				case 'user':
					$args = [ 'user_id' => $object_id ];
					break;

				case 'option':
				case 'setting':
					// A setting field is a field of an options page. The
					// field groups that expose a setting field to the REST
					// API are the setting groups.
					return $this->get_rest_enabled_setting_groups();

				case 'post':
				default:
					$args = [ 'post_id' => $object_id ];
					break;
			}

			return acf_get_field_groups( $args );
		}

		/**
		 * Get the field groups that expose a setting field to the REST API
		 *
		 * A setting field is a field of an options page. The field group has
		 * to be active and exposed to the REST API. This is the rule of the
		 * `mfb/v1/getSettingFields` endpoint: the endpoint lists the REST
		 * enabled global setting fields.
		 *
		 * @return array
		 */
		public function get_rest_enabled_setting_groups() {
			if ( ! function_exists( 'acf_get_field_groups' ) ) {
				return [];
			}

			return array_filter(
				acf_get_field_groups(),
				function ( $field_group ) {
					return ( $field_group['active'] ?? false )
						&& ( $field_group['show_in_rest'] ?? false )
						&& $this->is_setting_group( $field_group );
				}
			);
		}

		/**
		 * Check whether the field group is a setting group
		 *
		 * A setting group is the field group of an options page.
		 *
		 * @param array $field_group The field group.
		 * @return boolean
		 */
		private function is_setting_group( $field_group ) {
			foreach ( (array) ( $field_group['location'] ?? [] ) as $group ) {
				if ( empty( $group ) ) {
					continue;
				}

				foreach ( (array) $group as $rule ) {
					if ( 'options_page' === ( $rule['param'] ?? '' ) && '==' === ( $rule['operator'] ?? '' ) ) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Register custom rest field
		 *
		 * @return void
		 */
		public function register_rest_field() {
			// The ACF REST API switch: the `mfb_acf` field exposes the values
			// of the ACF fields, so it may not be registered when the ACF REST
			// API is switched off.
			if ( function_exists( 'acf_get_setting' ) && ! acf_get_setting( 'rest_api_enabled' ) ) {
				return;
			}

			$object_types = $this->the_plugin_instance->get_component( RestFields::class )->load_public_object_types();
			if ( ! class_exists( \ACF_Rest_Request::class ) ) {
				return;
			}

			if ( $object_types ) {
				register_rest_field(
					$object_types,
					'mfb_acf',
					[
						'get_callback' => [ $this, 'get_rest_field' ],
						'schema'       => array(
							'type' => 'array',
						),
					]
				);
			}
		}

		/**
		 * Get callback for the REST field
		 *
		 * @param array            $data     An array representation of the post, term, or user object.
		 * @param string           $key
		 * @param \WP_REST_Request $request
		 * @param string           $object_sub_type

		 * @return array
		 */
		public function get_rest_field( $data, $key, $request, $object_sub_type ) {
			global $wp_rest_additional_fields;

			$get_callback = $wp_rest_additional_fields[ $object_sub_type ]['acf']['get_callback'] ?? null;
			if ( empty( $get_callback ) ) {
				$get_callback = [ $this, 'load_fields' ];
			}

			$this->set_rest_type( 'mfb_acf' );
			$fields = $get_callback( $data, $key, $request, $object_sub_type );
			$this->set_rest_type( 'mfb_acf', true );

			return $fields;
		}

		/**
		 * Load rest value for the REST field
		 *
		 * @param array            $data     An array representation of the post, term, or user object.
		 * @param string           $key
		 * @param \WP_REST_Request $request
		 * @param string           $object_sub_type

		 * @return array
		 */
		public function load_fields( $data, $key, $request, $object_sub_type ) {
			$fields = [];

			// Object Id.
			$object_id = $data['id'] ?? 0;

			// Parse the current request.
			$acf_request = new \ACF_Rest_Request();
			$acf_request->parse_request( $request );

			// Get the object type.
			$object_type = $acf_request->object_type;

			if ( empty( $object_id ) || empty( $object_type ) ) {
				return $fields;
			}

			$object_sub_type = str_replace( '-revision', '', $object_sub_type );

			// Get all field groups for the current object.
			$field_groups = $this->get_field_groups_by_id( $object_id, $object_type, $object_sub_type, $acf_request );
			if ( empty( $field_groups ) ) {
				return $fields;
			}

			// Determine the ACF ID string for the current object.
			$post_id = $this->get_acf_object_id( $object_id, $object_type );

			// Loop through the fields within all applicable field groups and add the fields to the response.
			foreach ( $field_groups as $field_group ) {
				// Get all fields for this field group that are rest enabled.
				$acf_fields = array_filter(
					acf_get_fields( $field_group ),
					function ( $field ) {
						$field_type = acf_get_field_type( $field['type'] );
						return isset( $field_type->show_in_rest ) && $field_type->show_in_rest;
					}
				);

				// The filter of the ACF REST API: a field that the filter
				// removes is not exposed.
				$resource   = [
					'type'     => $object_type,
					'sub_type' => $acf_request->object_sub_type,
					'id'       => $object_id,
				];
				$acf_fields = (array) apply_filters( 'acf/rest/get_fields', $acf_fields, $resource, $acf_request->http_method );

				foreach ( $acf_fields as $field ) {
					$value = acf_get_value( $post_id, $field );

					// Format the field value according to the request params.
					$format                   = $request->get_param( 'acf_format' ) ?: acf_get_setting( 'rest_api_format' );
					$value                    = acf_format_value_for_rest( $value, $post_id, $field, $format );
					$fields[ $field['name'] ] = $value;
				}
			}

			return $fields;
		}

		/**
		 * Get all field groups for a given object.
		 *
		 * @param integer           $object_id
		 * @param string            $object_type     'user', 'term', or 'post'
		 * @param string|null       $object_sub_type The post type or taxonomy. When an $object_type of 'user' is in play, this can be ignored.
		 * @param \ACF_Rest_Request $acf_request
		 *
		 * @return array An array of matching field groups.
		 */
		private function get_field_groups_by_id( $object_id, $object_type, $object_sub_type, $acf_request ) {
			// When dealing with a term, we need the taxonomy in order to look up the relevant field groups.
			// The taxonomy is expected in the $object_sub_type variable but when building our schema, this isn't readily available.
			// This block ensures the taxonomy is set when not passed in.
			if ( 'term' === $object_type && null === $object_sub_type ) {
				$term = get_term( $object_id );
				if ( ! $term instanceof \WP_Term ) {
					return [];
				}

				$object_sub_type = $term->taxonomy;
			}

			switch ( $object_type ) {
				case 'user':
					$args = [
						'user_id' => $object_id,
						'rest'    => true,
					];
					break;
				case 'term':
					$args = [ 'taxonomy' => $object_sub_type ];
					break;
				case 'comment':
					$comment   = get_comment( $object_id );
					$post_type = get_post_type( $comment->comment_post_ID );
					$args      = [ 'comment' => $post_type ];
					break;
				case 'post':
				default:
					$args            = [ 'post_id' => $object_id ];
					$child_rest_base = $acf_request->get_url_param( 'child_rest_base' );
					if ( $child_rest_base && 'post' === $object_type ) {
						$args['post_type'] = $object_sub_type;
					}
			}

			// Only return field groups that are configured to show in REST.
			return array_filter(
				acf_get_field_groups( $args ),
				function ( $group ) {
					return $group['show_in_rest'];
				}
			);
		}

		/**
		 * Get the ACF object id
		 *
		 * @param int    $object_id
		 * @param string $object_type
		 *
		 * @return int|string
		 */
		private function get_acf_object_id( $object_id, $object_type ) {
			$formats = array(
				'user'    => 'user_%s',
				'term'    => 'term_%s',
				'comment' => 'comment_%s',
			);

			return isset( $formats[ $object_type ] ) ? sprintf( $formats[ $object_type ], $object_id ) : $object_id;
		}

		/**
		 * Don't format fields for rest by default
		 *
		 * @return string
		 */
		public function api_format() {
			return 'light';
		}

		/**
		 * Filter the formatted value for a given field.
		 *
		 * @param mixed      $value_formatted The formatted value.
		 * @param string|int $post_id The post ID of the current object.
		 * @param array      $field The field array.
		 * @param mixed      $raw_value The raw/unformatted value.
		 *
		 * @return mixed
		 */
		public function format_value_for_rest( $value_formatted, $post_id, $field, $raw_value ) {
			if ( apply_filters( '_meta_field_block_is_mfb_acf_request', (bool) $this->rest_types ) ) {
				$simple_value_formatted = $this->render_field( $value_formatted, $post_id, $field, $raw_value );

				return apply_filters(
					'meta_field_block_acf_field_format_value_for_rest',
					[
						'simple_value_formatted' => meta_field_block_sanitize_rest_value( $simple_value_formatted ),
						'value_formatted'        => meta_field_block_sanitize_rest_value( $value_formatted ),
						'value'                  => meta_field_block_sanitize_rest_value( $raw_value ),
						'field'                  => $field,
					],
					$post_id
				);
			}

			return $value_formatted;
		}

		/**
		 * Get field value for front end by object id and field name.
		 *
		 * @param string     $field_name
		 * @param int/string $object_id
		 * @param string     $object_type
		 * @param array      $attributes
		 * @param WP_Block   $block
		 *
		 * @return mixed
		 */
		public function get_field_value( $field_name, $object_id, $object_type, $attributes, $block ) {
			// Get the id with object type.
			$object_id_with_type = $this->get_object_id_with_type( $object_id, $object_type, $field_name );

			$field_object = get_field_object( $field_name, $object_id_with_type, false, true );

			if ( ! $field_object ) {
				// Field key cache.
				$cache_key = 'field_key';

				// Get from the cache.
				$cache_data = wp_cache_get( $cache_key, 'mfb' );

				if ( false === $cache_data ) {
					$cache_data = [];
				}

				if ( isset( $cache_data[ $field_name ] ) ) {
					$field_key = $cache_data[ $field_name ];
				} else {
					$field_key = $this->get_field_key( $field_name, $object_id_with_type );

					// Update cache.
					if ( ! empty( $field_key ) ) {
						$cache_data[ $field_name ] = $field_key;
						wp_cache_set( $cache_key, $cache_data, 'mfb' );
					}
				}

				if ( $field_key ) {
					$field_object = get_field_object( $field_key, $object_id_with_type, false, true );
				}

				if ( ! $field_object ) {
					// Get a dummy field. The field name is kept so the
					// `meta_field_block_get_acf_field` filter still runs for a
					// field name that no ACF field defines.
					$field_object = acf_get_valid_field(
						array(
							'name' => $field_name,
							'key'  => '',
							'type' => '',
						)
					);

					if ( $this->is_acf_field_name( $field_name ) ) {
						// Get value for field.
						$field_object['value'] = acf_get_value( $object_id_with_type, $field_object );
					} else {
						// The raw meta value of an unknown field name is never
						// readable.
						$field_object['value'] = '';
					}
				}
			}

			// Field with raw value.
			$field = $field_object;

			// Get raw value first.
			$raw_value = $field_object['value'] ?? '';

			// Format it.
			$field_object['value'] = acf_format_value( $raw_value, $object_id_with_type, $field_object );

			// If strict mode is on, validate the value to protect private fields.
			if ( $this->the_plugin_instance->get_component( MetaVisibility::class )->has_strict_mode() ) {
				$field_group = acf_get_field_group( $field_object['parent'] ?? 0 );
				if ( ! $field_group || empty( $field_group['show_in_rest'] ) ) {
					$field_object['value'] = '';
				}
			}

			// Mark it as formatted.
			$field_object['is_formatted'] = true;

			return [
				'value' => $this->render_field(
					$field_object['value'],
					$object_id,
					$field_object,
					$raw_value,
					$object_type,
					[
						'attributes' => $attributes,
						'block'      => $block,
					]
				),
				'field' => $field,
			];
		}

		/**
		 * Get the object id with type
		 *
		 * @param int    $object_id
		 * @param string $object_type
		 * @param string $field_name
		 * @return mixed
		 */
		public function get_object_id_with_type( $object_id, $object_type, $field_name ) {
			if ( ! in_array( $object_type, [ 'post', 'term', 'user' ], true ) ) {
				$object_id_with_type = $object_type;
			} else {
				$object_id_with_type = in_array( $object_type, [ 'term', 'user' ], true ) ? $object_type . '_' . $object_id : $object_id;
			}

			return $object_id_with_type;
		}

		/**
		 * Check whether the field name is the name of an ACF field
		 *
		 * The ACF field type reads the value of an ACF field. A field name
		 * that no ACF field defines is not an ACF field, so the raw meta
		 * value of that name is never readable.
		 *
		 * The fields of the database and the fields of the field groups
		 * that are registered in code are the ACF fields.
		 *
		 * @param string $field_name The field name.
		 * @return boolean
		 */
		private function is_acf_field_name( $field_name ) {
			if ( empty( $field_name ) ) {
				return false;
			}

			// The fields of the database.
			foreach ( $this->get_all_fields() as $field ) {
				if ( ( $field['name'] ?? '' ) === $field_name ) {
					return true;
				}
			}

			// The fields of the field groups that are registered in code.
			foreach ( acf_get_field_groups() as $field_group ) {
				if ( empty( $field_group['key'] ) || ! acf_have_local_fields( $field_group['key'] ) ) {
					continue;
				}

				foreach ( (array) acf_get_fields( $field_group ) as $field ) {
					if ( ( $field['name'] ?? '' ) === $field_name ) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Get field key by name.
		 *
		 * @param string     $field_name
		 * @param int|string $object_id
		 *
		 * @return boolean|string
		 */
		private function get_field_key( $field_name, $object_id ) {
			$fields = $this->get_all_fields();

			$filtered_fields = array_filter(
				$fields,
				function ( $field_value ) use ( $field_name ) {
					return $field_name === $field_value['name'] ?? '';
				}
			);

			switch ( count( $filtered_fields ) ) {
				case 0:
					return false;
				case 1:
					return current( $filtered_fields )['key'] ?? '';
			}

			// More than 1 items.
			$field_groups_ids = array();
			$field_groups     = acf_get_field_groups(
				array(
					'post_id' => $object_id,
				)
			);

			foreach ( $field_groups as $field_group ) {
				$field_groups_ids[] = $field_group['ID'];
			}

			// Check if field is part of one of the field groups, return the first one.
			foreach ( $filtered_fields as $field ) {
				if ( in_array( $field['parent'] ?? 0, $field_groups_ids, true ) ) {
					return $field['key'] ?? '';
				}
			}

			return false;
		}

		/**
		 * Get all ACF fields
		 *
		 * @return array
		 */
		private function get_all_fields() {
			// Try cache.
			$cache_key = 'get_all_acf_fields';
			$fields    = wp_cache_get( $cache_key, 'mfb' );
			if ( $fields === false ) {
				// Query posts.
				$posts = get_posts(
					array(
						'posts_per_page'         => -1,
						'post_type'              => 'acf-field',
						'orderby'                => 'menu_order',
						'order'                  => 'ASC',
						// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
						'suppress_filters'       => true, // DO NOT allow third-party to modify the query.
						'cache_results'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'post_status'            => array( 'publish' ),
					)
				);

				// Loop over posts and populate array of fields.
				$fields = array();
				foreach ( $posts as $post ) {
					// Unserialize post_content.
					$field = (array) maybe_unserialize( $post->post_content );

					// Update attributes.
					$field['ID']         = $post->ID;
					$field['key']        = $post->post_name;
					$field['label']      = $post->post_title;
					$field['name']       = $post->post_excerpt;
					$field['menu_order'] = $post->menu_order;
					$field['parent']     = $post->post_parent;

					$fields[] = $field;
				}

				// Update cache.
				if ( ! empty( $fields ) ) {
					wp_cache_set( $cache_key, $fields, 'mfb' );
				}
			}

			// Return fields.
			return $fields;
		}

		/**
		 * Render the field
		 *
		 * @param object $value
		 * @param mixed  $object_id
		 * @param array  $field
		 * @param mixed  $raw_value
		 * @param string $object_type
		 * @param array  $args
		 *
		 * @return string
		 */
		public function render_field( $value, $object_id, $field, $raw_value, $object_type = '', $args = [] ) {
			// Get the value for rendering.
			$field_value = $this->render_acf_field( $value, $object_id, $field, $raw_value );

			return apply_filters( 'meta_field_block_get_acf_field', $field_value, $object_id, $field, $raw_value, $object_type, $args );
		}

		/**
		 * Display value for ACF fields
		 *
		 * @param mixed $value
		 * @param int   $post_id
		 * @param array $field
		 * @param array $raw_value
		 * @return string
		 */
		public function render_acf_field( $value, $post_id, $field, $raw_value ) {
			$field_value = $value;

			$field_type = $field['type'] ?? '';
			if ( $field_type ) { // Not flexible item.
				$format_func = 'format_field_' . $field_type;
				if ( is_callable( [ $this, $format_func ] ) ) {
					$field_value = $this->{$format_func}( $value, $field, $post_id, $raw_value );
				} elseif ( in_array( $field_type, [ 'date_picker', 'time_picker', 'date_time_picker' ], true ) ) {
					$field_value = $this->format_field_datetime( $value, $field, $post_id, $raw_value );
				}

				$field_value = is_array( $field_value ) || is_object( $field_value ) ? '<code><em>' . __( 'This data type is not supported! Please contact the author for help.', 'display-a-meta-field-as-block' ) . '</em></code>' : $field_value;
			}

			return $field_value;
		}

		/**
		 * Format image field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_image( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			if ( $value ) {
				if ( is_numeric( $value ) || is_array( $value ) ) {
					$image_id = is_numeric( $value ) ? $value : ( is_array( $value ) ? ( $value['ID'] ?? 0 ) : 0 );
				} else {
					$image_id = $raw_value;
				}

				$image_size = $field['preview_size'] ?? 'full';
				if ( $image_id ) {
					$field_value = wp_get_attachment_image( $image_id, $image_size );
				}
			}

			return $field_value;
		}

		/**
		 * Format link field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_link( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			if ( $value ) {
				if ( ! is_array( $value ) ) {
					$value = $raw_value;
				}

				if ( is_array( $value ) ) {
					$value = wp_parse_args(
						$value,
						[
							'title'  => '',
							'url'    => '',
							'target' => '',
						]
					);

					if ( empty( $value['url'] ) ) {
						$field_value = '';
					} else {
						$value['title'] = ! empty( $value['title'] ) ? $value['title'] : $value['url'];
						$rel            = '_blank' === $value['target'] ? ' rel="noreferrer noopener"' : '';
						$field_value    = sprintf( '<a href="%1$s" target="%3$s"%4$s>%2$s</a>', $value['url'], $value['title'], $value['target'], $rel );
					}
				}
			}

			return $field_value;
		}

		/**
		 * Format page_link field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_page_link( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			$value        = ! is_array( $raw_value ) ? [ $raw_value ] : $raw_value;
			$value_markup = array_filter(
				array_map(
					function ( $item ) {
						return $this->get_page_link( $item );
					},
					$value
				)
			);

			if ( count( $value_markup ) === 0 ) {
				$field_value = '';
			} elseif ( count( $value_markup ) > 1 ) {
				$field_value = '<ul><li>' . implode( '</li><li>', $value_markup ) . '</li></ul>';
			} else {
				$field_value = $value_markup[0];
			}

			return $field_value;
		}

		/**
		 * Format post_object field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_post_object( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			$post_array = ! is_array( $value ) ? [ $value ] : $value;

			$post_array_markup = array_filter(
				array_map(
					function ( $post ) {
							return $this->get_post_link( $post );
					},
					$post_array
				)
			);

			if ( count( $post_array_markup ) === 0 ) {
				$field_value = '';
			} elseif ( count( $post_array_markup ) > 1 ) {
				$field_value = '<ul><li>' . implode( '</li><li>', $post_array_markup ) . '</li></ul>';
			} else {
				$field_value = $post_array_markup[0];
			}

			return $field_value;
		}

		/**
		 * Format relationship field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_relationship( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			$post_array = ! is_array( $value ) ? [ $value ] : $value;

			$post_array_markup = array_filter(
				array_map(
					function ( $post ) {
						return $this->get_post_link( $post );
					},
					$post_array
				)
			);

			$field_value = count( $post_array_markup ) > 0 ? '<ul><li>' . implode( '</li><li>', $post_array_markup ) . '</li></ul>' : '';

			return $field_value;
		}

		/**
		 * Format taxonomy field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_taxonomy( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			$term_array = ! is_array( $value ) ? [ $value ] : $value;

			$term_array_markup = array_filter(
				array_map(
					function ( $term ) {
						return $this->get_term_link( $term );
					},
					$term_array
				)
			);

			if ( count( $term_array_markup ) === 0 ) {
				$field_value = '';
			} elseif ( count( $term_array_markup ) > 1 ) {
				$field_value = '<ul><li>' . implode( '</li><li>', $term_array_markup ) . '</li></ul>';
			} else {
				$field_value = $term_array_markup[0];
			}

			return $field_value;
		}

		/**
		 * Format user field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_user( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			$user_array = [];
			if ( is_array( $value ) ) {
				if ( isset( $value['display_name'] ) ) {
					// Return format as array and only 1 item.
					$user_array = [ $value ];
				} else {
					$user_array = $value;
				}
			} else {
				$user_array = [ $value ];
			}

			$user_array_markup = array_filter(
				array_map(
					function ( $user ) {
						return $this->get_user_link( $user );
					},
					is_array( $user_array ) ? $user_array : []
				)
			);

			if ( count( $user_array_markup ) === 0 ) {
				$field_value = '';
			} elseif ( count( $user_array_markup ) > 1 ) {
				$field_value = '<ul><li>' . implode( '</li><li>', $user_array_markup ) . '</li></ul>';
			} else {
				$field_value = $user_array_markup[0];
			}

			return $field_value;
		}

		/**
		 * Render a page-link value as a link
		 *
		 * The value of a page-link field is a post id or an url. An url that
		 * belongs to a post is rendered as the link of that post, so the post
		 * is only rendered when the visitor may read it.
		 *
		 * @param mixed $item The page-link value.
		 * @return string
		 */
		private function get_page_link( $item ) {
			if ( is_numeric( $item ) ) {
				return $this->get_post_link( $item );
			}

			if ( is_array( $item ) ) {
				if ( ! empty( $item['ID'] ) ) {
					return $this->get_post_link( $item );
				}

				$item = $item['url'] ?? '';
			}

			if ( ! is_string( $item ) || ! $item ) {
				return '';
			}

			$url = esc_url( $item );
			if ( ! $url ) {
				return '';
			}

			$post_id = url_to_postid( $url );
			if ( $post_id ) {
				return $this->get_post_link( $post_id );
			}

			return sprintf( '<a class="post-link" href="%1$s">%1$s</a>', $url );
		}

		/**
		 * Render a post as link
		 *
		 * The post is only rendered when the visitor may read it: the title
		 * and the url of a post that the visitor may not read are not
		 * disclosed.
		 *
		 * @param int|WP_Post $post The post id or the post object.
		 * @return string
		 */
		private function get_post_link( $post ) {
			$visibility  = $this->the_plugin_instance->get_component( MetaVisibility::class );
			$post_object = $visibility->get_readable_post( $post );
			if ( ! $post_object ) {
				return '';
			}

			$url = esc_url( get_permalink( $post_object ) );
			if ( ! $url ) {
				return '';
			}

			return sprintf(
				'<a class="post-link" href="%1$s" rel="bookmark">%2$s</a>',
				$url,
				esc_html( get_the_title( $post_object ) )
			);
		}

		/**
		 * Render a term as link
		 *
		 * The term is only rendered when the visitor may read it: the name and
		 * the url of a term that the visitor may not read are not disclosed.
		 *
		 * @param int|WP_Term $term The term id or the term object.
		 * @return string
		 */
		private function get_term_link( $term ) {
			$visibility  = $this->the_plugin_instance->get_component( MetaVisibility::class );
			$term_object = $visibility->get_readable_term( $term );
			if ( ! $term_object ) {
				return '';
			}

			$term_link = get_term_link( $term_object );
			if ( is_wp_error( $term_link ) ) {
				return '';
			}

			return sprintf( '<a class="term-link" href="%1$s">%2$s</a>', esc_url( $term_link ), esc_html( $term_object->name ) );
		}

		/**
		 * Render a user as link
		 *
		 * The user is only rendered when the visitor may read it: the display
		 * name and the author url of a user that the visitor may not read are
		 * not disclosed.
		 *
		 * @param int|WP_User $user The user id or the user object.
		 * @return string
		 */
		private function get_user_link( $user ) {
			$visibility  = $this->the_plugin_instance->get_component( MetaVisibility::class );
			$user_object = $visibility->get_readable_user( $user );
			if ( ! $user_object ) {
				return '';
			}

			$user_display_name = $user_object->display_name ?? '';
			if ( ! $user_display_name ) {
				return '';
			}

			return sprintf( '<a class="user-link" href="%1$s">%2$s</a>', esc_url( get_author_posts_url( $user_object->ID ) ), esc_html( $user_display_name ) );
		}

		/**
		 * Format datetime fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return mixed
		 */
		public function format_field_datetime( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			if ( $value ) {
				$field_type    = $field['type'] ?? '';
				$rest_format   = '';
				$return_format = '';
				if ( 'date_picker' === $field_type ) {
					$rest_format   = 'Ymd';
					$return_format = $field['return_format'] ?? '';
				} elseif ( 'time_picker' === $field_type ) {
					$rest_format   = 'H:i:s';
					$return_format = $field['return_format'] ?? '';
				} elseif ( 'date_time_picker' === $field_type ) {
					$rest_format   = 'Y-m-d H:i:s';
					$return_format = $field['return_format'] ?? '';
				}

				if ( $rest_format && $return_format ) {
					$date = \DateTime::createFromFormat( $rest_format, $value );

					if ( $date ) {
						$field_value = $date->format( $return_format );
					}
				}
			}

			return $field_value;
		}

		/**
		 * Format true_false fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_true_false( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			$on_text  = $field['ui_on_text'] ?? '';
			$off_text = $field['ui_off_text'] ?? '';

			if ( empty( $on_text ) && empty( $off_text ) ) {
				$on_text  = _x( 'Yes', 'The display text for the "true" value of the true_false ACF field type', 'display-a-meta-field-as-block' );
				$off_text = _x( 'No', 'The display text for the "false" value of the true_false ACF field type', 'display-a-meta-field-as-block' );
			}

			// Deprecated filters.
			$on_text  = apply_filters( 'meta_field_block_acf_field_true_false_on_text', $on_text, $field, $value, $post_id );
			$off_text = apply_filters( 'meta_field_block_acf_field_true_false_off_text', $off_text, $field, $value, $post_id );

			// New fitlers.
			$on_text  = apply_filters( 'meta_field_block_true_false_on_text', $on_text, $field['name'] ?? '', $field, $post_id, $value );
			$off_text = apply_filters( 'meta_field_block_true_false_off_text', $off_text, $field['name'] ?? '', $field, $post_id, $value );

			return $field_value ? $on_text : $off_text;
		}

		/**
		 * Format checkbox fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_checkbox( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			// Get item separator.
			$separator = $this->choice_field_separator( $field, $post_id, $value );

			if ( $value ) {
				if ( is_array( $value ) ) {
					$refine_value = array_filter(
						array_map(
							function ( $item ) {
								$return_value = '';
								if ( $item ) {
									// Return format as both
									if ( is_array( $item ) ) {
										$return_value = $item['value'] ?? '' ? $item['value'] : '';
									} else {
										$return_value = $item;
									}
								}

								return $return_value;
							},
							$value
						)
					);

					if ( $refine_value ) {
						$field_value = '<span class="value-item">' . implode( '</span>' . $separator . '<span class="value-item">', $refine_value ) . '</span>';
					}
				}
			} else {
				$field_value = '';
			}

			return $field_value;
		}

		/**
		 * Separator for choice field
		 *
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $value
		 * @return string
		 */
		private function choice_field_separator( $field, $post_id, $value ) {
			return apply_filters( 'meta_field_block_acf_field_choice_item_separator', ', ', $field['name'] ?? '', $field, $post_id, $value );
		}

		/**
		 * Format radio fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_radio( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			if ( $value ) {
				if ( is_array( $value ) ) {
					$field_value = $value['value'] ?? '';
				}
			} else {
				$field_value = '';
			}

			return $field_value;
		}

		/**
		 * Format button group fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_button_group( $value, $field, $post_id, $raw_value ) {
			return $this->format_field_radio( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Format select fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_select( $value, $field, $post_id, $raw_value ) {
			$field_value = $value;

			// Get item separator.
			$separator = $this->choice_field_separator( $field, $post_id, $value );

			$value_array = [];
			if ( is_array( $value ) ) {
				// Single value but the return format is both.
				if ( isset( $value['value'] ) ) {
					// Return format as array and only 1 item.
					$value_array = [ $value ];
				} else {
					$value_array = $value;
				}
			} else {
				$value_array = [ $value ];
			}

			if ( $value_array ) {
				$refine_value = array_filter(
					array_map(
						function ( $item ) {
							$return_value = '';
							if ( $item ) {
								// Return format as both
								if ( is_array( $item ) ) {
									$return_value = $item['value'] ?? '' ? $item['value'] : '';
								} else {
									$return_value = $item;
								}
							}

							return $return_value;
						},
						$value_array
					)
				);

				if ( $refine_value ) {
					$field_value = '<span class="value-item">' . implode( '</span>' . $separator . '<span class="value-item">', $refine_value ) . '</span>';
				}
			} else {
				$field_value = '';
			}

			return $field_value;
		}

		/**
		 * Format textarea
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_textarea( $value, $field, $post_id, $raw_value ) {
			if ( $field['is_formatted'] ?? false ) {
				return $value;
			}

			if ( $value ) {
				if ( 'wpautop' === ( $field['new_lines'] ?? '' ) ) {
					$field_value = wpautop( $value );
				} elseif ( 'br' === ( $field['new_lines'] ?? '' ) ) {
					$field_value = nl2br( $value );
				} else {
					$field_value = $value;
				}
			} else {
				$field_value = '';
			}

			return $field_value;
		}

		/**
		 * Format wysiwyg
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_wysiwyg( $value, $field, $post_id, $raw_value ) {
			if ( $field['is_formatted'] ?? false ) {
				return $value;
			}

			if ( $value ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				$field_value = apply_filters( 'acf_the_content', $value );

				// Follow the_content function in /wp-includes/post-template.php.
				$field_value = str_replace( ']]>', ']]&gt;', $field_value );
			} else {
				$field_value = '';
			}

			return $field_value;
		}

		/**
		 * Flush the server cache for ACF fields
		 *
		 * @param int     $post_id
		 * @param WP_Post $post
		 * @return void
		 */
		public function flush_acf_cache( $post_id, $post ) {
			if ( ! in_array( $post->post_type, array( 'acf-field', 'acf-field-group' ), true ) ) {
				return;
			}

			wp_cache_delete( 'field_key', 'mfb' );
			wp_cache_delete( 'get_all_acf_fields', 'mfb' );
		}

		/**
		 * Update the type of current request
		 *
		 * @param string  $type
		 * @param boolean $is_remove
		 * @return void
		 */
		public function set_rest_type( $type, $is_remove = false ) {
			$supported_types = [ 'mfb_acf', 'acf_key', 'settings' ];

			if ( ! in_array( $type, $supported_types, true ) ) {
				return;
			}

			if ( $is_remove ) {
				$this->rest_types = array_values(
					array_diff( $this->rest_types, [ $type ] )
				);
			} elseif ( ! in_array( $type, $this->rest_types, true ) ) {
				$this->rest_types[] = $type;
			}
		}
	}
endif;

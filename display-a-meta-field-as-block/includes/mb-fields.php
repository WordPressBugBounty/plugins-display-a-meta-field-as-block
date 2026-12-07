<?php
/**
 * The MBFields
 *
 * @package   MetaFieldBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2025, Phi Phan
 */

namespace MetaFieldBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( MBFields::class ) ) :
	/**
	 * The MBFields class.
	 */
	class MBFields extends CoreComponent {
		private $media_fields = [
			'media',
			'file',
			'file_upload',
			'file_advanced',
			'image',
			'image_upload',
			'image_advanced',
			'plupload_image',
			'thickbox_image',
		];

		private $no_value_fields = [
			'heading',
			'custom_html',
			'divider',
			'button',
		];

		private $embeded_fields = [
			'oembed',
			'map',
			'osm',
		];

		/**
		 * For simple fields, we can use the same separator for all fields.
		 */
		private $simple_field_types = [ 'text', 'url', 'email', 'range', 'number', 'slider', 'date', 'datetime', 'time' ];

		/**
		 * List of field types that will be ignored when cloning enabled.
		 *
		 * @var array
		 */
		private $ignored_clone_fields = [ 'oembed', 'image', 'image_advanced', 'image_upload', 'image_single', 'video', 'post', 'taxonomy', 'taxonomy_advanced', 'user', 'checkbox', 'switch', 'checkbox_list', 'radio', 'select', 'select_advanced', 'button_group', 'autocomplete', 'image_select' ];

		/**
		 * The ids of the Meta Box fields that are hidden from the REST API.
		 *
		 * The ids are the same for every item of a REST response, so they are
		 * collected once per request. Null when they have not been collected
		 * yet.
		 *
		 * @var array|null
		 */
		private $hidden_meta_box_field_ids;

		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Get block content.
			add_filter( '_meta_field_block_get_block_content_by_provider', [ $this, 'get_block_content' ], 10, 7 );

			// Tell the access control which Meta Box fields are exposed to the REST API.
			add_filter( 'meta_field_block_is_rest_visible', [ $this, 'is_rest_visible_field' ], 10, 5 );

			// Register custom rest fields.
			add_action( 'rest_api_init', [ $this, 'register_rest_field' ] );

			// Format special fields for rest.
			add_filter( '_mb_field_format_value_for_rest', [ $this, 'format_value_for_rest' ], 10, 5 );

			// Remove the hidden fields from the native Meta Box REST field.
			add_filter( 'rest_request_after_callbacks', [ $this, 'remove_hidden_fields_from_native_rest_field' ], 100, 3 );
		}

		/**
		 * Remove the hidden fields from the native Meta Box REST field
		 *
		 * Meta Box exposes the values of its fields in the `meta_box` field of
		 * the REST responses. The child fields of a group are part of the
		 * value of the group, so a field with `hide_from_rest` is exposed when
		 * it is a child field of a group.
		 *
		 * A single-object response carries the `meta_box` field at the top
		 * level of the data, a collection response carries it on every item.
		 * The registry of the Meta Box fields is only walked when the response
		 * carries the field, and the hidden field ids are collected once per
		 * request.
		 *
		 * @param \WP_REST_Response $response The REST response.
		 * @param array             $handler  The route handler.
		 * @param \WP_REST_Request  $request  The REST request.
		 *
		 * @return \WP_REST_Response
		 */
		public function remove_hidden_fields_from_native_rest_field( $response, $handler, $request ) {
			if ( ! $response instanceof \WP_REST_Response ) {
				return $response;
			}

			$data = $response->get_data();
			if ( ! is_array( $data ) ) {
				return $response;
			}

			if ( isset( $data['meta_box'] ) ) {
				$data['meta_box'] = $this->get_meta_box_without_hidden_values( $data['meta_box'] );
				$response->set_data( $data );

				return $response;
			}

			// The items of a collection response.
			foreach ( $data as $key => $item ) {
				if ( ! is_array( $item ) || ! isset( $item['meta_box'] ) ) {
					continue;
				}

				$data[ $key ]['meta_box'] = $this->get_meta_box_without_hidden_values( $item['meta_box'] );
			}

			$response->set_data( $data );

			return $response;
		}

		/**
		 * Get the `meta_box` values of one response item without the hidden fields
		 *
		 * @param mixed $meta_box The `meta_box` values of the item.
		 * @return mixed
		 */
		private function get_meta_box_without_hidden_values( $meta_box ) {
			if ( ! is_array( $meta_box ) ) {
				return $meta_box;
			}

			$hidden_field_ids = $this->get_hidden_meta_box_field_ids();
			if ( empty( $hidden_field_ids ) ) {
				return $meta_box;
			}

			return $this->remove_hidden_meta_box_values( $meta_box, $hidden_field_ids );
		}

		/**
		 * Get the ids of the Meta Box fields that are hidden from the REST API
		 *
		 * @return array
		 */
		private function get_hidden_meta_box_field_ids() {
			if ( null !== $this->hidden_meta_box_field_ids ) {
				return $this->hidden_meta_box_field_ids;
			}

			$this->hidden_meta_box_field_ids = [];
			if ( ! function_exists( 'rwmb_get_registry' ) ) {
				return $this->hidden_meta_box_field_ids;
			}

			$registry = rwmb_get_registry( 'meta_box' );
			foreach ( $registry->all() as $meta_box ) {
				$fields = $meta_box->meta_box['fields'] ?? [];
				if ( is_array( $fields ) ) {
					$this->collect_hidden_meta_box_field_ids( $fields, $this->hidden_meta_box_field_ids );
				}
			}

			return $this->hidden_meta_box_field_ids;
		}

		/**
		 * Collect the ids of the hidden Meta Box fields
		 *
		 * @param array $fields           The field definitions.
		 * @param array $hidden_field_ids The hidden field ids, passed by reference.
		 *
		 * @return void
		 */
		private function collect_hidden_meta_box_field_ids( array $fields, array &$hidden_field_ids ) {
			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				if ( ! empty( $field['hide_from_rest'] ) ) {
					if ( ! empty( $field['id'] ) ) {
						$hidden_field_ids[ $field['id'] ] = true;
					}
					continue;
				}

				if ( ! empty( $field['fields'] ) && is_array( $field['fields'] ) ) {
					$this->collect_hidden_meta_box_field_ids( $field['fields'], $hidden_field_ids );
				}
			}
		}

		/**
		 * Remove the hidden fields from the values of the native Meta Box field
		 *
		 * @param array $values           The values.
		 * @param array $hidden_field_ids The hidden field ids.
		 *
		 * @return array
		 */
		private function remove_hidden_meta_box_values( array $values, array $hidden_field_ids ) {
			foreach ( $values as $key => $value ) {
				if ( is_string( $key ) && isset( $hidden_field_ids[ $key ] ) ) {
					unset( $values[ $key ] );
					continue;
				}

				if ( is_array( $value ) ) {
					$values[ $key ] = $this->remove_hidden_meta_box_values( $value, $hidden_field_ids );
				}
			}

			return $values;
		}

		/**
		 * Check whether the Meta Box field is exposed to the REST API
		 *
		 * A field with `hide_from_rest` is not exposed to the REST API.
		 * This is the same rule as the Meta Box REST API.
		 *
		 * @param mixed      $visible     The current answer.
		 * @param string     $object_type Object type.
		 * @param string     $field_name  Field name.
		 * @param int|string $object_id   Object id.
		 * @param array      $attributes  Block attributes.
		 * @return boolean
		 */
		public function is_rest_visible_field( $visible, $object_type, $field_name, $object_id, $attributes ) {
			// Only the Meta Box field type is handled here.
			if ( 'mb' !== ( $attributes['fieldType'] ?? '' ) || ! function_exists( 'rwmb_get_field_settings' ) ) {
				return $visible;
			}

			// Get the field.
			$args  = $object_type ? [ 'object_type' => $object_type ] : '';
			$field = rwmb_get_field_settings( $field_name, $args, $object_id );

			// An unknown field name is never exposed to the REST API.
			if ( ! $field ) {
				return false;
			}

			// A field with hide_from_rest is not exposed to the REST API.
			return empty( $field['hide_from_rest'] );
		}

		/**
		 * Get the block content for the field
		 *
		 * @param string   $content
		 * @param string   $field_name
		 * @param string   $field_type
		 * @param mixed    $object_id
		 * @param string   $object_type
		 * @param array    $attributes
		 * @param WP_Block $block
		 *
		 * @return mixed
		 */
		public function get_block_content( $content, $field_name, $field_type, $object_id, $object_type, $attributes, $block ) {
			if ( 'mb' !== $field_type ) {
				return $content;
			}

			if ( function_exists( 'rwmb_get_value' ) ) {
				$block_value = $this->get_field_value( $field_name, $object_id, $object_type, $attributes, $block );

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				$content = apply_filters( '_meta_field_block_render_dynamic_block', $block_value['value'] ?? '', $block_value, $object_id, $object_type, $attributes, $block );
			} else {
				$content = '<code><em>' . __( 'This data type requires the Meta Box plugin installed and activated!', 'display-a-meta-field-as-block' ) . '</em></code>';
			}

			return $content;
		}

		/**
		 * Register custom rest field for metabox
		 *
		 * @return void
		 */
		public function register_rest_field() {
			$object_types = $this->the_plugin_instance->get_component( RestFields::class )->load_public_object_types();
			if ( $object_types ) {
				register_rest_field(
					$object_types,
					'mb',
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
		 * Get rest value for metabox
		 *
		 * @param array            $data
		 * @param string           $key
		 * @param \WP_REST_Request $request
		 * @return array
		 */
		public function get_rest_field( $data, $key, $request ) {
			$values = [];
			if ( ! function_exists( 'rwmb_get_value' ) ) {
				return $values;
			}

			$object_type = $this->the_plugin_instance->get_component( RestFields::class )->get_rest_object_type( $data, $request );
			$object_id   = $data['id'] ?? 0;

			return $this->get_rest_values( $object_id, $object_type );
		}

		/**
		 * Build rest values for objects
		 *
		 * @param mixed  $object_id
		 * @param string $object_type
		 * @return array
		 */
		public function get_rest_values( $object_id, $object_type = 'post' ) {
			$values = [];
			if ( ! function_exists( 'rwmb_get_value' ) ) {
				return $values;
			}

			$args   = [ 'object_type' => $object_type ];
			$fields = rwmb_get_object_fields( $object_id, $object_type );

			// Remove fields with with hide_from_rest = true or has no values.
			$fields = array_filter(
				$fields,
				function ( $field ) {
					return empty( $field['hide_from_rest'] ) && ! empty( $field['id'] ) && ! in_array( $field['type'], $this->no_value_fields, true );
				}
			);

			foreach ( $fields as $field ) {
				$value = rwmb_get_value( $field['id'], $args, $object_id );
				$value = $this->normalize_value( $field, $value, $args, $object_id );

				// Save option name for setting object type.
				if ( 'setting' === $object_type ) {
					$field['option_name'] = $object_id;
				}

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				$values[ $field['id'] ] = apply_filters( '_mb_field_format_value_for_rest', $value, $object_id, $field, $value, $args );
			}

			return $values;
		}

		private function normalize_value( array &$field, $value, $args, $object_id ) {
			$value = $this->normalize_group_value( $field, $value, $args, $object_id );
			$value = $this->normalize_media_value( $field, $value );

			// Update label.
			$field['label'] = $field['name'] ?? '';

			// Allow changing the raw value.
			$value = apply_filters( '_meta_field_block_mb_refine_field_value', $value, $field, $object_id );

			return $value;
		}

		private function normalize_group_value( array &$field, $value, $args, $object_id ) {
			if ( 'group' !== $field['type'] ) {
				return $value;
			}

			if ( ! is_array( $value ) ) {
				$value = [];
			}

			unset( $value['_state'] );

			if ( empty( $field['fields'] ) || ! is_array( $field['fields'] ) ) {
				return $value;
			}

			// The child fields that are hidden from the REST API are never
			// exposed: they are removed from the fields of the group and
			// from the value of the group.
			$hidden_subfield_ids = [];
			foreach ( $field['fields'] as $index => $subfield ) {
				if ( ! empty( $subfield['hide_from_rest'] ) ) {
					if ( ! empty( $subfield['id'] ) ) {
						$hidden_subfield_ids[] = $subfield['id'];
					}
					unset( $field['fields'][ $index ] );
				}
			}

			if ( $field['clone'] ?? false ) {
				return $this->normalize_clone_group_value( $field, $value, $hidden_subfield_ids, $args, $object_id );
			}

			return $this->normalize_single_group_value( $field, $value, $hidden_subfield_ids, $args, $object_id );
		}

		/**
		 * Normalize the value of a cloneable Meta Box group.
		 *
		 * @param array $field               The group field definition.
		 * @param array $value               The values of the group.
		 * @param array $hidden_subfield_ids The ids of the hidden child fields.
		 * @param array $args                The additional arguments.
		 * @param mixed $object_id           The object id.
		 *
		 * @return array
		 */
		private function normalize_clone_group_value( array &$field, array $value, array $hidden_subfield_ids, $args, $object_id ) {
			foreach ( $value as $index => $value_item ) {
				if ( ! is_array( $value_item ) ) {
					continue;
				}

				foreach ( $hidden_subfield_ids as $hidden_subfield_id ) {
					unset( $value_item[ $hidden_subfield_id ] );
				}

				foreach ( $field['fields'] as $sub_index => $subfield ) {
					if ( empty( $subfield['id'] ) || empty( $value_item[ $subfield['id'] ] ) ) {
						continue;
					}
					$subvalue = $value_item[ $subfield['id'] ];
					$subvalue = $this->normalize_value( $subfield, $value_item[ $subfield['id'] ], $args, $object_id );

					// Update field.
					$field['fields'][ $sub_index ] = $subfield;

					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					$value_item[ $subfield['id'] ] = apply_filters( '_mb_field_format_value_for_rest', $subvalue, $object_id, $subfield, $subvalue, $args );
				}
				$value[ $index ] = $value_item;
			}

			return $value;
		}

		/**
		 * Normalize the value of a Meta Box group that is not cloneable.
		 *
		 * @param array $field               The group field definition.
		 * @param array $value               The value of the group.
		 * @param array $hidden_subfield_ids The ids of the hidden child fields.
		 * @param array $args                The additional arguments.
		 * @param mixed $object_id           The object id.
		 *
		 * @return array
		 */
		private function normalize_single_group_value( array &$field, array $value, array $hidden_subfield_ids, $args, $object_id ) {
			foreach ( $hidden_subfield_ids as $hidden_subfield_id ) {
				unset( $value[ $hidden_subfield_id ] );
			}

			foreach ( $field['fields'] as $index => $subfield ) {
				if ( empty( $subfield['id'] ) || empty( $value[ $subfield['id'] ] ) ) {
					continue;
				}
				$subvalue = $value[ $subfield['id'] ];
				$subvalue = $this->normalize_value( $subfield, $subvalue, $args, $object_id );

				// Update field.
				$field['fields'][ $index ] = $subfield;

				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				$value[ $subfield['id'] ] = apply_filters( '_mb_field_format_value_for_rest', $subvalue, $object_id, $subfield, $subvalue, $args );
			}

			return $value;
		}

		private function normalize_media_value( array $field, $value ) {
			// Make sure values of file/image fields are always indexed 0, 1, 2, ...
			return is_array( $value ) && in_array( $field['type'], $this->media_fields, true ) ? array_values( $value ) : $value;
		}

		/**
		 * Filter the formatted value for a given field.
		 *
		 * @param mixed      $value_formatted The formatted value.
		 * @param string|int $post_id The post ID of the current object.
		 * @param array      $field The field array.
		 * @param mixed      $raw_value The raw value.
		 * @param array      $args The additional arguments.
		 *
		 * @return array
		 */
		public function format_value_for_rest( $value_formatted, $post_id, $field, $raw_value, $args ) {
			$simple_value_formatted = $this->render_field( $value_formatted, $post_id, $field, $raw_value, $args['object_type'] ?? '', $args );

			if ( $field['clone'] ?? false ) {
				$separator = $this->get_clone_field_separator( $field, $post_id, $value_formatted );
				$tags      = $this->get_clone_field_tag( $field, $post_id, $value_formatted );

				$field['clone_separator'] = $separator;
				$field['clone_tags']      = $tags;
			}

			$rest_formatted_value = [
				'simple_value_formatted' => meta_field_block_sanitize_rest_value( $simple_value_formatted ),
				'value_formatted'        => meta_field_block_sanitize_rest_value( $value_formatted ),
				'value'                  => meta_field_block_sanitize_rest_value( $raw_value ),
				'field'                  => $field,
			];

			return apply_filters(
				'meta_field_block_mb_field_format_value_for_rest',
				$rest_formatted_value,
				$post_id
			);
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
			$args  = $object_type ? [ 'object_type' => $object_type ] : '';
			$field = rwmb_get_field_settings( $field_name, $args, $object_id );

			// There is no valid field.
			if ( ! $field ) {
				// Get a dummy field. The id and the name are kept so the
				// `meta_field_block_get_mb_field` filter runs for a field name
				// that no Meta Box field defines.
				$field = [
					'id'    => $field_name,
					'name'  => $field_name,
					'type'  => '',
					'value' => '',
				];

				return [
					'value' => $this->render_field(
						'',
						$object_id,
						$field,
						'',
						$object_type,
						[
							'attributes' => $attributes,
							'block'      => $block,
						]
					),
					'field' => $field,
				];
			}

			$value = in_array( $field['type'], $this->embeded_fields, true ) ? rwmb_meta( $field_name, $args, $object_id ) : rwmb_get_value( $field_name, $args, $object_id );
			$value = $this->normalize_value( $field, $value, $args, $object_id );

			// Add raw value to the field.
			$field['value'] = $value;

			if ( $field['clone'] ?? false ) {
				$separator = $this->get_clone_field_separator( $field, $object_id, $value );
				$tags      = $this->get_clone_field_tag( $field, $object_id, $value );

				$field['clone_separator'] = $separator;
				$field['clone_tags']      = $tags;
			}

			// If strict mode is on, validate the value to protect private fields.
			if ( $this->the_plugin_instance->get_component( MetaVisibility::class )->has_strict_mode() ) {
				if ( $field && ! empty( $field['hide_from_rest'] ) ) {
					$field['value'] = '';
				}
			}

			return [
				'value' => $this->render_field(
					$field['value'],
					$object_id,
					$field,
					$value,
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
			$field_value = $this->render_mb_field( $value, $object_id, $field, $raw_value );

			return apply_filters( 'meta_field_block_get_mb_field', $field_value, $object_id, $field, $raw_value, $object_type, $args );
		}

		/**
		 * Display value for MB fields
		 *
		 * @param mixed $value
		 * @param int   $post_id
		 * @param array $field
		 * @param array $raw_value
		 * @return string
		 */
		public function render_mb_field( $value, $post_id, $field, $raw_value ) {
			$field_value = $value;

			$field_type = $field['type'] ?? '';
			if ( $field_type ) {
				$format_func = 'format_field_' . $field_type;
				if ( is_callable( [ $this, $format_func ] ) ) {
					$field_value = $this->{$format_func}( $value, $field, $post_id, $raw_value );
				} elseif ( in_array( $field_type, [ 'date', 'datetime' ], true ) ) {
						$field_value = $this->format_field_datetime( $value, $field, $post_id, $raw_value );
				}

				if ( ( $field['clone'] ?? false ) && ! ( in_array( $field_type, $this->ignored_clone_fields, true ) ) ) {
					if ( $field_value ) {
						if ( ! is_array( $field_value ) ) {
							$field_value = [ $field_value ];
						}

						// Is a numeric array of text.
						if ( array_keys( $field_value ) === range( 0, count( $field_value ) - 1 ) && ! is_array( $field_value[0] ?? [] ) ) {
							$separator             = $this->get_clone_field_separator( $field, $post_id, $field_value );
							[$tag_start, $tag_end] = array_values( $this->get_clone_field_tag( $field, $post_id, $field_value ) );

							$field_value = $tag_start . implode( $tag_end . $separator . $tag_start, $field_value ) . $tag_end;
						}
					} else {
						$field_value = '';
					}
				}

				$field_value = is_array( $field_value ) || is_object( $field_value ) ? '<code><em>' . __( 'This data type is not supported! Please contact the author for help.', 'display-a-meta-field-as-block' ) . '</em></code>' : $field_value;
			}

			return $field_value;
		}

		/**
		 * Get the clone field's separator
		 *
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $field_value
		 * @return string
		 */
		private function get_clone_field_separator( $field, $post_id, $field_value ) {
			$separator = '';
			if ( in_array( $field['type'] ?? '', $this->simple_field_types, true ) ) {
				$separator = ', ';
			}

			return apply_filters( 'meta_field_block_mb_clone_field_item_separator', $separator, $field, $post_id, $field_value );
		}

		/**
		 * Get the clone field's separator
		 *
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $field_value
		 * @return array
		 */
		private function get_clone_field_tag( $field, $post_id, $field_value ) {
			$tag = 'div';
			if ( in_array( $field['type'] ?? '', $this->simple_field_types, true ) ) {
				$tag = 'span';
			}

			$tag = apply_filters( 'meta_field_block_mb_clone_field_item_tag', $tag, $field, $post_id, $field_value );

			if ( $tag ) {
				// Convert to lowercase.
				$tag = strtolower( $tag );
				// Remove all invalid characters (allow: a-z, 0-9, -, _).
				$tag = preg_replace( '/[^a-z0-9\-_]/', '', $tag );

				// Ensure it starts with a letter (remove leading numbers/hyphens).
				$tag = preg_replace( '/^[^a-z]+/', '', $tag );
			}

			$tag_start = '';
			$tag_end   = '';
			if ( $tag ) {
				$tag_start = "<{$tag} class=\"value-repeater-item\">";
				$tag_end   = "</{$tag}>";
			}

			return [
				'tag_start' => $tag_start,
				'tag_end'   => $tag_end,
				'tag'       => $tag,
			];
		}

		/**
		 * Format single image
		 *
		 * @param array|int $image
		 * @param array     $field
		 *
		 * @return string
		 */
		public function format_image( $image, $field ) {
			$image_id = $image;
			if ( is_array( $image ) ) {
				if ( isset( $image['ID'] ) ) {
					$image_id = $image['ID'];
				} else {
					$key = array_key_first( $image );
					if ( isset( $image[ $key ]['ID'] ) ) {
						$image_id = $image[ $key ]['ID'] ?? 0;
					} else {
						$image_id = absint( $image[ $key ] );
					}
				}
			}
			return $image_id ? wp_get_attachment_image( $image_id, $field['image_size'] ?? 'full' ) : '';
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
			// Set default image size as full.
			$field['image_size'] = 'full';
			return $this->format_field_image_advanced( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Format image upload field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_image_upload( $value, $field, $post_id, $raw_value ) {
			return $this->format_field_image_advanced( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Get field value and ignore clone if it is enable
		 *
		 * @param mixed $value
		 * @param array $field
		 * @return mixed
		 */
		private function get_field_value_ignore_clone( $value, $field ) {
			// Don't support clonable.
			if ( $field['clone'] ?? false ) {
				$field_value = $value && is_array( $value ) && isset( $value[0] ) ? $value[0] : $value;
			} else {
				$field_value = $value;
			}

			return $field_value;
		}

		/**
		 * Format image advanced field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_image_advanced( $value, $field, $post_id, $raw_value ) {
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value || ! is_array( $field_value ) ) {
				return '';
			}

			$field_value = array_map(
				function ( $item ) use ( $field ) {
					return $this->format_image( $item, $field );
				},
				array_values( $field_value )
			);

			if ( count( $field_value ) > 1 ) {
				$field_value = '<figure class="image-list"><figure class="image-item">' . implode( '</figure><figure class="image-item">', $field_value ) . '</figure></figure>';
			} else {
				$field_value = $field_value[0];
			}

			return $field_value;
		}

		/**
		 * Format single image field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_single_image( $value, $field, $post_id, $raw_value ) {
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value ) {
				return '';
			}

			return $this->format_image( $field_value, $field );
		}

		/**
		 * Format video field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_video( $value, $field, $post_id, $raw_value ) {
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value || ! is_array( $field_value ) ) {
				return '';
			}

			$field_value = array_map(
				function ( $video ) {
					if ( ! isset( $video['ID'] ) ) {
						return '';
					}

					// Video attributes.
					$video_attrs = [
						'src' => $video['src'] ?? $video['url'],
					];

					// Get poster.
					$poster = ! empty( $video['poster'] ) ? $video['poster'] : $video['image']['src'] ?? '';
					if ( $poster === wp_mime_type_icon( $video['ID'] ?? 0 ) ) {
						// Not the default icon.
						$poster = '';
					}

					if ( ! empty( $poster ) ) {
						$video_attrs['poster'] = $poster;
					}

					// Width & height dimensions.
					if ( ! empty( $video['dimensions']['width'] ) && ! empty( $video['dimensions']['height'] ) ) {
						$video_attrs['width']  = $video['dimensions']['width'];
						$video_attrs['height'] = $video['dimensions']['height'];
					}

					$video_attrs_string = implode(
						' ',
						array_map(
							fn( $key, $value ) => $key . '="' . esc_attr( $value ) . '"',
							array_keys( $video_attrs ),
							$video_attrs
						)
					);

					return "<video controls preload=\"metadata\" {$video_attrs_string} />";
				},
				array_values( $field_value )
			);

			// Remove empty values.
			$field_value = array_filter( $field_value );

			if ( count( $field_value ) > 1 ) {
				$field_value = '<figure class="video-list"><figure class="video-item">' . implode( '</figure><figure class="video-item">', $field_value ) . '</figure></figure>';
			} else {
				$field_value = count( $field_value ) > 0 ? reset( $field_value ) : '';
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
		public function format_field_post( $value, $field, $post_id, $raw_value ) {
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			$post_array = ! is_array( $field_value ) ? [ $field_value ] : $field_value;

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
		 * Format taxonomy_advanced field type
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_taxonomy_advanced( $value, $field, $post_id, $raw_value ) {
			return $this->format_field_taxonomy( $value, $field, $post_id, $raw_value );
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
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value ) {
				return '';
			}

			$term_array = ! is_array( $field_value ) ? [ $field_value ] : $field_value;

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
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value ) {
				return '';
			}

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

			if ( ! $field_value ) {
				return '';
			}

			// Get format.
			$format = $this->get_datetime_format( $field, $post_id, $value );

			if ( $field['clone'] ?? false ) {
				if ( ! is_array( $value ) ) {
					$value = [ $value ];
				}

				$field_value = array_map(
					function ( $item ) use ( $field, $format ) {
						return $this->format_datetime( $item, $field, $format );
					},
					$value
				);
			} else {
				$field_value = $this->format_datetime( $value, $field, $format );
			}

			return $field_value;
		}

		/**
		 * Get datetime format
		 *
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $value
		 * @return string
		 */
		private function get_datetime_format( $field, $post_id, $value ) {
			$field_type  = $field['type'] ?? '';
			$date_format = get_option( 'date_format' );

			$format = $date_format;
			if ( 'datetime' === $field_type ) {
				$time_format = get_option( 'time_format' );
				$format      = "{$date_format} {$time_format}";
			}

			return apply_filters( 'meta_field_block_mb_field_datetime_format', $format, $field['id'] ?? '', $field, $post_id, $value );
		}

		/**
		 * Format a datetime value
		 *
		 * @param mixed  $value
		 * @param array  $field
		 * @param string $format
		 * @return string
		 */
		private function format_datetime( $value, $field, $format ) {
			$field_type = $field['type'] ?? '';

			$date = false;
			if ( $field['timestamp'] ?? false ) {
				if ( is_numeric( $value ) ) {
					$date = new \DateTime( "@{$value}" );
				}
			} else {
				$save_format = $field['save_format'] ?? '';
				if ( ! $save_format ) {
					$save_format = 'Y-m-d';
					if ( 'datetime' === $field_type ) {
						$save_format = 'Y-m-d H:i';
					}
				}
				$date = \DateTime::createFromFormat( $save_format, $value );
			}

			if ( $date ) {
				return $date->format( $format );
			}

			return $value;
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
			return $this->format_field_true_false( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Format switch fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_switch( $value, $field, $post_id, $raw_value ) {
			return $this->format_field_true_false( $value, $field, $post_id, $raw_value );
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
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			$on_text  = $field['on_label'] ?? '';
			$off_text = $field['off_label'] ?? '';

			if ( empty( $on_text ) && empty( $off_text ) ) {
				$on_text  = _x( 'Yes', 'The display text for the "true" value of the true_false Meta Box field type', 'display-a-meta-field-as-block' );
				$off_text = _x( 'No', 'The display text for the "false" value of the true_false Meta Box field type', 'display-a-meta-field-as-block' );
			}

			$on_text  = apply_filters( 'meta_field_block_true_false_on_text', $on_text, $field['id'] ?? '', $field, $post_id, $value );
			$off_text = apply_filters( 'meta_field_block_true_false_off_text', $off_text, $field['id'] ?? '', $field, $post_id, $value );

			return $field_value ? $on_text : $off_text;
		}

		/**
		 * Format checkbox list fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_checkbox_list( $value, $field, $post_id, $raw_value ) {
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value ) {
				return '';
			}

			// Get options.
			$options = $field['options'] ?? [];

			// Whether to display label instead of value.
			$display_label = $this->choice_item_display_label( $field, $post_id, $value );

			// Item separator.
			$separator = $this->choice_item_separator( $field, $post_id, $value );

			if ( is_array( $field_value ) ) {
				$refine_value = array_filter(
					array_map(
						function ( $item ) use ( $options, $display_label ) {
							$return_value = $item;

							if ( $display_label && $item && isset( $options[ $item ] ) ) {
								$return_value = $options[ $item ];
							}

							return $return_value;
						},
						$field_value
					)
				);

				if ( $refine_value ) {
					$field_value = '<span class="value-item">' . implode( '</span>' . $separator . '<span class="value-item">', $refine_value ) . '</span>';
				}
			}

			return $field_value;
		}

		/**
		 * Whether to display label instead of value for choice fields
		 *
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $value
		 * @return boolean
		 */
		private function choice_item_display_label( $field, $post_id, $value ) {
			return apply_filters( 'meta_field_block_mb_field_choice_item_display_label', false, $field['id'] ?? '', $field, $post_id, $value );
		}

		/**
		 * The item separator for choice fields
		 *
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $value
		 * @return boolean
		 */
		private function choice_item_separator( $field, $post_id, $value ) {
			return apply_filters( 'meta_field_block_mb_field_choice_item_separator', ', ', $field['id'] ?? '', $field, $post_id, $value );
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
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value ) {
				return '';
			}

			// Get options.
			$options = $field['options'] ?? [];

			// Whether to display label instead of value.
			$display_label = $this->choice_item_display_label( $field, $post_id, $value );

			if ( $display_label && isset( $options[ $field_value ] ) ) {
				$field_value = $options[ $field_value ];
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
			return $this->format_field_select( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Format select advanced fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_select_advanced( $value, $field, $post_id, $raw_value ) {
			return $this->format_field_select( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Format autocomplete fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_autocomplete( $value, $field, $post_id, $raw_value ) {
			$field['multiple'] = true;
			return $this->format_field_select( $value, $field, $post_id, $raw_value );
		}

		/**
		 * Format image_select fields
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_image_select( $value, $field, $post_id, $raw_value ) {
			return $this->format_field_select( $value, $field, $post_id, $raw_value );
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
			$field_value = $this->get_field_value_ignore_clone( $value, $field );

			if ( ! $field_value ) {
				return '';
			}

			// Get options.
			$options = $field['options'] ?? [];

			// Whether to display label instead of value.
			$display_label = $this->choice_item_display_label( $field, $post_id, $value );

			// Item separator.
			$separator = $this->choice_item_separator( $field, $post_id, $value );

			if ( ( $field['multiple'] ?? false ) ) {
				if ( ! is_array( $field_value ) ) {
					$field_value = [ $field_value ];
				}

				$refine_value = array_filter(
					array_map(
						function ( $item ) use ( $options, $display_label ) {
							$return_value = $item;

							if ( $display_label && $item && isset( $options[ $item ] ) ) {
								$return_value = $options[ $item ];
							}

							return $return_value;
						},
						$field_value
					)
				);

				if ( $refine_value ) {
					$field_value = '<span class="value-item">' . implode( '</span>' . $separator . '<span class="value-item">', $refine_value ) . '</span>';
				}
			} elseif ( $display_label && isset( $options[ $field_value ] ) ) {
					$field_value = $options[ $field_value ];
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
			if ( ! $value ) {
				return '';
			}

			$format_type = apply_filters( 'meta_field_block_mb_field_textarea_format_type', '', $field['id'] ?? '', $field, $post_id, $value ); // wpautop, br.

			if ( $field['clone'] ?? false ) {
				if ( ! is_array( $value ) ) {
					$value = [ $value ];
				}

				$field_value = array_map(
					function ( $item ) use ( $format_type ) {
						return $this->format_text( $item, $format_type );
					},
					$value
				);
			} else {
				$field_value = $this->format_text( $value, $format_type );
			}

			return $field_value;
		}

		/**
		 * Format text
		 *
		 * @param string $text
		 * @param string $format_type
		 * @return string
		 */
		private function format_text( $text, $format_type ) {
			$formatted_text = $text;
			if ( 'wpautop' === $format_type ) {
				$formatted_text = wpautop( $text );
			} elseif ( 'br' === $format_type ) {
				$formatted_text = nl2br( $text );
			}

			return $formatted_text;
		}

		/**
		 * Format wysiwyg field
		 *
		 * @param mixed $value
		 * @param array $field
		 * @param int   $post_id
		 * @param mixed $raw_value
		 * @return string
		 */
		public function format_field_wysiwyg( $value, $field, $post_id, $raw_value ) {
			if ( ! $value ) {
				return '';
			}

			if ( $field['clone'] ?? false ) {
				if ( ! is_array( $value ) ) {
					$value = [ $value ];
				}

				$field_value = array_map(
					function ( $item ) {
						return $this->format_wysiwyg( $item );
					},
					$value
				);
			} else {
				$field_value = $this->format_wysiwyg( $value );
			}

			return $field_value;
		}

		/**
		 * Format wysiwyg text
		 *
		 * @param string $text
		 * @return string
		 */
		private function format_wysiwyg( $text ) {
			global $wp_embed;
			return do_shortcode( wpautop( $wp_embed->autoembed( $text ) ) );
		}
	}
endif;

<?php
/**
 * The MetaVisibility
 *
 * @package   MetaFieldBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2026, Phi Phan
 */

namespace MetaFieldBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( MetaVisibility::class ) ) :
	/**
	 * The MetaVisibility class.
	 */
	class MetaVisibility extends CoreComponent {
		/**
		 * The strict mode
		 *
		 * @var boolean
		 */
		protected $strict_mode = false;

		/**
		 * The constructor
		 */
		public function __construct( $the_plugin_instance ) {
			parent::__construct( $the_plugin_instance );

			// Load strict mode.
			$this->strict_mode = get_option( 'mfb_enable_strict_mode', false );
		}
		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Handle visibility for meta value.
			add_filter( 'meta_field_block_get_object_id', [ $this, 'validate_object_id' ], 5, 3 );

			// Handle visibility for the global setting values of the providers.
			add_filter( '_meta_field_block_get_block_content_by_provider', [ $this, 'validate_setting_content' ], 20, 7 );
		}

		/**
		 * Validate the content of a global setting
		 *
		 * A setting field is a field of an options page (ACF) or of a
		 * settings page (Meta Box). The value of a setting is the same for
		 * every visitor, so the visitor may only read the settings that are
		 * exposed to the REST API, unless the visitor may manage the options.
		 *
		 * @param string   $content     The block content.
		 * @param string   $field_name  The field name.
		 * @param string   $field_type  The field type.
		 * @param int      $object_id   The object id.
		 * @param string   $object_type The object type.
		 * @param array    $attributes  The block attributes.
		 * @param WP_Block $block       The block instance.
		 * @return string
		 */
		public function validate_setting_content( $content, $field_name, $field_type, $object_id, $object_type, $attributes, $block ) {
			if ( ! $this->is_setting_readable( $object_type, $field_name, $object_id, $attributes ) ) {
				return '';
			}

			return $content;
		}

		/**
		 * Check whether the visitor may read a global setting
		 *
		 * A setting field is a field of an options page (ACF) or of a
		 * settings page (Meta Box). The value of a setting is the same for
		 * every visitor, so the visitor may only read the settings that are
		 * exposed to the REST API, unless the visitor may manage the options.
		 *
		 * A setting field is not exposed to the REST API when the field is
		 * hidden from it: a Meta Box field with `hide_from_rest` is never
		 * exposed, and the field group of an ACF options page field has to be
		 * exposed to the REST API. This is the rule of the
		 * `mfb/v1/getSettingFields` endpoint: the endpoint lists the REST
		 * enabled global setting fields.
		 *
		 * A setting that no provider answers for is a core WordPress option.
		 * The `show_in_rest` argument of a registered setting only exposes
		 * the schema of the setting, so its value is only readable by a
		 * visitor who may manage the options.
		 *
		 * @param string     $object_type Object type.
		 * @param string     $field_name  Field name.
		 * @param int|string $object_id   Object id.
		 * @param array      $attributes  Block attributes.
		 * @return boolean
		 */
		public function is_setting_readable( $object_type, $field_name, $object_id, $attributes ) {
			// Only the global settings are gated.
			if ( ! in_array( $object_type, [ 'option', 'setting' ], true ) ) {
				return true;
			}

			// A visitor who may manage the options may read every setting.
			if ( current_user_can( 'manage_options' ) ) {
				return true;
			}

			// The field has to be exposed to the REST API. The provider
			// answers for its own fields.
			$visible = apply_filters( 'meta_field_block_is_rest_visible', null, $object_type, $field_name, $object_id, $attributes );
			if ( null !== $visible ) {
				return (bool) $visible;
			}

			// A setting that no provider answers for is a core WordPress
			// option. The `show_in_rest` argument of a registered setting
			// only exposes the schema of the setting: the value is only
			// readable by a user who may manage the options.
			return false;
		}

		/**
		 * Validate object id to protect private fields
		 *
		 * @param int|string $object_id
		 * @param string     $object_type
		 * @param array      $attributes
		 * @return int|string
		 */
		public function validate_object_id( $object_id, $object_type, $attributes ) {
			$validated_id = absint( $object_id );

			if ( ! $this->needs_object_validation( $attributes ) ) {
				return $validated_id;
			}

			switch ( $object_type ) {
				case 'post':
					$validated_id = $this->validate_post_object( $validated_id, $attributes );
					break;

				case 'term':
					$validated_id = $this->validate_term_object( $validated_id, $attributes );
					break;

				case 'user':
					$validated_id = $this->validate_user_object( $validated_id, $attributes );
					break;
			}

			return apply_filters( 'meta_field_block_validate_object_id', $validated_id, $attributes['fieldName'] ?? '', $object_id, $object_type, $attributes );
		}

		/**
		 * Has strict mode
		 *
		 * @return boolean
		 */
		public function has_strict_mode() {
			return $this->strict_mode;
		}

		/**
		 * Check whether the field type has to validate the object id
		 *
		 * The raw meta readers and the providers read the object data
		 * directly, so their object id has to be validated. The `rest_field`
		 * and `option` field types do not: the REST response and the settings
		 * API are the gate.
		 *
		 * @param array $attributes
		 * @return boolean
		 */
		private function needs_object_validation( $attributes ) {
			return in_array( $attributes['fieldType'] ?? '', [ 'meta', 'dynamic', 'acf', 'mb' ], true );
		}

		/**
		 * Is custom object id
		 *
		 * @param array $attributes
		 * @return boolean
		 */
		private function is_custom_object_id( $attributes ) {
			return ( $attributes['isCustomSource'] ?? false ) && ( $attributes['objectId'] ?? false );
		}

		/**
		 * Validate post object
		 *
		 * @param int   $post_id
		 * @param array $attributes
		 * @return int
		 */
		private function validate_post_object( $post_id, $attributes ) {
			if ( ! $post_id ) {
				return 0;
			}

			$strict_mode   = $this->has_strict_mode();
			$has_custom_id = $this->is_custom_object_id( $attributes );

			if ( ! $has_custom_id && ! $strict_mode ) {
				return $post_id;
			}

			$post = get_post( $post_id );
			if ( ! $post ) {
				return 0;
			}

			if ( ! is_post_publicly_viewable( $post_id ) || ! $this->is_rest_visible( 'post', $attributes['fieldName'] ?? '', $post_id, $attributes ) ) {
				return $this->can_edit_post( $post_id, $post->post_type ) ? $post_id : 0;
			}

			return $post_id;
		}

		/**
		 * Validate term object
		 *
		 * @param int   $term_id
		 * @param array $attributes
		 * @return int
		 */
		private function validate_term_object( $term_id, $attributes ) {
			if ( ! $term_id ) {
				return 0;
			}

			$strict_mode   = $this->has_strict_mode();
			$has_custom_id = $this->is_custom_object_id( $attributes );

			if ( ! $has_custom_id && ! $strict_mode ) {
				return $term_id;
			}

			$term = get_term( $term_id );
			if ( ! $term || is_wp_error( $term ) ) {
				return 0;
			}

			$taxonomy = get_taxonomy( $term->taxonomy );
			if ( ! $taxonomy ) {
				return 0;
			}

			if ( ! $taxonomy->publicly_queryable || ! $this->is_rest_visible( 'term', $attributes['fieldName'] ?? '', $term_id, $attributes ) ) {
				return current_user_can( $taxonomy->cap->manage_terms ?? 'manage_categories' ) ? $term_id : 0;
			}

			return $term_id;
		}

		/**
		 * Validate user field
		 *
		 * @param int   $user_id
		 * @param array $attributes
		 * @return int
		 */
		private function validate_user_object( $user_id, $attributes ) {
			if ( current_user_can( 'list_users' ) ) {
				return $user_id;
			}

			if ( $this->is_rest_visible( 'user', $attributes['fieldName'] ?? '', $user_id, $attributes ) ) {
				return $user_id;
			}

			return get_current_user_id() === $user_id ? $user_id : 0;
		}

		/**
		 * User can edit the post
		 *
		 * @param int    $post_id
		 * @param string $post_type
		 * @return boolean
		 */
		private function can_edit_post( $post_id, $post_type ) {
			$post_type_object = get_post_type_object( $post_type );

			return $post_type_object && current_user_can( $post_type_object->cap->edit_post ?? 'edit_post', $post_id );
		}

		/**
		 * Get the id of an object
		 *
		 * @param mixed    $subject The object, the object id or an array.
		 * @param string[] $keys    The keys of the id in an array or an object.
		 * @return int
		 */
		private function get_object_id( $subject, array $keys = [ 'ID' ] ) {
			if ( is_numeric( $subject ) ) {
				return absint( $subject );
			}

			if ( is_object( $subject ) ) {
				foreach ( $keys as $key ) {
					if ( isset( $subject->$key ) ) {
						return absint( $subject->$key );
					}
				}

				return 0;
			}

			if ( is_array( $subject ) ) {
				foreach ( $keys as $key ) {
					if ( isset( $subject[ $key ] ) ) {
						return absint( $subject[ $key ] );
					}
				}
			}

			return 0;
		}

		/**
		 * Check whether the visitor may read a post
		 *
		 * A post that is publicly viewable may be read by every visitor. A
		 * post that is not publicly viewable, a private post for example, may
		 * only be read by a visitor who is allowed to read it.
		 *
		 * @param int|WP_Post $post The post id or the post object.
		 * @return boolean
		 */
		public function can_read_post( $post ) {
			$post_object = $this->get_readable_post( $post );

			return (bool) $post_object;
		}

		/**
		 * Get the post when the visitor may read it
		 *
		 * @param int|WP_Post $post The post id or the post object.
		 * @return WP_Post|null
		 */
		public function get_readable_post( $post ) {
			$post_id = $this->get_object_id( $post );
			if ( ! $post_id ) {
				return null;
			}

			$post_object = get_post( $post_id );
			if ( ! $post_object ) {
				return null;
			}

			if ( is_post_publicly_viewable( $post_object ) ) {
				return $post_object;
			}

			if ( current_user_can( 'read_post', $post_object->ID ) ) {
				return $post_object;
			}

			return null;
		}

		/**
		 * Check whether the visitor may read a term
		 *
		 * A term of a publicly queryable taxonomy may be read by every
		 * visitor. A term of a taxonomy that is not publicly queryable may
		 * only be read by a visitor who is allowed to read it.
		 *
		 * @param int|WP_Term $term The term id or the term object.
		 * @return boolean
		 */
		public function can_read_term( $term ) {
			$term_object = $this->get_readable_term( $term );

			return (bool) $term_object;
		}

		/**
		 * Get the term when the visitor may read it
		 *
		 * @param int|WP_Term $term The term id or the term object.
		 * @return WP_Term|null
		 */
		public function get_readable_term( $term ) {
			$term_id = $this->get_object_id( $term, [ 'term_id', 'ID' ] );
			if ( ! $term_id ) {
				return null;
			}

			$term_object = get_term( $term_id );
			if ( ! $term_object instanceof \WP_Term ) {
				return null;
			}

			$taxonomy = get_taxonomy( $term_object->taxonomy );
			if ( ! $taxonomy ) {
				return null;
			}

			if ( ! empty( $taxonomy->publicly_queryable ) ) {
				return $term_object;
			}

			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- read_term may be registered as a custom capability.
			if ( current_user_can( 'read_term', $term_object->term_id ) ) {
				return $term_object;
			}

			if ( current_user_can( $taxonomy->cap->manage_terms ?? 'manage_categories' ) ) {
				return $term_object;
			}

			if ( current_user_can( 'edit_term', $term_object->term_id ) ) {
				return $term_object;
			}

			return null;
		}

		/**
		 * Check whether the visitor may read a user
		 *
		 * The users are only readable by a visitor who may list the users, or
		 * by the user themselves.
		 *
		 * @param int|WP_User $user The user id or the user object.
		 * @return boolean
		 */
		public function can_read_user( $user ) {
			$user_object = $this->get_readable_user( $user );

			return (bool) $user_object;
		}

		/**
		 * Get the user when the visitor may read it
		 *
		 * @param int|WP_User $user The user id or the user object.
		 * @return WP_User|null
		 */
		public function get_readable_user( $user ) {
			$user_id = $this->get_object_id( $user );
			if ( ! $user_id ) {
				return null;
			}

			if ( get_current_user_id() === $user_id ) {
				return get_userdata( $user_id );
			}

			if ( current_user_can( 'list_users' ) ) {
				return get_userdata( $user_id );
			}

			return null;
		}

		/**
		 * Check if the field is visible in REST API
		 *
		 * @param string     $object_type Object type.
		 * @param string     $meta_key    Meta key or field name.
		 * @param int|string $object_id   Object id.
		 * @param array      $attributes  Block attributes.
		 * @return boolean
		 */
		private function is_rest_visible( $object_type, $meta_key, $object_id, $attributes ) {
			if ( ! $meta_key ) {
				return false;
			}

			// Let the providers answer for their own fields.
			$visible = apply_filters( 'meta_field_block_is_rest_visible', null, $object_type, $meta_key, $object_id, $attributes );
			if ( null !== $visible ) {
				return (bool) $visible;
			}

			$registered = get_registered_meta_keys( $object_type );
			return ! empty( $registered[ $meta_key ]['show_in_rest'] );
		}
	}
endif;

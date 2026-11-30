<?php
/**
 * Handle dynamic fields
 *
 * @package   MetaFieldBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2024, Phi Phan
 */

namespace MetaFieldBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( DynamicField::class ) ) :
	/**
	 * The DynamicField class.
	 */
	class DynamicField extends CoreComponent {
		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Handle value for dynamic fields.
			add_action( 'rest_api_init', [ $this, 'register_endpoint_for_dynamic_fields' ] );

			// Run shortcode.
			add_filter( '_meta_field_block_get_field_value', [ $this, 'run_shortcode' ], 10, 6 );
		}

		/**
		 * Handle value for dynamic fields.
		 *
		 * @return void
		 */
		public function register_endpoint_for_dynamic_fields() {
			register_rest_route(
				'mfb/v1',
				'/getDynamicField/',
				array(
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_dynamic_field' ],
					'permission_callback' => function () {
						return current_user_can( 'edit_others_posts' );
					},
				)
			);
		}

		/**
		 * Get value for dynamic field.
		 *
		 * @param WP_REST_Request $request The REST request.
		 * @return string|\WP_Error
		 */
		public function get_dynamic_field( $request ) {
			$attributes = $this->get_request_attributes( $request );
			if ( false === $attributes ) {
				return new \WP_Error(
					'mfb_invalid_attributes',
					__( 'The block attributes must be an array.', 'display-a-meta-field-as-block' ),
					array( 'status' => 400 )
				);
			}

			$context = $this->get_request_context( $request );
			if ( false === $context ) {
				return new \WP_Error(
					'mfb_invalid_context',
					__( 'The block context must be an array.', 'display-a-meta-field-as-block' ),
					array( 'status' => 400 )
				);
			}

			$context_result = $this->validate_request_context( $context );
			if ( is_wp_error( $context_result ) ) {
				return $context_result;
			}

			$post_result = $this->setup_request_post( $request );
			if ( is_wp_error( $post_result ) ) {
				return $post_result;
			}

			$attributes['fetchRawValue'] = true;

			$kind = $request->get_param( 'kind' );
			if ( 'taxonomy' === $kind && empty( $attributes['metaType'] ) ) {
				$attributes['metaType'] = 'term';
			}

			// Create an array representation simulating the output of parse_blocks.
			$parsed_block = array(
				'blockName'    => 'mfb/meta-field-block',
				'attrs'        => $attributes,
				'innerHTML'    => '',
				'innerContent' => array(),
			);

			// The renderer resolves the object from the request context. In
			// non-strict mode it trusts such an id, so the endpoint checks that
			// the current user may read the resolved object.
			add_filter( 'meta_field_block_get_object_id', array( $this, 'validate_rendered_object_id' ), PHP_INT_MAX, 2 );

			try {
				$block = new \WP_Block( $parsed_block, $context );

				return $block->render();
			} finally {
				remove_filter( 'meta_field_block_get_object_id', array( $this, 'validate_rendered_object_id' ), PHP_INT_MAX );
			}
		}

		/**
		 * Get the block attributes from the request.
		 *
		 * @param WP_REST_Request $request The REST request.
		 * @return array|false
		 */
		private function get_request_attributes( $request ) {
			$attributes = $request->get_param( 'attributes' );
			if ( null === $attributes ) {
				return array();
			}

			return is_array( $attributes ) ? $attributes : false;
		}

		/**
		 * Get the block context from the request.
		 *
		 * The context is request data: keep only scalar object ids.
		 *
		 * @param WP_REST_Request $request The REST request.
		 * @return array|false
		 */
		private function get_request_context( $request ) {
			$context = $request->get_param( 'context' );
			if ( null === $context ) {
				$context = array();
			}

			if ( ! is_array( $context ) ) {
				return false;
			}

			foreach ( array( 'postId', 'termId' ) as $context_key ) {
				if ( ! array_key_exists( $context_key, $context ) ) {
					continue;
				}

				if ( ! is_scalar( $context[ $context_key ] ) ) {
					unset( $context[ $context_key ] );
					continue;
				}

				$context[ $context_key ] = absint( $context[ $context_key ] );
			}

			return $context;
		}

		/**
		 * Set up the global post for the request.
		 *
		 * @param WP_REST_Request $request The REST request.
		 * @return true|\WP_Error
		 */
		private function setup_request_post( $request ) {
			global $post;

			$request_post_id = $request->get_param( 'postId' );
			$post_id         = is_scalar( $request_post_id ) ? absint( $request_post_id ) : 0;

			if ( ! $post_id ) {
				return true;
			}

			if ( ! $this->can_read_post_for_request( $post_id ) ) {
				return new \WP_Error(
					'mfb_forbidden_post',
					__( 'You are not allowed to read this post.', 'display-a-meta-field-as-block' ),
					array( 'status' => 403 )
				);
			}

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The renderer reads the global post for shortcodes.
			$post = get_post( $post_id );

			// Set up postdata since this will be needed if post_id was set.
			setup_postdata( $post );

			return true;
		}

		/**
		 * Validate the object ids in the request context.
		 *
		 * @param array $context The sanitized block context.
		 * @return true|\WP_Error
		 */
		private function validate_request_context( $context ) {
			if ( ! empty( $context['postId'] ) && ! $this->can_read_post_for_request( $context['postId'] ) ) {
				return new \WP_Error(
					'mfb_forbidden_post',
					__( 'You are not allowed to read this post.', 'display-a-meta-field-as-block' ),
					array( 'status' => 403 )
				);
			}

			if ( ! empty( $context['termId'] ) ) {
				$meta_visibility = $this->the_plugin_instance->get_component( MetaVisibility::class );

				if ( ! $meta_visibility->can_read_term( $context['termId'] ) ) {
					return new \WP_Error(
						'mfb_forbidden_term',
						__( 'You are not allowed to read this term.', 'display-a-meta-field-as-block' ),
						array( 'status' => 403 )
					);
				}
			}

			return true;
		}

		/**
		 * Zero an object id the current user may not read.
		 *
		 * @param int|string $object_id   The resolved object id.
		 * @param string     $object_type The resolved object type.
		 * @return int
		 */
		public function validate_rendered_object_id( $object_id, $object_type ) {
			$object_id = absint( $object_id );
			if ( ! $object_id ) {
				return 0;
			}

			if ( 'post' === $object_type ) {
				return $this->can_read_post_for_request( $object_id ) ? $object_id : 0;
			}

			$meta_visibility = $this->the_plugin_instance->get_component( MetaVisibility::class );

			if ( 'term' === $object_type ) {
				return $meta_visibility->can_read_term( $object_id ) ? $object_id : 0;
			}

			if ( 'user' === $object_type ) {
				return $meta_visibility->can_read_user( $object_id ) ? $object_id : 0;
			}

			return $object_id;
		}

		/**
		 * Check whether the current user may read the post for the request.
		 *
		 * A public post is readable by every visitor. A post that is not
		 * publicly viewable is only readable by a user who may edit it, because
		 * the endpoint renders an editor preview.
		 *
		 * @param int $post_id The post id.
		 * @return boolean
		 */
		private function can_read_post_for_request( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return false;
			}

			if ( is_post_publicly_viewable( $post ) ) {
				return true;
			}

			$post_type_object = get_post_type_object( $post->post_type );

			return $post_type_object && current_user_can( $post_type_object->cap->edit_post ?? 'edit_post', $post_id );
		}

		/**
		 * Get value for a shortcode
		 *
		 * @param string   $content     The block content.
		 * @param string   $field_name  The field name.
		 * @param int      $object_id   The object id.
		 * @param string   $object_type The object type.
		 * @param array    $attributes  The block attributes.
		 * @param WP_Block $block       The block instance.
		 * @return mixed
		 */
		public function run_shortcode( $content, $field_name, $object_id, $object_type, $attributes, $block ) {
			if ( 'dynamic' !== ( $attributes['fieldType'] ?? '' ) || ! meta_field_block_is_shortcode_field_name( $field_name ) ) {
				return $content;
			}

			$shortcode_content = $this->run_shortcode_in_post_context( $field_name, $object_id, $object_type );
			if ( $shortcode_content !== $field_name ) {
				$content = $shortcode_content;
			}

			return $content;
		}

		/**
		 * Run a shortcode with the resolved post as the global post.
		 *
		 * A shortcode reads the global post. The renderer resolves the object for
		 * the block, but another renderer or filter can leave a different post in
		 * the global scope. Set up the resolved post for the shortcode and restore
		 * the previous post afterwards.
		 *
		 * @param string $shortcode   The shortcode.
		 * @param int    $object_id   The resolved object id.
		 * @param string $object_type The resolved object type.
		 * @return string
		 */
		private function run_shortcode_in_post_context( $shortcode, $object_id, $object_type ) {
			if ( 'post' !== $object_type || ! is_scalar( $object_id ) || ! $object_id ) {
				return do_shortcode( $shortcode );
			}

			$object_id     = (int) $object_id;
			$resolved_post = get_post( $object_id );

			if ( ! is_object( $resolved_post ) || ! isset( $resolved_post->ID ) ) {
				return do_shortcode( $shortcode );
			}

			global $post;

			$previous_post = $post;
			if ( is_object( $previous_post ) && isset( $previous_post->ID ) && (int) $previous_post->ID === $object_id ) {
				return do_shortcode( $shortcode );
			}

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Shortcodes read the global post.
			$post = $resolved_post;

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Shortcodes read the global post.
			setup_postdata( $post );

			try {
				return do_shortcode( $shortcode );
			} finally {
				if ( is_object( $previous_post ) && isset( $previous_post->ID ) ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the previous post.
					$post = $previous_post;

					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the previous post data.
					setup_postdata( $post );
				} else {
					wp_reset_postdata();
				}
			}
		}
	}
endif;

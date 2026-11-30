<?php
/**
 * The RestFields
 *
 * @package   MetaFieldBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2023, Phi Phan
 */

namespace MetaFieldBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( RestFields::class ) ) :
	/**
	 * The RestFields class.
	 */
	class RestFields extends CoreComponent {
		/**
		 * Whether a REST field request is currently being processed.
		 *
		 * @var bool
		 */
		private static $is_fetching_rest_fields = false;

		/**
		 * Array of public object types
		 */
		protected $object_types = [];

		/**
		 * Display core post meta fields.
		 */
		private $core_rest_fields = [ 'title' ];

		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Load public object types.
			add_action( 'init', [ $this, 'load_public_object_types' ] );

			// Expose all custom rest fields for public object types.
			add_action( 'rest_api_init', [ $this, 'expose_custom_rest_fields' ], PHP_INT_MAX );

			// Get core post meta field values.
			add_filter( '_meta_field_block_get_field_value', [ $this, 'get_core_post_meta_field_value' ], 10, 5 );

			// Flush cached REST field values when their source objects change.
			add_action( 'clean_post_cache', [ $this, 'flush_post_rest_field_cache' ], 10, 1 );
			add_action( 'clean_term_cache', [ $this, 'flush_term_rest_field_cache' ], 10, 1 );
			add_action( 'clean_user_cache', [ $this, 'flush_user_rest_field_cache' ], 10, 1 );

			// Metadata can be the source of custom REST field values.
			foreach ( [ 'post', 'term', 'user' ] as $object_type ) {
				foreach ( [ 'added', 'updated', 'deleted' ] as $action ) {
					add_action(
						"{$action}_{$object_type}_meta",
						function ( $meta_id, $object_id ) use ( $object_type ) {
							$this->flush_rest_field_cache( $object_type, $object_id );
						},
						10,
						2
					);
				}
			}

			// Allow custom REST field integrations to flush externally sourced values.
			add_action( 'meta_field_block_flush_rest_field_cache', [ $this, 'flush_rest_field_cache' ], 10, 2 );
		}

		/**
		 * Load public object types.
		 *
		 * @return void
		 */
		public function load_public_object_types() {
			if ( empty( $this->object_types ) ) {
				$this->object_types = $this->get_public_object_types();
			}

			return $this->object_types;
		}

		/**
		 * Load all available rest fields for public object types
		 *
		 * @return void
		 */
		public function expose_custom_rest_fields() {
			global $wp_rest_additional_fields;

			if ( count( $this->object_types ) > 0 ) {
				// Public post types.
				$post_types = $this->get_public_post_types();

				$object_types = array_reduce(
					$this->object_types,
					function ( $previous, $object_type ) use ( $wp_rest_additional_fields, $post_types ) {
						if ( isset( $wp_rest_additional_fields[ $object_type ] ) ) {
							$field_names = array_filter(
								array_keys( $wp_rest_additional_fields[ $object_type ] ),
								function ( $key ) {
									return ! in_array( $key, [ 'acf', 'mfb_acf', 'meta_box', 'mb' ], true ); // Ignore acf, mb.
								}
							);

							if ( count( $field_names ) > 0 ) {
								$previous[ $object_type ] = array_values( $field_names );
							}
						}

						// Add core post meta fields.
						if ( in_array( $object_type, $post_types, true ) ) {
							$previous[ $object_type ] = array_merge( $this->core_rest_fields, $previous[ $object_type ] ?? [] );
						}

						return $previous;
					},
					[]
				);

				if ( count( $object_types ) > 0 ) {
					foreach ( $object_types as $object_type => $fields ) {
						register_rest_field(
							$object_type,
							'mfb_rest_fields',
							array(
								'get_callback' => function () use ( $fields ) {
									return $fields;
								},
								'schema'       => array(
									'type' => 'array',
								),
							)
						);
					}
				}
			}
		}

		/**
		 * Get all public object types
		 *
		 * @return array
		 */
		private function get_public_object_types() {
			$object_types = $this->get_public_post_types();

			$other_types = apply_filters( 'meta_field_block_get_additional_public_types_for_rest', [] );

			if ( ! empty( $other_types ) ) {
				$object_types = array_merge( $object_types, $other_types );
			}

			return $object_types;
		}

		/**
		 * Get public post types.
		 *
		 * @return array
		 */
		private function get_public_post_types() {
			// Get public post types.
			$post_types = get_post_types(
				[
					'public'       => true,
					'show_in_rest' => true,
				]
			);

			if ( ! empty( $post_types ) ) {
				$post_types = array_keys( $post_types );
			} else {
				$post_types = [];
			}

			return $post_types;
		}

		/**
		 * Get the object of the request
		 *
		 * @param array            $data
		 * @param \WP_REST_Request $request
		 * @return string
		 */
		public function get_rest_object_type( $data, $request ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			return apply_filters( '_meta_field_block_get_rest_object_type', 'post', $request, $data );
		}
		/**
		 * Get core post meta field values
		 *
		 * @param mixed  $content     Block value.
		 * @param string $field_name  Field name.
		 * @param int    $object_id   Object ID.
		 * @param string $object_type Object type.
		 * @param array  $attributes  Block attributes.
		 * @return string
		 */
		public function get_core_post_meta_field_value( $content, $field_name, $object_id, $object_type, $attributes ) {
			if ( 'rest_field' === ( $attributes['fieldType'] ?? '' ) ) {
				if ( 'title' === $field_name ) {
					// The core title field is read from the post itself, so it
					// needs no REST request.
					$content = $this->get_core_title_value( $object_id, $object_type );
				} else {
					// The value of a REST field is the value of the REST response.
					// It never falls back to the raw meta value, which would bypass
					// the visibility rules of the REST API.
					$content = $this->get_rest_field_value( $field_name, $object_id, $object_type );
				}
			}

			return $content;
		}

		/**
		 * Get the title of a post.
		 *
		 * The title is read from the post itself, so it needs no REST request.
		 * It is a public value: it is readable when the post is publicly
		 * viewable or when the requester is allowed to edit it.
		 *
		 * @param int    $object_id   Object ID.
		 * @param string $object_type Object type.
		 * @return string
		 */
		private function get_core_title_value( $object_id, $object_type ) {
			if ( 'post' !== $object_type ) {
				return '';
			}

			$post = get_post( $object_id );
			if ( ! $post ) {
				return '';
			}

			// The title of a post that is not publicly viewable is only
			// readable for a user who can edit the post.
			if ( ! is_post_publicly_viewable( $object_id ) && ! current_user_can( 'edit_post', $object_id ) ) {
				return '';
			}

			return get_the_title( $object_id );
		}

		/**
		 * Get a text-based REST field value.
		 *
		 * @param string $field_name  Field name.
		 * @param int    $object_id   Object ID.
		 * @param string $object_type Object type.
		 * @return string
		 */
		private function get_rest_field_value( $field_name, $object_id, $object_type ) {
			$route_data = $this->get_rest_route_data( $object_id, $object_type );
			if ( empty( $route_data ) ) {
				return '';
			}

			// The REST response depends on the permissions of the requester.
			// The values are only cached when every requester gets the same
			// response, otherwise the values of a privileged user are served to
			// an anonymous visitor.
			$is_cacheable = $this->is_publicly_readable( $object_type, $object_id );

			$cache_key = $this->get_rest_field_cache_key( $object_type, $object_id );
			$values    = $is_cacheable ? wp_cache_get( $cache_key, 'mfb' ) : false;

			if ( false === $values ) {
				$values = $this->request_text_rest_fields( $route_data['route'] );
				if ( false === $values ) {
					return '';
				}

				if ( $is_cacheable ) {
					wp_cache_set( $cache_key, $values, 'mfb' );
				}
			}

			return isset( $values[ $field_name ] ) ? $values[ $field_name ] : '';
		}

		/**
		 * Check whether every requester gets the same REST response
		 *
		 * The REST response depends on the permissions of the requester: an
		 * anonymous visitor gets an error for a private object, a privileged
		 * user gets the values. The values of such an object must not be
		 * cached, the values of a privileged user would be served to an
		 * anonymous visitor.
		 *
		 * @param string $object_type Object type.
		 * @param int    $object_id   Object id.
		 * @return boolean
		 */
		private function is_publicly_readable( $object_type, $object_id ) {
			if ( 'post' === $object_type ) {
				return (bool) is_post_publicly_viewable( $object_id );
			}

			if ( 'term' === $object_type ) {
				$term = get_term( $object_id );
				if ( ! $term || is_wp_error( $term ) ) {
					return false;
				}

				$taxonomy = get_taxonomy( $term->taxonomy );

				return $taxonomy && ! empty( $taxonomy->publicly_queryable );
			}

			// The response for a user depends on the requester.
			return false;
		}

		/**
		 * Flush cached REST field values for an object.
		 *
		 * Can also be called with:
		 * do_action( 'meta_field_block_flush_rest_field_cache', $object_type, $object_id );
		 *
		 * @param string $object_type Object type: post, term, or user.
		 * @param int    $object_id   Object ID.
		 * @return void
		 */
		public function flush_rest_field_cache( $object_type, $object_id ) {
			if ( ! in_array( $object_type, [ 'post', 'term', 'user' ], true ) || ! $object_id ) {
				return;
			}

			wp_cache_delete( $this->get_rest_field_cache_key( $object_type, $object_id ), 'mfb' );
		}

		/**
		 * Flush cached post REST field values.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public function flush_post_rest_field_cache( $post_id ) {
			$this->flush_rest_field_cache( 'post', $post_id );
		}

		/**
		 * Flush cached term REST field values.
		 *
		 * @param int|array $term_ids Term ID or IDs.
		 * @return void
		 */
		public function flush_term_rest_field_cache( $term_ids ) {
			foreach ( (array) $term_ids as $term_id ) {
				$this->flush_rest_field_cache( 'term', $term_id );
			}
		}

		/**
		 * Flush cached user REST field values.
		 *
		 * @param int $user_id User ID.
		 * @return void
		 */
		public function flush_user_rest_field_cache( $user_id ) {
			$this->flush_rest_field_cache( 'user', $user_id );
		}

		/**
		 * Get the cache key for an object's REST field values.
		 *
		 * @param string $object_type Object type.
		 * @param int    $object_id   Object ID.
		 * @return string
		 */
		private function get_rest_field_cache_key( $object_type, $object_id ) {
			return 'rest_field_values_' . $object_type . '_' . $object_id;
		}

		/**
		 * Request and extract text-based REST field values.
		 *
		 * @param string $route      REST route.
		 * @return array|false
		 */
		private function request_text_rest_fields( $route ) {
			if ( self::$is_fetching_rest_fields ) {
				return false;
			}

			self::$is_fetching_rest_fields = true;

			try {
				$request = new \WP_REST_Request( 'GET', $route );
				$request->set_param( 'context', 'view' );
				$response = rest_do_request( $request );

				if ( is_wp_error( $response ) || ! $response instanceof \WP_REST_Response || $response->get_status() >= 400 ) {
					return false;
				}

				$data   = rest_get_server()->response_to_data( $response, false );
				$values = [];

				foreach ( $data as $name => $value ) {
					if ( is_scalar( $value ) ) {
						$values[ $name ] = (string) $value;
					}
				}

				return $values;
			} finally {
				self::$is_fetching_rest_fields = false;
			}
		}

		/**
		 * Get the REST route and registered type for an object.
		 *
		 * @param int    $object_id   Object ID.
		 * @param string $object_type Object type.
		 * @return array
		 */
		private function get_rest_route_data( $object_id, $object_type ) {
			if ( 'post' === $object_type && function_exists( 'rest_get_route_for_post' ) ) {
				$post = get_post( $object_id );
				if ( $post ) {
					$route = rest_get_route_for_post( $post );
					if ( $route ) {
						return [
							'route'       => $route,
							'object_type' => 'post',
						];
					}
				}
			} elseif ( 'term' === $object_type && function_exists( 'rest_get_route_for_term' ) ) {
				$term = get_term( $object_id );
				if ( $term && ! is_wp_error( $term ) ) {
					$route = rest_get_route_for_term( $term );
					if ( $route ) {
						return [
							'route'       => $route,
							'object_type' => 'term',
							'taxonomy'    => $term->taxonomy,
						];
					}
				}
			} elseif ( 'user' === $object_type ) {
				$user = get_userdata( $object_id );
				if ( $user ) {
					return [
						'route'       => '/wp/v2/users/' . $user->ID,
						'object_type' => 'user',
					];
				}
			}

			return [];
		}
	}
endif;

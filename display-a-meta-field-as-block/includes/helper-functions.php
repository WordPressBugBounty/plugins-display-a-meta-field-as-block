<?php
/**
 * Helper functions
 *
 * @package   MetaFieldBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2023, Phi Phan
 */

namespace MetaFieldBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_get_block_markup' ) ) :
	/**
	 * Build block markup.
	 *
	 * @param  string     $content     Block content.
	 * @param  array      $attributes  Block attributes.
	 * @param  WP_Block   $block       Block instance.
	 * @param  int|string $post_id     Post Id.
	 * @param  string     $object_type Object type.
	 * @param  boolean    $is_dynamic  Is a static block.
	 * @param  array      $args {
	 *   Optional: The additional parameters.
	 *   @type string $label The ACF field label.
	 * }
	 *
	 * @return string Returns the markup for the block.
	 */
	function meta_field_block_get_block_markup( $content, $attributes, $block, $post_id, $object_type = '', $is_dynamic = true, $args = [] ) {
		// Allow third-party plugins to alter the content.
		$content = apply_filters( 'meta_field_block_get_block_content', $content, $attributes, $block, $post_id, $object_type );
		$content = is_array( $content ) || is_object( $content ) ? '<code><em>' . __( 'This data type is not supported!', 'display-a-meta-field-as-block' ) . '</em></code>' : $content;

		if ( ! $is_dynamic ) {
			return $content;
		}

		// Build allowed html tags.
		$allowed_html_tags = meta_field_block_get_allowed_html_tags();

		if ( '' === trim( $content ) ) {
			// Hide the block.
			if ( $attributes['hideEmpty'] ?? false ) {
				return '';
			}

			// The empty message is a block attribute, so it has to be
			// sanitized before it is rendered. The KSES pass below is
			// skipped for a shortcode-shaped field name.
			$content = wp_kses( $attributes['emptyMessage'] ?? '', $allowed_html_tags );
		}

		// Get field type.
		$field_type = $attributes['fieldType'] ?? '';

		// Get field name.
		$field_name = $attributes['fieldName'] ?? '';

		// Don't filter shortcode. The `dynamic` field type runs the field
		// name as a shortcode, the output of the shortcode comes from the
		// plugin that registers it and it is trusted.
		$is_shortcode = 'dynamic' === $field_type && meta_field_block_is_shortcode_field_name( $field_name );
		if ( apply_filters( 'meta_field_block_kses_content', ! $is_shortcode, $attributes, $block, $post_id, $object_type, $content ) ) {
			// Escape content.
			$content = wp_kses( $content, $allowed_html_tags );
		}

		// Return early if we don't need the block wrapper.
		if ( apply_filters( 'meta_field_block_ignore_wrapper_block', 'dynamic' === $field_type && ( $attributes['fetchRawValue'] ?? false ), $attributes, $block, $post_id, $object_type, $content ) ) {
			return $content;
		}

		// Additional classes.
		$classes = '';

		// Ignore prefix, suffix.
		if ( ! apply_filters( 'meta_field_block_ignore_prefix_suffix', false, $attributes, $block, $post_id, $object_type, $content ) ) {
			$inner_tag = 'div' === ( $attributes['tagName'] ?? 'div' ) ? 'div' : 'span';

			// Wrap around a tag.
			$content = sprintf( '<%2$s class="value">%1$s</%2$s>', $content, $inner_tag );

			$prefix = $attributes['prefix'] ?? '';
			if ( ! $prefix && ( $attributes['labelAsPrefix'] ?? false ) ) {
				$field_label = $args['label'] ?? '';
				$prefix      = $field_label ? $field_label : meta_field_block_get_field_label( $attributes, $block, $post_id, $object_type );
			}
			$prefix = $prefix ? sprintf( '<%2$s class="prefix"%3$s>%1$s</%2$s>', wp_kses( $prefix, $allowed_html_tags ), $inner_tag, meta_field_block_build_prefix_suffix_style( $attributes['prefixSettings'] ?? '' ) ) : '';

			$suffix = $attributes['suffix'] ?? '';
			$suffix = $suffix ? sprintf( '<%2$s class="suffix"%3$s>%1$s</%2$s>', wp_kses( $suffix, $allowed_html_tags ), $inner_tag, meta_field_block_build_prefix_suffix_style( $attributes['suffixSettings'] ?? '' ) ) : '';

			// Addd prefix, suffix.
			$content = $prefix . $content . $suffix;

			if ( ! empty( $attributes['displayLayout'] ) ) {
				$classes .= " is-display-{$attributes['displayLayout']}";
			}
		}

		return meta_field_block_get_block_wrapper( $content, $attributes, $block, $post_id, $object_type, [ 'class' => $classes ] );
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_is_shortcode_field_name' ) ) :
	/**
	 * Check whether a field name is in the shortcode format
	 *
	 * A field name like `[my_shortcode]` or `[my_shortcode id="1"]` is
	 * handled as a shortcode by the `dynamic` field type.
	 *
	 * @param  mixed $field_name Field name.
	 *
	 * @return boolean Returns true when the field name is in the shortcode
	 *                 format.
	 */
	function meta_field_block_is_shortcode_field_name( $field_name ) {
		return is_string( $field_name )
			&& '' !== $field_name
			&& '[' === substr( $field_name, 0, 1 )
			&& ']' === substr( $field_name, -1 );
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_is_valid_field_type' ) ) :
	/**
	 * Check whether the field type is valid for the given meta type.
	 *
	 * The `option` field type reads a WordPress option (setting). It is only
	 * valid with the `option` meta type. With any other meta type, the block
	 * would read an arbitrary object meta value instead of a setting.
	 *
	 * @param  array $attributes Block attributes.
	 *
	 * @return boolean Returns true when the field type can be used.
	 */
	function meta_field_block_is_valid_field_type( $attributes ) {
		$field_type = $attributes['fieldType'] ?? '';
		$meta_type  = $attributes['metaType'] ?? '';

		// The other field types read an object, so they are always valid.
		if ( 'option' !== $field_type ) {
			return true;
		}

		// The option field type requires the option meta type.
		return 'option' === $meta_type;
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_get_field_label' ) ) :
	/**
	 * Get field label.
	 *
	 * @param  array      $attributes Block attributes.
	 * @param  WP_Block   $block      Block instance.
	 * @param  int|string $post_id    Post Id.
	 * @param  string     $object_type Object type.
	 *
	 * @return string Returns the field label.
	 */
	function meta_field_block_get_field_label( $attributes, $block, $post_id, $object_type ) {
		// Allow third-party plugins to alter the field label.
		$field_label = apply_filters( 'meta_field_block_get_field_label', '', $attributes, $block, $post_id, $object_type );

		if ( $field_label ) {
			return $field_label;
		}

		$field_type = $attributes['fieldType'] ?? '';
		$field_name = $attributes['fieldName'] ?? '';

		if ( 'acf' === $field_type ) {
			if ( ! \function_exists( 'get_field_object' ) ) {
				return $field_label;
			}

			$field = get_field_object( $field_name, $post_id );

			if ( $field ) {
				$field_label = $field['label'] ?? '';
			}
		} elseif ( 'mb' === $field_type ) {
			if ( ! \function_exists( 'rwmb_get_field_settings' ) ) {
				return $field_label;
			}

			$field = rwmb_get_field_settings( $field_name, $object_type ? [ 'object_type' => $object_type ] : '', $post_id );

			if ( $field ) {
				$field_label = $field['name'] ?? '';
			}
		}

		return $field_label;
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_get_block_wrapper' ) ) :
	/**
	 * Get the block wrapper.
	 *
	 * @param  array      $content Block content.
	 * @param  array      $attributes Block attributes.
	 * @param  WP_Block   $block Block instance.
	 * @param  int|string $post_id Post Id.
	 * @param  string     $object_type Object type.
	 * @param  array      $extra_attributes Additional attributes.
	 *
	 * @return string Returns block wrapper attributes.
	 */
	function meta_field_block_get_block_wrapper( $content, $attributes, $block, $post_id, $object_type, $extra_attributes = [] ) {
		// Allow adding extra attributes to the block attributes.
		$extra_attributes = apply_filters( 'meta_field_block_get_block_wrapper_extra_attributes', $extra_attributes, $attributes, $block, $post_id, $object_type );

		// Get classes.
		$classes = $extra_attributes['class'] ?? '';

		// Field type class.
		$field_type = $attributes['fieldType'] ?? 'meta';
		$classes   .= " is-{$field_type}-field";

		// Data type class.
		if ( $attributes['fieldSettings']['type'] ?? false ) {
			$classes .= " is-{$attributes['fieldSettings']['type']}-field";
		}

		// Text align.
		if ( isset( $attributes['textAlign'] ) ) {
			$classes .= " has-text-align-{$attributes['textAlign']}";
		}

		// Core attributes.
		$wrapper_attributes = get_block_wrapper_attributes(
			array(
				'class' => trim( $classes ),
				'style' => $extra_attributes['style'] ?? '',
				'id'    => $extra_attributes['id'] ?? '',
			)
		);

		// Custom attributes.
		$core_attributes = [ 'id', 'class', 'style' ];
		foreach ( $extra_attributes as $key => $value ) {
			if ( ! in_array( $key, $core_attributes, true ) ) {
				$value               = esc_attr( $value );
				$wrapper_attributes .= " {$key}=\"{$value}\"";
			}
		}

		$valid_tag_names = [ 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'span', 'p', 'header', 'footer', 'section' ];
		$tag_name        = in_array( $attributes['tagName'] ?? '', $valid_tag_names, true ) ? $attributes['tagName'] : 'div';

		return sprintf( '<%3$s %1$s>%2$s</%3$s>', $wrapper_attributes, $content, $tag_name );
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_sanitize_rest_value' ) ) :
	/**
	 * Sanitize a value for a REST response.
	 *
	 * The value of a field is not trusted: it may contain markup. The value
	 * is sanitized with the allowed html tags of the plugin, the way the
	 * content of a block is sanitized on the front end.
	 *
	 * A value without markup is not changed: the KSES pass normalizes the
	 * entities of the value, so a url with a query string would be broken.
	 *
	 * @param mixed $value The value to sanitize.
	 *
	 * @return mixed Returns the sanitized value.
	 */
	function meta_field_block_sanitize_rest_value( $value ) {
		if ( is_string( $value ) ) {
			// A value without markup cannot break out of an attribute or of
			// a tag, so it is not sanitized.
			if ( false === strpos( $value, '<' ) ) {
				return $value;
			}

			return wp_kses( $value, meta_field_block_get_allowed_html_tags() );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = meta_field_block_sanitize_rest_value( $item );
			}
		}

		return $value;
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_get_allowed_svg_tags' ) ) :
	/**
	 * Get allowed svg tags
	 *
	 * @return array Returns the array of allowed svg tags.
	 */
	function meta_field_block_get_allowed_svg_tags() {
		// SVG.
		$svg_core_attributes = [
			'id'       => true,
			'tabindex' => true,
			'class'    => true,
			'style'    => true,
		];

		$svg_presentation_attributes = [
			'clip-path'           => true,
			'clip-rule'           => true,
			'color'               => true,
			'color-interpolation' => true,
			'cursor'              => true,
			'display'             => true,
			'fill'                => true,
			'fill-opacity'        => true,
			'fill-rule'           => true,
			'filter'              => true,
			'mask'                => true,
			'opacity'             => true,
			'pointer-events'      => true,
			'shape-rendering'     => true,
			'stroke'              => true,
			'stroke-dasharray'    => true,
			'stroke-dashoffset'   => true,
			'stroke-linecap'      => true,
			'stroke-linejoin'     => true,
			'stroke-miterlimit'   => true,
			'stroke-opacity'      => true,
			'stroke-width'        => true,
			'transform'           => true,
			'vector-effect'       => true,
			'visibility'          => true,
		];

		// Allow common attributes of SVG images.
		$allowed_svg_tags['svg'] = array_merge(
			[
				'viewbox'             => true,
				'xmlns'               => true,
				'preserveaspectratio' => true,
				'width'               => true,
				'height'              => true,
				'x'                   => true,
				'y'                   => true,
				'title'               => true,
				'name'                => true,
				'role'                => true,
				'aria-hidden'         => true,
				'aria-labelledby'     => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['g'] = array_merge(
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['path'] = array_merge(
			[
				'd'          => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['line'] = array_merge(
			[
				'x1'         => true,
				'y1'         => true,
				'x2'         => true,
				'y2'         => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['rect'] = array_merge(
			[
				'x'          => true,
				'y'          => true,
				'rx'         => true,
				'ry'         => true,
				'width'      => true,
				'height'     => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['circle'] = array_merge(
			[
				'cx'         => true,
				'cy'         => true,
				'r'          => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['ellipse'] = array_merge(
			[
				'cx'         => true,
				'cy'         => true,
				'rx'         => true,
				'ry'         => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['polygon'] = array_merge(
			[
				'points'     => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['polyline'] = array_merge(
			[
				'points'     => true,
				'pathlength' => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		$allowed_svg_tags['text'] = array_merge(
			[
				'x'            => true,
				'y'            => true,
				'dx'           => true,
				'dy'           => true,
				'rotate'       => true,
				'lengthadjust' => true,
				'textlength'   => true,
			],
			$svg_core_attributes,
			$svg_presentation_attributes
		);

		return $allowed_svg_tags;
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_get_allowed_html_tags' ) ) :
	/**
	 * Get allowed html tags
	 *
	 * @return array Returns the array of allowed html tags.
	 */
	function meta_field_block_get_allowed_html_tags() {
		// Build allowed html tags from $allowedposttags .
		$allowed_html_tags = wp_kses_allowed_html( 'post' );

		// Allow displaying iframe.
		$allowed_html_tags['iframe'] = [
			'src'             => true,
			'id'              => true,
			'name'            => true,
			'width'           => true,
			'height'          => true,
			'title'           => true,
			'loading'         => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'frameborder'     => true,
			'class'           => true,
			'style'           => true,
		];

		// SVG.
		$allowed_svg_tags = meta_field_block_get_allowed_svg_tags();

		// Allow third-party to change it.
		return apply_filters( 'meta_field_block_kses_allowed_html', array_merge( $allowed_html_tags, $allowed_svg_tags ) );
	}
endif;

if ( ! function_exists( __NAMESPACE__ . '\meta_field_block_build_prefix_suffix_style' ) ) :
	/**
	 * Build style for prefix/suffix
	 *
	 * @param  array $setting_value
	 *
	 * @return string Returns the style string.
	 */
	function meta_field_block_build_prefix_suffix_style( $setting_value ) {
		$style = '';
		if ( ! $setting_value || ! is_array( $setting_value ) ) {
			return $style;
		}

		if ( $setting_value['fontSize'] ?? '' ) {
			$style .= 'font-size:' . $setting_value['fontSize'] . ';';
		}
		if ( $setting_value['fontWeight'] ?? '' ) {
			$style .= 'font-weight:' . $setting_value['fontWeight'] . ';';
		}
		if ( $setting_value['fontStyle'] ?? '' ) {
			$style .= 'font-style:' . $setting_value['fontStyle'] . ';';
		}
		if ( $setting_value['lineHeight'] ?? '' ) {
			$style .= 'line-height:' . $setting_value['lineHeight'] . ';';
		}

		// Add gap to prefix, suffix and value.
		$gap = $setting_value['gap']['top'] ?? '';
		if ( $gap ) {
			$style .= '--mfb--gap:' . ( strpos( $gap, 'var:preset|spacing|' ) !== false ? 'var(--wp--preset--spacing--' . str_replace( 'var:preset|spacing|', '', $gap ) . ')' : $gap ) . ';';
		}

		if ( $style ) {
			$style = ' style="' . esc_attr( $style ) . '"';
		}

		return $style;
	}
endif;

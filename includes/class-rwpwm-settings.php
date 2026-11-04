<?php
/**
 * Settings: defaults, sanitizing and storage.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All settings live in one option array, rwpwm_settings.
 */
class Rwpwm_Settings {

	/**
	 * The 9 positions, row by row.
	 *
	 * @var string[]
	 */
	const POSITIONS = array( 'top-left', 'top-center', 'top-right', 'center-left', 'center', 'center-right', 'bottom-left', 'bottom-center', 'bottom-right' );

	/**
	 * Default values. "sizes" empty means "the full image and every size at least 768px wide".
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'type'       => 'text',
			'text'       => '',
			'text_color' => '#ffffff',
			'text_size'  => 4,
			'image_id'   => 0,
			'image_size' => 20,
			'opacity'    => 70,
			'position'   => 'bottom-right',
			'margin'     => 3,
			'sizes'      => array(),
			'min_width'  => 300,
			'on_upload'  => false,
		);
	}

	/**
	 * Number settings: [min, max].
	 *
	 * @return array<string,int[]>
	 */
	public static function ranges() {
		return array(
			'text_size'  => array( 1, 20 ),
			'image_size' => array( 5, 100 ),
			'opacity'    => array( 5, 100 ),
			'margin'     => array( 0, 20 ),
			'min_width'  => array( 0, 5000 ),
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = get_option( RWPWM_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) );
	}

	/**
	 * The text to draw: the saved text, or "© Site name".
	 *
	 * @param array $settings Settings.
	 * @return string
	 */
	public static function text( $settings ) {
		$text = trim( (string) $settings['text'] );
		return '' !== $text ? $text : '© ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Every size that can carry a watermark: "full" plus the registered sizes, with their width.
	 *
	 * @return array<string,int> Size name => width (0 = no limit).
	 */
	public static function available_sizes() {
		$sizes = array( 'full' => 0 );
		foreach ( wp_get_registered_image_subsizes() as $name => $size ) {
			$sizes[ $name ] = (int) $size['width'];
		}
		return $sizes;
	}

	/**
	 * The sizes to watermark, with the default worked out when none were saved.
	 *
	 * @param array $settings Settings.
	 * @return string[]
	 */
	public static function sizes( $settings ) {
		if ( ! empty( $settings['sizes'] ) ) {
			return array_values( (array) $settings['sizes'] );
		}
		$sizes = array();
		foreach ( self::available_sizes() as $name => $width ) {
			if ( 'full' === $name || 0 === $width || $width >= 768 ) {
				$sizes[] = $name;
			}
		}
		return $sizes;
	}

	/**
	 * Sanitize callback for register_setting(), also used for preview requests.
	 *
	 * Unticked checkboxes are missing from the form, so booleans and the size list are read as "present = on".
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$clean    = $defaults;

		$clean['type']       = isset( $input['type'] ) && 'image' === $input['type'] ? 'image' : 'text';
		$clean['text']       = isset( $input['text'] ) ? substr( sanitize_text_field( (string) $input['text'] ), 0, 120 ) : '';
		$color               = isset( $input['text_color'] ) ? sanitize_hex_color( (string) $input['text_color'] ) : '';
		$clean['text_color'] = $color ? $color : $defaults['text_color'];
		$clean['image_id']   = isset( $input['image_id'] ) ? absint( $input['image_id'] ) : 0;
		$clean['position']   = isset( $input['position'] ) && in_array( $input['position'], self::POSITIONS, true ) ? $input['position'] : $defaults['position'];
		$clean['on_upload']  = ! empty( $input['on_upload'] );

		foreach ( self::ranges() as $key => $range ) {
			$value         = isset( $input[ $key ] ) ? absint( $input[ $key ] ) : $defaults[ $key ];
			$clean[ $key ] = max( $range[0], min( $range[1], $value ) );
		}

		$known          = array_keys( self::available_sizes() );
		$sizes          = isset( $input['sizes'] ) ? array_map( 'sanitize_key', (array) $input['sizes'] ) : array();
		$clean['sizes'] = array_values( array_intersect( $known, $sizes ) );
		if ( isset( $input['sizes_submitted'] ) && ! $clean['sizes'] ) {
			$clean['sizes'] = array( 'full' );
		}
		return $clean;
	}
}

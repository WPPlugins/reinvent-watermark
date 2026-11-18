<?php
/**
 * WordPress Abilities API: lets AI agents (the Reinvent WP Assistant through AI Agent, or MCP clients) read and
 * change Watermark settings from any wp-admin page.
 *
 * The same two tools exist as page tools on the Watermark page (public/rwpwm-admin.js), for sites without AI
 * Agent; on that page the assistant uses those, because they show the change on the page. Both read the same
 * allowlist (includes/assistant-settings.json, passed to the page by page_data()): nothing outside it (the
 * watermark image, which needs the media picker) is ever changed by the assistant.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abilities under the "reinvent-watermark" category.
 */
class Rwpwm_Abilities {

	/**
	 * Ability category slug (also the ability namespace).
	 */
	const CATEGORY = 'reinvent-watermark';

	/**
	 * Hooks. Does nothing on WordPress versions without the Abilities API (before 6.9).
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * The allowlist: settings the assistant may read and change, with what they mean and the allowed values.
	 * The sizes list gets the image sizes registered on this site as its options.
	 *
	 * @return array[]
	 */
	public static function settings() {
		static $raw = null;
		if ( null === $raw ) {
			$file = __DIR__ . '/assistant-settings.json';
			$data = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file inside the plugin.
			$raw  = is_array( $data ) && isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		}
		$settings = $raw;
		foreach ( $settings as $i => $setting ) {
			if ( 'sizes' === $setting['key'] ) {
				$settings[ $i ]['options'] = array_keys( Rwpwm_Settings::available_sizes() );
			}
		}
		return $settings;
	}

	/**
	 * The allowlisted settings' values as the page shows them (sizes: the sizes that get a watermark now).
	 *
	 * @param array $settings Rwpwm_Settings::all().
	 * @return array
	 */
	public static function values( $settings ) {
		$out = array();
		foreach ( self::settings() as $setting ) {
			$key         = $setting['key'];
			$out[ $key ] = 'sizes' === $key ? Rwpwm_Settings::sizes( $settings ) : $settings[ $key ];
		}
		return $out;
	}

	/**
	 * What the Watermark page's script needs for its page tools: the allowlist, the values and the saved settings.
	 *
	 * @return array
	 */
	public static function page_data() {
		$saved = Rwpwm_Settings::all();
		return array(
			'settings' => self::settings(),
			'values'   => self::values( $saved ),
			'saved'    => $saved,
		);
	}

	/**
	 * Checks one requested change against the allowlist.
	 *
	 * @param mixed $key   Setting key.
	 * @param mixed $value New value.
	 * @return array|WP_Error { setting, value } or the reason it was refused.
	 */
	public static function check_change( $key, $value ) {
		$setting = null;
		foreach ( self::settings() as $item ) {
			if ( $item['key'] === $key ) {
				$setting = $item;
				break;
			}
		}
		if ( ! $setting ) {
			return new WP_Error( 'rwpwm_not_allowed', sprintf( '"%s" isn\'t a setting the assistant can change.', is_scalar( $key ) ? (string) $key : 'that' ) );
		}
		switch ( $setting['type'] ) {
			case 'boolean':
				if ( ! is_bool( $value ) ) {
					return new WP_Error( 'rwpwm_invalid', $setting['key'] . ' needs true or false.' );
				}
				break;
			case 'number':
				$step = isset( $setting['step'] ) ? (int) $setting['step'] : 1;
				if ( ( ! is_int( $value ) && ! ( is_float( $value ) && floor( $value ) === $value ) ) || $value < $setting['min'] || $value > $setting['max'] || 0 !== ( (int) $value - $setting['min'] ) % $step ) {
					return new WP_Error( 'rwpwm_invalid', sprintf( '%s needs a whole number from %s to %s%s.', $setting['key'], $setting['min'], $setting['max'], $step > 1 ? ' in steps of ' . $step : '' ) );
				}
				$value = (int) $value;
				break;
			case 'choice':
				if ( ! is_string( $value ) || ! in_array( $value, $setting['options'], true ) ) {
					return new WP_Error( 'rwpwm_invalid', $setting['key'] . ' must be one of: ' . implode( ', ', $setting['options'] ) . '.' );
				}
				break;
			case 'list':
				$valid = is_array( $value ) && ! empty( $value );
				foreach ( $valid ? $value : array() as $item ) {
					if ( ! is_string( $item ) || ! in_array( $item, $setting['options'], true ) ) {
						$valid = false;
					}
				}
				if ( ! $valid ) {
					return new WP_Error( 'rwpwm_invalid', $setting['key'] . ' must be a list of at least one of: ' . implode( ', ', $setting['options'] ) . '.' );
				}
				$value = array_values( array_unique( $value ) );
				break;
			case 'text':
				if ( ! is_string( $value ) || mb_strlen( $value ) > $setting['max'] ) {
					return new WP_Error( 'rwpwm_invalid', sprintf( '%s needs text of at most %d characters.', $setting['key'], $setting['max'] ) );
				}
				break;
			case 'color':
				if ( ! is_string( $value ) || ! preg_match( '/^#([0-9a-f]{3}){1,2}$/i', $value ) ) {
					return new WP_Error( 'rwpwm_invalid', $setting['key'] . ' needs a hex color like #ffffff.' );
				}
				break;
			default:
				return new WP_Error( 'rwpwm_not_allowed', 'Unknown setting type.' );
		}
		return array(
			'setting' => $setting,
			'value'   => $value,
		);
	}

	/**
	 * Only administrators, like the plugin's own page and routes.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Register the category.
	 *
	 * @return void
	 */
	public static function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Watermark', 'reinvent-watermark' ),
				'description' => __( 'Read and change Watermark settings.', 'reinvent-watermark' ),
			)
		);
	}

	/**
	 * Register the abilities.
	 *
	 * @return void
	 */
	public static function register() {
		wp_register_ability(
			self::CATEGORY . '/get-settings',
			array(
				'label'               => __( 'Get Watermark settings', 'reinvent-watermark' ),
				'description'         => 'Watermark settings on this site that you can change: each with its key, label, what it does (about), where it is on the Watermark page (Media › Watermark), current value and allowed values. The watermark image itself is not included (it is chosen with the media picker on that page). Call this before set-settings; once you know the keys, pass `keys` to get only those (smaller). Read-only.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'keys' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Only these settings (keys from an earlier get-settings). Leave out for all.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'execute_callback'    => array( __CLASS__, 'get_settings' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			self::CATEGORY . '/set-settings',
			array(
				'label'               => __( 'Set Watermark settings', 'reinvent-watermark' ),
				'description'         => 'Change Watermark settings and save them. Send every change in `changes`: a key from get-settings and its new value (true/false, a whole number in range, one of the options, text, a hex color, or for sizes the whole new list). New settings apply to images watermarked from now on; images that already have a watermark keep it until the admin runs Watermark all images on the Watermark page. The admin approves first.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'changes' => array(
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => 20,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'key'   => array(
										'type'        => 'string',
										'description' => 'A key from get-settings.',
									),
									'value' => array(
										'type'        => array( 'boolean', 'number', 'string', 'array' ),
										'items'       => array( 'type' => 'string' ),
										'description' => 'The new value.',
									),
								),
								'required'   => array( 'key', 'value' ),
							),
						),
					),
					'required'             => array( 'changes' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( __CLASS__, 'set_settings' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Ability: the allowlisted settings with their values, meaning and allowed values; only `keys` when given.
	 *
	 * @param array $input { keys?: string[] }.
	 * @return array
	 */
	public static function get_settings( $input = array() ) {
		$values = self::values( Rwpwm_Settings::all() );
		$keys   = is_array( $input ) && isset( $input['keys'] ) && is_array( $input['keys'] ) ? array_filter( $input['keys'], 'is_string' ) : array();
		$out    = array();
		foreach ( self::settings() as $setting ) {
			if ( $keys && ! in_array( $setting['key'], $keys, true ) ) {
				continue;
			}
			$item = array(
				'key'   => $setting['key'],
				'label' => $setting['label'],
				'about' => $setting['about'],
			);
			if ( ! empty( $setting['where'] ) ) {
				$item['where'] = $setting['where'];
			}
			$item['type']  = $setting['type'];
			$item['value'] = $values[ $setting['key'] ];
			foreach ( array( 'options', 'option_info', 'min', 'max', 'step' ) as $field ) {
				if ( isset( $setting[ $field ] ) ) {
					$item[ $field ] = $setting[ $field ];
				}
			}
			$out[] = $item;
		}
		return array( 'settings' => $out );
	}

	/**
	 * Ability: checks and saves the given settings (only those keys), through the plugin's own sanitizing.
	 *
	 * @param array $input { changes: [{ key, value }] }.
	 * @return array|WP_Error
	 */
	public static function set_settings( $input ) {
		$changes = is_array( $input ) && isset( $input['changes'] ) && is_array( $input['changes'] ) ? $input['changes'] : array();
		if ( empty( $changes ) ) {
			return new WP_Error( 'rwpwm_invalid', 'No changes were given.' );
		}
		$checked = array();
		foreach ( $changes as $change ) {
			$change = is_array( $change ) ? $change : array();
			$result = self::check_change( isset( $change['key'] ) ? $change['key'] : null, isset( $change['value'] ) ? $change['value'] : null );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$checked[ $result['setting']['key'] ] = $result['value'];
		}

		$before = Rwpwm_Settings::all();
		$merged = array_merge( $before, $checked );
		if ( isset( $checked['type'] ) && 'image' === $checked['type'] && ! Rwpwm_Engine::logo_path( $merged ) ) {
			return new WP_Error( 'rwpwm_no_image', 'No watermark image is chosen yet. The admin chooses it on the Watermark page (Media › Watermark, Choose image); until then the type stays text.' );
		}
		$clean = Rwpwm_Settings::sanitize( $merged );
		update_option( RWPWM_OPTION, $clean );

		$from    = self::values( $before );
		$to      = self::values( Rwpwm_Settings::all() );
		$changed = array();
		foreach ( array_keys( $checked ) as $key ) {
			$changed[] = array(
				'key'  => $key,
				'from' => $from[ $key ],
				'to'   => $to[ $key ],
			);
		}
		return array(
			'saved'   => true,
			'changed' => $changed,
		);
	}
}

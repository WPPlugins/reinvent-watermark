<?php
/**
 * WordPress Abilities API: lets AI agents (the Reinvent WP Assistant through AI Agent, or MCP clients) check the
 * watermark status, list images, add and remove watermarks with the plugin's own engine (originals kept, so every
 * watermark can be removed), and read and change Watermark settings from any wp-admin page.
 *
 * The get-settings and set-settings tools also exist as page tools on the Watermark page (public/rwpwm-admin.js),
 * for sites without AI Agent; on that page the assistant uses those, because they show the change on the page.
 * Both read the same allowlist (includes/assistant-settings.json, passed to the page by page_data()): nothing
 * outside it (the watermark image, which needs the media picker) is ever changed by the assistant.
 *
 * Left out: the live preview (it returns a JPEG data URI, which is no use as text and too big for the assistant's
 * result limit) and an error log (the plugin has none; every add or remove result says why an image was skipped).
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
	 * Most images one list or one add/remove by ids may cover.
	 */
	const MAX_IDS = 50;

	/**
	 * Seconds one "all images" call keeps working before it hands back a cursor.
	 */
	const TIME_BOX = 15;

	/**
	 * Hooks. Does nothing on WordPress versions without the Abilities API (before 6.9).
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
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
	 * Why watermarks can't be drawn with these settings right now, in plain words for the assistant.
	 *
	 * @param array $settings Rwpwm_Settings::all().
	 * @return string Empty when ready.
	 */
	private static function problem( $settings ) {
		$support = Rwpwm_Engine::support();
		if ( ! $support['gd'] ) {
			return 'This server has no GD image library, so watermarks can\'t be drawn. The web host has to enable the PHP GD extension.';
		}
		if ( 'text' === $settings['type'] && ! $support['text'] ) {
			return 'This server\'s GD library has no font support (FreeType), so text watermarks can\'t be drawn. Use an image watermark: the admin chooses the image on the Watermark page (Media › Watermark, Choose image), then set type to image.';
		}
		if ( 'image' === $settings['type'] && ! Rwpwm_Engine::logo_path( $settings ) ) {
			return 'No watermark image is chosen, or its file is missing. The admin chooses it on the Watermark page (Media › Watermark, Choose image), or set type to text with set-settings.';
		}
		return '';
	}

	/**
	 * Image formats this server can watermark, as file extensions.
	 *
	 * @return string[]
	 */
	private static function formats() {
		return array_map(
			function ( $mime ) {
				return substr( $mime, 6 );
			},
			Rwpwm_Engine::mimes()
		);
	}

	/**
	 * The images that can get a watermark (the watermark image itself left out, as in the stats), counted or listed.
	 *
	 * @param string   $watermarked all, yes or no.
	 * @param int      $after       Only IDs above this one (0: all).
	 * @param int|null $limit       Null to count; otherwise how many rows, newest first.
	 * @param int      $offset      Rows to skip.
	 * @return int|array[] Count, or rows { ID, post_title, marked }.
	 */
	private static function images( $watermarked, $after = 0, $limit = null, $offset = 0 ) {
		global $wpdb;
		$mimes = Rwpwm_Engine::mimes();
		$in    = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		$where = 'yes' === $watermarked ? ' AND m.post_id IS NOT NULL' : ( 'no' === $watermarked ? ' AND m.post_id IS NULL' : '' );
		$args  = array_merge( array( Rwpwm_Engine::META ), $mimes, array( (int) Rwpwm_Settings::all()['image_id'], (int) $after ) );
		$from  = "FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN ({$in}) AND p.ID <> %d AND p.ID > %d{$where}";
		if ( null === $limit ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live count; $in holds one %s per MIME type, $where is one of two fixed strings.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) {$from}", $args ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live list; $in holds one %s per MIME type, $where is one of two fixed strings.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT p.ID, p.post_title, m.post_id AS marked {$from} ORDER BY p.ID DESC LIMIT %d OFFSET %d", array_merge( $args, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
	}

	/**
	 * Text cut to a length, for small results.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function cut( $text, $max ) {
		$text = (string) $text;
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}

	/**
	 * Ability: get-status.
	 *
	 * @return array
	 */
	public static function get_status() {
		$stats    = Rwpwm_Rest::stats()->get_data();
		$settings = Rwpwm_Settings::all();
		$support  = Rwpwm_Engine::support();
		$problem  = self::problem( $settings );
		$mark     = array( 'type' => $settings['type'] );
		if ( 'text' === $settings['type'] ) {
			$mark['text'] = Rwpwm_Settings::text( $settings );
		}
		$logo          = (int) $settings['image_id'];
		$mark['image'] = $logo && wp_attachment_is_image( $logo ) ? array(
			'id'    => $logo,
			'title' => self::cut( get_the_title( $logo ), 80 ),
		) : null;
		$mark['ready'] = '' === $problem;
		if ( $problem ) {
			$mark['problem'] = $problem;
		}
		return array(
			'server'                   => array(
				'gd'              => $support['gd'],
				'text_watermarks' => $support['text'],
				'formats'         => self::formats(),
			),
			'images'                   => array(
				'total'           => (int) $stats['total'],
				'watermarked'     => (int) $stats['watermarked'],
				'not_watermarked' => max( 0, (int) $stats['total'] - (int) $stats['watermarked'] ),
			),
			'watermark'                => $mark,
			'auto_watermark_on_upload' => (bool) $settings['on_upload'],
			'sizes'                    => Rwpwm_Settings::sizes( $settings ),
			'min_width'                => (int) $settings['min_width'],
		);
	}

	/**
	 * Ability: list-images.
	 *
	 * @param array $input { watermarked?, limit?, offset? }.
	 * @return array
	 */
	public static function list_images( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$filter = isset( $input['watermarked'] ) && in_array( $input['watermarked'], array( 'yes', 'no' ), true ) ? $input['watermarked'] : 'all';
		$limit  = isset( $input['limit'] ) ? max( 1, min( self::MAX_IDS, (int) $input['limit'] ) ) : 20;
		$offset = isset( $input['offset'] ) ? max( 0, (int) $input['offset'] ) : 0;
		$items  = array();
		foreach ( self::images( $filter, 0, $limit, $offset ) as $row ) {
			$id      = (int) $row['ID'];
			$meta    = wp_get_attachment_metadata( $id );
			$items[] = array(
				'id'          => $id,
				'title'       => self::cut( $row['post_title'], 80 ),
				'file'        => self::cut( get_post_meta( $id, '_wp_attached_file', true ), 100 ),
				'width'       => is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0,
				'watermarked' => null !== $row['marked'],
			);
		}
		return array(
			'total'  => self::images( $filter ),
			'offset' => $offset,
			'items'  => $items,
		);
	}

	/**
	 * Clean, unique, positive IDs (at most MAX_IDS).
	 *
	 * @param array $input Input with "ids".
	 * @return int[]
	 */
	private static function ids( $input ) {
		$ids = isset( $input['ids'] ) ? array_map( 'intval', (array) $input['ids'] ) : array();
		return array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::MAX_IDS );
	}

	/**
	 * Checks the input of add-watermark and remove-watermark.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error { ids, all }.
	 */
	private static function target( $input ) {
		$ids = self::ids( $input );
		$all = ! empty( $input['all'] );
		if ( $ids && $all ) {
			return new WP_Error( 'rwpwm_invalid', 'Pass either ids or all: true, not both.' );
		}
		if ( ! $ids && ! $all ) {
			return new WP_Error( 'rwpwm_invalid', 'Pass ids (from list-images) or all: true.' );
		}
		return array(
			'ids' => $ids,
			'all' => $all,
		);
	}

	/**
	 * Adds or removes the watermark on chosen images, one by one through Rwpwm_Media::run(), with a result per image.
	 *
	 * @param string $mode apply or remove.
	 * @param int[]  $ids  Attachment IDs.
	 * @return array
	 */
	private static function run_ids( $mode, $ids ) {
		$logo    = (int) Rwpwm_Settings::all()['image_id'];
		$done    = array();
		$redrawn = 0;
		$also    = 0;
		$failed  = array();
		$skipped = array();
		foreach ( $ids as $id ) {
			$post   = get_post( $id );
			$reason = '';
			if ( ! $post || 'attachment' !== $post->post_type ) {
				$reason = 'Not a Media Library item.';
			} elseif ( ! Rwpwm_Engine::can_watermark( $id ) ) {
				$reason = 'Not a ' . strtoupper( implode( ', ', self::formats() ) ) . ' image, so it never gets a watermark.';
			} elseif ( ! current_user_can( 'edit_post', $id ) ) {
				$reason = 'You can\'t edit this image.';
			} elseif ( 'apply' === $mode && $id === $logo ) {
				$reason = 'This is the watermark image itself; it never gets a watermark.';
			} elseif ( 'remove' === $mode && ! Rwpwm_Engine::is_watermarked( $id ) ) {
				$reason = 'It has no watermark.';
			}
			if ( $reason ) {
				$skipped[] = array(
					'id'     => $id,
					'reason' => $reason,
				);
				continue;
			}
			$had    = Rwpwm_Engine::is_watermarked( $id );
			$counts = Rwpwm_Media::run( $mode, array( $id ) );
			if ( $counts['failed'] ) {
				$error    = reset( $counts['errors'] );
				$failed[] = array(
					'id'    => $id,
					'error' => $error ? (string) $error['message'] : 'Unknown error.',
				);
				continue;
			}
			$done[] = $id;
			if ( 'apply' === $mode && $had ) {
				++$redrawn;
			}
			// Images sharing a file with this one got their originals back with it.
			$also += max( 0, (int) $counts['done'] - 1 );
		}
		$out = array( 'apply' === $mode ? 'added' : 'removed' => count( $done ) );
		if ( $redrawn ) {
			$out['redrawn'] = $redrawn;
		}
		if ( $also ) {
			$out['also_restored'] = $also;
		}
		$out['ids']     = $done;
		$out['failed']  = $failed;
		$out['skipped'] = $skipped;
		return $out;
	}

	/**
	 * One time-boxed step of "all images" through the bulk tool's cursor (Rwpwm_Rest::ids_after(), oldest first).
	 *
	 * @param string $mode   apply or remove.
	 * @param int    $after  Last ID already handled.
	 * @param bool   $redraw apply only: also redraw images that already have a watermark.
	 * @return array
	 */
	private static function run_all( $mode, $after, $redraw ) {
		$remove   = 'remove' === $mode;
		$deadline = microtime( true ) + self::TIME_BOX;
		$cursor   = max( 0, (int) $after );
		$done     = 0;
		$failed   = 0;
		$errors   = array();
		$checked  = 0;
		do {
			$ids  = Rwpwm_Rest::ids_after( $cursor, Rwpwm_Rest::BATCH, $remove );
			$full = count( $ids ) === Rwpwm_Rest::BATCH;
			foreach ( $ids as $id ) {
				if ( $checked && microtime( true ) >= $deadline ) {
					break 2;
				}
				$cursor = $id;
				++$checked;
				if ( ! $remove && ! $redraw && Rwpwm_Engine::is_watermarked( $id ) ) {
					continue;
				}
				$counts  = Rwpwm_Media::run( $mode, array( $id ) );
				$done   += $counts['done'];
				$failed += $counts['failed'];
				foreach ( $counts['errors'] as $code => $error ) {
					if ( ! isset( $errors[ $code ] ) ) {
						$errors[ $code ] = array(
							'message' => (string) $error['message'],
							'count'   => 0,
						);
					}
					$errors[ $code ]['count'] += $error['count'];
				}
			}
		} while ( $full );

		$remaining = self::images( $remove ? 'yes' : ( $redraw ? 'all' : 'no' ), $cursor );
		$out       = array(
			$remove ? 'removed' : 'added' => $done,
			'failed'                      => $failed,
			'errors'                      => array_slice( array_values( $errors ), 0, 10 ),
			'checked'                     => $checked,
			'next'                        => $cursor,
			'remaining'                   => $remaining,
			'finished'                    => 0 === $remaining,
		);
		if ( 0 === $remaining ) {
			$stats = Rwpwm_Rest::stats()->get_data();

			$out['without_watermark_now'] = max( 0, (int) $stats['total'] - (int) $stats['watermarked'] );
		}
		return $out;
	}

	/**
	 * Ability: add-watermark.
	 *
	 * @param array $input { ids?, all?, include_watermarked?, after? }.
	 * @return array|WP_Error
	 */
	public static function add_watermark( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$target = self::target( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$problem = self::problem( Rwpwm_Settings::all() );
		if ( $problem ) {
			return new WP_Error( 'rwpwm_not_ready', $problem );
		}
		if ( $target['ids'] ) {
			return self::run_ids( 'apply', $target['ids'] );
		}
		return self::run_all( 'apply', isset( $input['after'] ) ? (int) $input['after'] : 0, ! empty( $input['include_watermarked'] ) );
	}

	/**
	 * Ability: remove-watermark.
	 *
	 * @param array $input { ids?, all?, after? }.
	 * @return array|WP_Error
	 */
	public static function remove_watermark( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$target = self::target( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( $target['ids'] ) {
			return self::run_ids( 'remove', $target['ids'] );
		}
		return self::run_all( 'remove', isset( $input['after'] ) ? (int) $input['after'] : 0, false );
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
				'description' => __( 'Check the watermark status, list images, add or remove watermarks, and read and change Watermark settings.', 'reinvent-watermark' ),
			)
		);
	}

	/**
	 * Register the abilities.
	 *
	 * @return void
	 */
	public static function register() {
		$read_only = array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
		$ids_field = function ( $description ) {
			return array(
				'type'        => 'array',
				'description' => $description,
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => self::MAX_IDS,
			);
		};
		$after     = array(
			'type'        => 'integer',
			'minimum'     => 0,
			'default'     => 0,
			'description' => 'Only with all: the "next" value from the previous call, to continue where it stopped. 0 (or leave out) starts from the beginning.',
		);

		wp_register_ability(
			self::CATEGORY . '/get-status',
			array(
				'label'               => __( 'Check Watermark status', 'reinvent-watermark' ),
				'description'         => 'Shows whether this server can draw watermarks (the GD image library, and font support for text watermarks), which image formats can get one, how many Media Library images have a watermark and how many do not, what the watermark is (text and the text drawn, or the chosen image), whether it is ready to use (and the problem when not), whether new uploads get a watermark automatically, and which sizes and minimum width are watermarked. Use it first when the admin asks about watermarks, before add-watermark or remove-watermark. Read-only.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'execute_callback'    => array( __CLASS__, 'get_status' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => $read_only,
			)
		);

		wp_register_ability(
			self::CATEGORY . '/list-images',
			array(
				'label'               => __( 'List images and their watermark', 'reinvent-watermark' ),
				'description'         => 'Lists Media Library images that can get a watermark (JPEG, PNG and, when the server supports them, WebP and AVIF; never GIFs or the watermark image itself), newest first: id (pass these ids to add-watermark or remove-watermark), title, file in the uploads folder, width in pixels (images narrower than min_width from get-status are skipped when adding) and whether it has a watermark now. Filter with `watermarked` and page with `offset`; `total` is how many match. Read-only.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'watermarked' => array(
							'type'        => 'string',
							'enum'        => array( 'all', 'yes', 'no' ),
							'default'     => 'all',
							'description' => 'yes: only images with a watermark; no: only images without one; all (the default): both.',
						),
						'limit'       => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_IDS,
							'default'     => 20,
							'description' => 'How many images to return (1-50).',
						),
						'offset'      => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
							'description' => 'How many images to skip, for paging.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'execute_callback'    => array( __CLASS__, 'list_images' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => $read_only,
			)
		);

		wp_register_ability(
			self::CATEGORY . '/add-watermark',
			array(
				'label'               => __( 'Add watermark to images', 'reinvent-watermark' ),
				'description'         => 'Draws the watermark from the current settings into image files, in every size the settings pick. Pass `ids` (from list-images, at most 50) for chosen images, or `all: true` for every image that has no watermark yet (add `include_watermarked: true` to also redraw images that already have one, for example after the settings changed). With all, each call works for about 15 seconds; call again with `after` set to the returned "next" until "finished" is true, and tell the admin the progress (remaining). The image files are rewritten, but the original of every file is kept first in a private folder, and an image that already has a watermark is redrawn from its original, so watermarks never stack. It can be undone: remove-watermark puts the originals back exactly. Before approving, tell the admin how many images will change (from get-status or list-images), that visitors will see the watermark, and that it can be removed any time. GIFs, images narrower than the minimum width and the watermark image itself are skipped. Check get-status first: when it is not ready, this fails.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'ids'                 => $ids_field( 'Image ids from list-images. Leave out when using all.' ),
						'all'                 => array(
							'type'        => 'boolean',
							'description' => 'true: every image without a watermark (in steps; see after).',
						),
						'include_watermarked' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Only with all: also redraw images that already have a watermark, from their originals, with the current settings.',
						),
						'after'               => $after,
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( __CLASS__, 'add_watermark' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			self::CATEGORY . '/remove-watermark',
			array(
				'label'               => __( 'Remove watermark from images', 'reinvent-watermark' ),
				'description'         => 'Removes the watermark by putting the kept original files back (byte for byte) and deleting the kept copies. Pass `ids` (from list-images, at most 50) for chosen images, or `all: true` for every image with a watermark; with all, each call works for about 15 seconds; call again with `after` set to the returned "next" until "finished" is true. Use it when the admin wants a watermark gone or regrets adding one. Images that share a file with a restored image get their original back too. Before approving, tell the admin how many images will lose the watermark and that visitors will then see the clean images; add-watermark can put it back.',
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'ids'   => $ids_field( 'Image ids from list-images. Leave out when using all.' ),
						'all'   => array(
							'type'        => 'boolean',
							'description' => 'true: every image with a watermark (in steps; see after).',
						),
						'after' => $after,
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( __CLASS__, 'remove_watermark' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => array(
					'show_in_rest' => true,
					// Not destructive: it only puts the kept originals back, and add-watermark redraws the watermark.
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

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

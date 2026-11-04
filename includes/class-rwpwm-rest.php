<?php
/**
 * REST routes for the settings page: library counts, bulk batches and the live preview.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes under rwpwm/v1. Every route needs manage_options and the wp_rest nonce.
 */
class Rwpwm_Rest {

	/**
	 * Images per batch request.
	 */
	const BATCH = 5;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public static function routes() {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'rwpwm/v1',
			'/stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'stats' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			'rwpwm/v1',
			'/batch',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'batch' ),
				'permission_callback' => $admin,
				'args'                => array(
					'do'    => array(
						'type'     => 'string',
						'enum'     => array( 'apply', 'remove' ),
						'required' => true,
					),
					'after' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			'rwpwm/v1',
			'/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'preview' ),
				'permission_callback' => $admin,
				'args'                => array(
					'image'    => array(
						'type'     => 'integer',
						'required' => true,
					),
					'settings' => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
			)
		);
	}

	/**
	 * Image IDs after a given ID, oldest first.
	 *
	 * @param int  $after      Last ID already handled.
	 * @param int  $limit      How many.
	 * @param bool $watermarked Only images that have our watermark.
	 * @return int[]
	 */
	public static function ids_after( $after, $limit, $watermarked ) {
		global $wpdb;
		$mimes = Rwpwm_Engine::mimes();
		$in    = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		if ( $watermarked ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live batch cursor; $in holds one %s per MIME type.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'attachment' AND p.post_mime_type IN ({$in}) AND p.ID > %d ORDER BY p.ID ASC LIMIT %d", array_merge( array( Rwpwm_Engine::META ), $mimes, array( (int) $after, (int) $limit ) ) ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live batch cursor; $in holds one %s per MIME type.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type IN ({$in}) AND p.ID > %d ORDER BY p.ID ASC LIMIT %d", array_merge( $mimes, array( (int) $after, (int) $limit ) ) ) );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * How many images can be watermarked, and how many have a watermark now.
	 *
	 * @return WP_REST_Response
	 */
	public static function stats() {
		global $wpdb;
		$mimes = Rwpwm_Engine::mimes();
		$in    = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live counts; $in holds one %s per MIME type.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ({$in})", $mimes ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count.
		$marked = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", Rwpwm_Engine::META ) );
		$logo   = (int) Rwpwm_Settings::all()['image_id'];
		if ( $logo && Rwpwm_Engine::can_watermark( $logo ) ) {
			--$total; // The watermark image itself never gets a watermark.
		}
		$support = Rwpwm_Engine::support();
		return rest_ensure_response(
			array(
				'total'       => $total,
				'watermarked' => $marked,
				'gd'          => $support['gd'],
				'text'        => $support['text'],
			)
		);
	}

	/**
	 * One batch of "watermark all" or "remove from all".
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function batch( $request ) {
		$mode     = $request['do'];
		$ids      = self::ids_after( (int) $request['after'], self::BATCH, 'remove' === $mode );
		$counts   = Rwpwm_Media::run( $mode, $ids );
		$finished = count( $ids ) < self::BATCH;
		return rest_ensure_response(
			array(
				'done'     => $counts['done'],
				'failed'   => $counts['failed'],
				'errors'   => array_values( $counts['errors'] ),
				'checked'  => count( $ids ),
				'next'     => $ids ? end( $ids ) : (int) $request['after'],
				'finished' => $finished,
			)
		);
	}

	/**
	 * The watermark drawn on a small copy of an image, with the settings from the form (nothing is saved).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function preview( $request ) {
		$id = (int) $request['image'];
		if ( ! wp_attachment_is_image( $id ) ) {
			return new WP_Error( 'rwpwm_preview', __( 'Choose an image to preview.', 'reinvent-watermark' ), array( 'status' => 400 ) );
		}
		$settings = Rwpwm_Settings::sanitize( (array) $request['settings'] );
		$support  = Rwpwm_Engine::support();
		if ( 'text' === $settings['type'] && ! $support['text'] ) {
			return new WP_Error( 'rwpwm_no_freetype', __( 'Your server\'s GD library has no font support (FreeType). Use an image watermark instead.', 'reinvent-watermark' ), array( 'status' => 400 ) );
		}
		$src = Rwpwm_Engine::preview( $id, $settings );
		if ( is_wp_error( $src ) ) {
			$src->add_data( array( 'status' => 400 ) );
			return $src;
		}
		return rest_ensure_response( array( 'src' => $src ) );
	}
}

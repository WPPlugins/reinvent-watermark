<?php
/**
 * Media Library integration: watermark on upload, row and bulk actions, attachment status.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks into uploads and the Media Library screens.
 */
class Rwpwm_Media {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 20, 3 );
		add_action( 'delete_attachment', array( 'Rwpwm_Engine', 'forget' ) );
		add_filter( 'media_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'status_field' ), 10, 2 );
		add_action( 'admin_post_rwpwm_one', array( __CLASS__, 'handle_one' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Watermark new uploads, after WordPress has made every size.
	 *
	 * @param array  $meta    Metadata.
	 * @param int    $id      Attachment ID.
	 * @param string $context "create" for a new upload, "update" when an image is edited.
	 * @return array
	 */
	public static function on_upload( $meta, $id, $context = 'create' ) {
		$settings = Rwpwm_Settings::all();
		if ( 'create' !== $context || empty( $settings['on_upload'] ) || ! Rwpwm_Engine::can_watermark( $id ) ) {
			return $meta;
		}
		if ( 'image' === $settings['type'] && (int) $settings['image_id'] === (int) $id ) {
			return $meta; // Never watermark the watermark itself.
		}
		$result = Rwpwm_Engine::apply( $id, $meta, $settings );
		return is_wp_error( $result ) ? $meta : $result;
	}

	/**
	 * Admin URL for one action on one image.
	 *
	 * @param int    $id Attachment ID.
	 * @param string $mode apply or remove.
	 * @return string
	 */
	public static function action_url( $id, $mode ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=rwpwm_one&do=' . $mode . '&id=' . (int) $id ), 'rwpwm_one_' . (int) $id );
	}

	/**
	 * "Add watermark" / "Remove watermark" under each image in the list view.
	 *
	 * @param array   $actions Actions.
	 * @param WP_Post $post    Attachment.
	 * @return array
	 */
	public static function row_actions( $actions, $post ) {
		if ( ! Rwpwm_Engine::can_watermark( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}
		if ( Rwpwm_Engine::is_watermarked( $post->ID ) ) {
			$actions['rwpwm_apply']  = '<a href="' . esc_url( self::action_url( $post->ID, 'apply' ) ) . '">' . esc_html__( 'Watermark again', 'reinvent-watermark' ) . '</a>';
			$actions['rwpwm_remove'] = '<a href="' . esc_url( self::action_url( $post->ID, 'remove' ) ) . '">' . esc_html__( 'Remove watermark', 'reinvent-watermark' ) . '</a>';
		} else {
			$actions['rwpwm_apply'] = '<a href="' . esc_url( self::action_url( $post->ID, 'apply' ) ) . '">' . esc_html__( 'Add watermark', 'reinvent-watermark' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Bulk actions in the list view.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions['rwpwm_apply']  = __( 'Add watermark', 'reinvent-watermark' );
		$actions['rwpwm_remove'] = __( 'Remove watermark', 'reinvent-watermark' );
		return $actions;
	}

	/**
	 * Run a bulk action (WordPress has checked the bulk-media nonce).
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Attachment IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( 'rwpwm_apply', 'rwpwm_remove' ), true ) ) {
			return $redirect;
		}
		$counts = self::run( 'rwpwm_apply' === $action ? 'apply' : 'remove', array_map( 'intval', (array) $ids ) );
		return add_query_arg(
			array(
				'rwpwm_do'     => 'rwpwm_apply' === $action ? 'apply' : 'remove',
				'rwpwm_done'   => $counts['done'],
				'rwpwm_failed' => $counts['failed'],
			),
			$redirect
		);
	}

	/**
	 * Apply or remove on several images the user may edit.
	 *
	 * @param string $mode  apply or remove.
	 * @param int[]  $ids Attachment IDs.
	 * @return array{done:int,failed:int,errors:array<string,array{message:string,count:int}>} Errors by code, with how many images each one skipped.
	 */
	public static function run( $mode, $ids ) {
		$counts = array(
			'done'   => 0,
			'failed' => 0,
			'errors' => array(),
		);
		$logo   = (int) Rwpwm_Settings::all()['image_id'];
		Rwpwm_Engine::$released = array();
		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) || ! Rwpwm_Engine::can_watermark( $id ) || ( 'apply' === $mode && $id === $logo ) ) {
				continue;
			}
			if ( 'remove' === $mode && ! Rwpwm_Engine::is_watermarked( $id ) ) {
				continue;
			}
			$meta = 'apply' === $mode ? Rwpwm_Engine::apply( $id ) : Rwpwm_Engine::remove( $id );
			if ( is_wp_error( $meta ) ) {
				++$counts['failed'];
				$code = $meta->get_error_code();
				if ( ! isset( $counts['errors'][ $code ] ) ) {
					$counts['errors'][ $code ] = array(
						'message' => $meta->get_error_message(),
						'count'   => 0,
					);
				}
				++$counts['errors'][ $code ]['count'];
				continue;
			}
			wp_update_attachment_metadata( $id, $meta );
			++$counts['done'];
		}
		// Images that share files with one just restored got their originals back with it: count them too,
		// so "Remove from all" ends with the number the confirm promised.
		if ( 'remove' === $mode ) {
			$counts['done'] += count( array_unique( Rwpwm_Engine::$released ) );
		}
		return $counts;
	}

	/**
	 * One image, from a row action or the attachment details.
	 *
	 * @return void
	 */
	public static function handle_one() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'rwpwm_one_' . $id );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You can\'t change this image.', 'reinvent-watermark' ) );
		}
		$mode   = isset( $_GET['do'] ) && 'remove' === $_GET['do'] ? 'remove' : 'apply';
		$counts = self::run( $mode, array( $id ) );
		$back   = wp_get_referer() ? wp_get_referer() : admin_url( 'upload.php' );
		$args   = array(
			'rwpwm_do'     => $mode,
			'rwpwm_done'   => $counts['done'],
			'rwpwm_failed' => $counts['failed'],
		);
		if ( $counts['errors'] ) {
			$first               = reset( $counts['errors'] );
			$args['rwpwm_error'] = rawurlencode( $first['message'] );
		}
		wp_safe_redirect( add_query_arg( $args, remove_query_arg( array( 'rwpwm_do', 'rwpwm_done', 'rwpwm_failed', 'rwpwm_error' ), $back ) ) );
		exit;
	}

	/**
	 * Result notice after an action.
	 *
	 * @return void
	 */
	public static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of our own redirect parameters.
		if ( ! isset( $_GET['rwpwm_do'], $_GET['rwpwm_done'] ) ) {
			return;
		}
		$mode   = 'remove' === $_GET['rwpwm_do'] ? 'remove' : 'apply';
		$done   = absint( $_GET['rwpwm_done'] );
		$failed = isset( $_GET['rwpwm_failed'] ) ? absint( $_GET['rwpwm_failed'] ) : 0;
		$error  = isset( $_GET['rwpwm_error'] ) ? sanitize_text_field( wp_unslash( $_GET['rwpwm_error'] ) ) : '';
		// phpcs:enable
		if ( 'apply' === $mode ) {
			/* translators: %d: number of images */
			$message = sprintf( _n( 'Watermark added to %d image. The original is kept, so you can remove it any time.', 'Watermark added to %d images. The originals are kept, so you can remove it any time.', $done, 'reinvent-watermark' ), $done );
		} else {
			/* translators: %d: number of images */
			$message = sprintf( _n( 'Watermark removed from %d image: the original is back.', 'Watermark removed from %d images: the originals are back.', $done, 'reinvent-watermark' ), $done );
		}
		$class = $failed ? 'notice-warning' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $message );
		if ( $failed ) {
			/* translators: %d: number of images */
			echo ' ' . esc_html( sprintf( _n( '%d image was skipped:', '%d images were skipped:', $failed, 'reinvent-watermark' ), $failed ) ) . ' ' . esc_html( $error );
		}
		echo '</p></div>';
	}

	/**
	 * "Watermark: Added · Remove" in the attachment details.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public static function status_field( $fields, $post ) {
		if ( ! Rwpwm_Engine::can_watermark( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		if ( Rwpwm_Engine::is_watermarked( $post->ID ) ) {
			$html = esc_html__( 'Added', 'reinvent-watermark' ) . ' &middot; <a href="' . esc_url( self::action_url( $post->ID, 'remove' ) ) . '">' . esc_html__( 'Remove (put the original back)', 'reinvent-watermark' ) . '</a>';
		} else {
			$html = esc_html__( 'None', 'reinvent-watermark' ) . ' &middot; <a href="' . esc_url( self::action_url( $post->ID, 'apply' ) ) . '">' . esc_html__( 'Add watermark', 'reinvent-watermark' ) . '</a>';
		}
		$fields['rwpwm_status'] = array(
			'label' => __( 'Watermark', 'reinvent-watermark' ),
			'input' => 'html',
			'html'  => '<span class="rwpwm-status">' . $html . '</span>',
		);
		return $fields;
	}
}

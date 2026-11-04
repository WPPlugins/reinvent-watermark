<?php
/**
 * Remove the plugin's settings when it is deleted.
 *
 * Watermarked images and their kept originals stay: deleting the plugin must never lose an
 * original. To get the originals back, use "Remove from all" before deleting the plugin.
 * When no original is left, the empty private folder and its key are removed too.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'rwpwm_settings' );

$rwpwm_key = (string) get_option( 'rwpwm_folder_key', '' );
if ( '' !== $rwpwm_key ) {
	$rwpwm_dir      = wp_get_upload_dir()['basedir'] . '/reinvent-watermark-originals-' . $rwpwm_key;
	$rwpwm_has_kept = false;
	if ( is_dir( $rwpwm_dir ) ) {
		$rwpwm_files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $rwpwm_dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $rwpwm_files as $rwpwm_file ) {
			// Only the folder's own guard files may be left; anything else is a kept original.
			if ( $rwpwm_file->isFile() && ! in_array( $rwpwm_file->getFilename(), array( 'index.php', '.htaccess' ), true ) ) {
				$rwpwm_has_kept = true;
				break;
			}
		}
	}
	if ( ! $rwpwm_has_kept ) {
		global $wp_filesystem;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( is_dir( $rwpwm_dir ) && WP_Filesystem() ) {
			$wp_filesystem->delete( $rwpwm_dir, true );
		}
		delete_option( 'rwpwm_folder_key' );
	}
}

<?php
/**
 * Watermark engine: keep the originals, draw the watermark with GD, put the originals back.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Apply and remove watermarks on one attachment's files.
 *
 * Rules: a file is only changed after its original is copied to the private folder; an image that
 * already has a watermark is restored first, so watermarks never stack. Originals are kept per file,
 * and several attachments can point at the same file (imports, duplicate-media plugins), so a kept
 * original is never overwritten and is only deleted when no attachment lists it any more.
 */
class Rwpwm_Engine {

	/**
	 * Post meta with the watermarked files (paths relative to the uploads folder) and when.
	 */
	const META = '_rwpwm';

	/**
	 * Option with the random part of the private folder name.
	 */
	const KEY_OPTION = 'rwpwm_folder_key';

	/**
	 * Attachments whose watermark went away because a file they share was put back
	 * for another attachment (their originals are back too). The bulk tool counts them.
	 *
	 * @var int[]
	 */
	public static $released = array();

	/**
	 * Image types we can safely rewrite with GD.
	 *
	 * @return string[]
	 */
	public static function mimes() {
		$mimes = array( 'image/jpeg', 'image/png' );
		if ( function_exists( 'imagewebp' ) && function_exists( 'imagecreatefromwebp' ) ) {
			$mimes[] = 'image/webp';
		}
		if ( function_exists( 'imageavif' ) && function_exists( 'imagecreatefromavif' ) ) {
			$mimes[] = 'image/avif';
		}
		return $mimes;
	}

	/**
	 * Whether the server can draw watermarks at all, and text ones (FreeType).
	 *
	 * @return array{gd:bool,text:bool}
	 */
	public static function support() {
		static $support = null;
		if ( null === $support ) {
			$gd      = function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagecopyresampled' );
			$support = array(
				'gd'   => $gd,
				// Some builds report FreeType but can't use it, so measure a real text with our font.
				'text' => $gd && function_exists( 'imagettftext' ) && function_exists( 'imagettfbbox' ) && is_array( @imagettfbbox( 12, 0, RWPWM_DIR . 'fonts/DejaVuSans-Bold.ttf', 'Aa' ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed font check is the answer, not an error.
			);
		}
		return $support;
	}

	/**
	 * Whether this attachment currently has our watermark.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function is_watermarked( $id ) {
		$data = get_post_meta( $id, self::META, true );
		return is_array( $data ) && ! empty( $data['files'] );
	}

	/**
	 * Whether this attachment is an image type we can watermark.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public static function can_watermark( $id ) {
		return in_array( get_post_mime_type( $id ), self::mimes(), true );
	}

	/**
	 * The private folder for originals, created with guard files on first use.
	 *
	 * @return string Absolute path, no trailing slash. Empty when it can't be created.
	 */
	public static function originals_dir() {
		$key = get_option( self::KEY_OPTION );
		if ( ! $key ) {
			$key = strtolower( wp_generate_password( 12, false ) );
			update_option( self::KEY_OPTION, $key, false );
		}
		$dir = wp_get_upload_dir()['basedir'] . '/reinvent-watermark-originals-' . $key;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$guards = array(
			'.htaccess' => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		);
		foreach ( $guards as $name => $content ) {
			if ( ! is_file( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small guard files in our own folder.
			}
		}
		return $dir;
	}

	/**
	 * Files of this attachment that the settings say to watermark.
	 *
	 * @param int   $id       Attachment ID.
	 * @param array $meta     Attachment metadata.
	 * @param array $settings Settings.
	 * @param bool  $on_disk  Only files that exist (false: every size the settings pick, found or not).
	 * @return array<string,string> Absolute path => size name.
	 */
	public static function targets( $id, $meta, $settings, $on_disk = true ) {
		$file = get_attached_file( $id );
		if ( ! $file || ! is_array( $meta ) ) {
			return array();
		}
		$dir     = dirname( $file );
		$sizes   = Rwpwm_Settings::sizes( $settings );
		$min     = (int) $settings['min_width'];
		$targets = array();
		if ( in_array( 'full', $sizes, true ) && isset( $meta['width'] ) && (int) $meta['width'] >= $min ) {
			$targets[ $file ] = 'full';
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			if ( empty( $size['file'] ) || ! in_array( $name, $sizes, true ) || (int) $size['width'] < $min ) {
				continue;
			}
			$path = $dir . '/' . $size['file'];
			if ( ! isset( $targets[ $path ] ) ) {
				$targets[ $path ] = $name;
			}
		}
		if ( ! $on_disk ) {
			return $targets;
		}
		return array_filter(
			$targets,
			function ( $path ) {
				return is_file( $path );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Watermark one attachment. An existing watermark is removed first.
	 *
	 * @param int        $id       Attachment ID.
	 * @param array|null $meta     Attachment metadata (pass it while WordPress is still creating it).
	 * @param array|null $settings Settings (default: saved settings).
	 * @return array|WP_Error Updated metadata (file sizes refreshed), or an error. The caller saves the metadata.
	 */
	public static function apply( $id, $meta = null, $settings = null ) {
		$settings = $settings ? $settings : Rwpwm_Settings::all();
		$meta     = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id );
		$support  = self::support();
		if ( ! $support['gd'] ) {
			return new WP_Error( 'rwpwm_no_gd', __( 'Your server has no GD image library, so watermarks can\'t be drawn.', 'reinvent-watermark' ) );
		}
		if ( 'text' === $settings['type'] && ! $support['text'] ) {
			return new WP_Error( 'rwpwm_no_freetype', __( 'Your server\'s GD library has no font support (FreeType). Use an image watermark instead.', 'reinvent-watermark' ) );
		}
		if ( 'image' === $settings['type'] && ! self::logo_path( $settings ) ) {
			return new WP_Error( 'rwpwm_no_logo', __( 'Choose a watermark image first.', 'reinvent-watermark' ) );
		}
		if ( ! self::can_watermark( $id ) ) {
			return new WP_Error( 'rwpwm_type', __( 'This file type can\'t be watermarked.', 'reinvent-watermark' ) );
		}
		if ( self::is_watermarked( $id ) ) {
			$restored = self::remove( $id, $meta );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
			$meta = $restored;
		}

		$targets = self::targets( $id, $meta, $settings );
		if ( ! $targets && self::targets( $id, $meta, $settings, false ) ) {
			return new WP_Error( 'rwpwm_file_missing', __( 'The image file is missing from the uploads folder.', 'reinvent-watermark' ) );
		}
		if ( ! $targets ) {
			return new WP_Error( 'rwpwm_too_small', __( 'No size of this image is big enough to watermark.', 'reinvent-watermark' ) );
		}
		$dir = self::originals_dir();
		if ( ! $dir ) {
			return new WP_Error( 'rwpwm_folder', __( 'The folder for your original images can\'t be created. Check that the uploads folder is writable.', 'reinvent-watermark' ) );
		}

		// 1. Keep every original first. Stop if any copy fails, before anything is changed.
		// A file another attachment already watermarked has its original kept: never overwrite that
		// copy (it is the only clean one). Put it back on the file instead, so the file is drawn once.
		$kept   = array();
		$copied = array();
		foreach ( array_keys( $targets ) as $path ) {
			$rel  = self::relative( $path );
			$copy = $dir . '/' . $rel;
			if ( is_file( $copy ) ) {
				if ( ! @copy( $copy, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled right here.
					foreach ( $copied as $done ) {
						wp_delete_file( $dir . '/' . $done );
					}
					return new WP_Error( 'rwpwm_copy', __( 'The original image couldn\'t be kept, so nothing was changed.', 'reinvent-watermark' ) );
				}
				clearstatcache( true, $path );
				$kept[] = $rel;
				continue;
			}
			wp_mkdir_p( dirname( $copy ) );
			if ( ! @copy( $path, $copy ) || filesize( $copy ) !== filesize( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is handled right here.
				foreach ( $copied as $done ) {
					wp_delete_file( $dir . '/' . $done );
				}
				return new WP_Error( 'rwpwm_copy', __( 'The original image couldn\'t be kept, so nothing was changed.', 'reinvent-watermark' ) );
			}
			$kept[]   = $rel;
			$copied[] = $rel;
		}
		update_post_meta(
			$id,
			self::META,
			array(
				'files' => $kept,
				'time'  => time(),
			)
		);

		// 2. Draw. If one file fails, put every original back.
		$mime = get_post_mime_type( $id );
		foreach ( array_keys( $targets ) as $path ) {
			$drawn = self::draw_file( $path, $mime, $settings );
			if ( is_wp_error( $drawn ) ) {
				self::remove( $id, $meta );
				return $drawn;
			}
		}
		return self::refresh_filesizes( $id, $meta );
	}

	/**
	 * Remove the watermark: put the original files back and delete the kept copies.
	 *
	 * @param int        $id   Attachment ID.
	 * @param array|null $meta Attachment metadata.
	 * @return array|WP_Error Updated metadata, or an error when an original is missing.
	 */
	public static function remove( $id, $meta = null ) {
		$meta = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id );
		$data = get_post_meta( $id, self::META, true );
		if ( ! is_array( $data ) || empty( $data['files'] ) ) {
			return is_array( $meta ) ? $meta : array();
		}
		$dir     = self::originals_dir();
		$base    = wp_get_upload_dir()['basedir'];
		$missing = array();
		foreach ( $data['files'] as $rel ) {
			$copy = $dir . '/' . $rel;
			if ( ! $dir || ! is_file( $copy ) || ! @copy( $copy, $base . '/' . $rel ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported below.
				$missing[] = $rel;
				continue;
			}
			// The shared file is clean again, so it no longer has a watermark for any attachment.
			self::release_shared( $rel, $id );
			wp_delete_file( $copy );
		}
		if ( $missing ) {
			$data['files'] = $missing;
			update_post_meta( $id, self::META, $data );
			return new WP_Error( 'rwpwm_missing', __( 'Some original files couldn\'t be put back, so the watermark stays on them.', 'reinvent-watermark' ) );
		}
		delete_post_meta( $id, self::META );
		return self::refresh_filesizes( $id, is_array( $meta ) ? $meta : array() );
	}

	/**
	 * Delete the kept originals of an attachment that is being deleted.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public static function forget( $id ) {
		$data = get_post_meta( $id, self::META, true );
		$dir  = is_array( $data ) && ! empty( $data['files'] ) ? self::originals_dir() : '';
		if ( ! $dir ) {
			return;
		}
		foreach ( $data['files'] as $rel ) {
			if ( ! self::owners( $rel, $id ) ) {
				wp_delete_file( $dir . '/' . $rel );
			}
		}
	}

	/**
	 * Other attachments whose watermark record lists a kept file.
	 *
	 * @param string $rel    Kept file, relative to the uploads folder.
	 * @param int    $except Attachment to leave out.
	 * @return int[]
	 */
	private static function owners( $rel, $except ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '"' . $rel . '"' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live lookup of shared files; the result is checked exactly below.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND post_id <> %d", self::META, $like, (int) $except ) );
		return array_values(
			array_filter(
				array_map( 'intval', $ids ),
				function ( $other ) use ( $rel ) {
					$data = get_post_meta( $other, self::META, true );
					return is_array( $data ) && in_array( $rel, (array) ( $data['files'] ?? array() ), true );
				}
			)
		);
	}

	/**
	 * Drop a file that was just put back from the watermark records of the other attachments
	 * that share it, and refresh their stored file sizes.
	 *
	 * @param string $rel    File, relative to the uploads folder.
	 * @param int    $except Attachment whose own record the caller updates.
	 * @return void
	 */
	private static function release_shared( $rel, $except ) {
		foreach ( self::owners( $rel, $except ) as $other ) {
			$data  = get_post_meta( $other, self::META, true );
			$files = array_values( array_diff( (array) $data['files'], array( $rel ) ) );
			if ( $files ) {
				$data['files'] = $files;
				update_post_meta( $other, self::META, $data );
			} else {
				delete_post_meta( $other, self::META );
				self::$released[] = (int) $other;
			}
			$meta = wp_get_attachment_metadata( $other );
			if ( is_array( $meta ) ) {
				wp_update_attachment_metadata( $other, self::refresh_filesizes( $other, $meta ) );
			}
		}
	}

	/**
	 * Draw the watermark on one file and save it in the same format.
	 *
	 * @param string $path     File.
	 * @param string $mime     Its MIME type.
	 * @param array  $settings Settings.
	 * @return true|WP_Error
	 */
	public static function draw_file( $path, $mime, $settings ) {
		$image = self::load( $path, $mime );
		if ( ! $image ) {
			return new WP_Error( 'rwpwm_load', __( 'The image couldn\'t be opened.', 'reinvent-watermark' ) );
		}
		if ( ! self::draw( $image, $settings ) ) {
			self::free( $image );
			return new WP_Error( 'rwpwm_draw', __( 'The watermark couldn\'t be drawn, so the image wasn\'t changed.', 'reinvent-watermark' ) );
		}
		$saved = self::save( $image, $path, $mime );
		self::free( $image );
		clearstatcache( true, $path );
		return $saved ? true : new WP_Error( 'rwpwm_save', __( 'The watermarked image couldn\'t be saved.', 'reinvent-watermark' ) );
	}

	/**
	 * Draw the watermark onto a GD image.
	 *
	 * @param resource|GdImage $image    Image.
	 * @param array            $settings Settings.
	 * @return bool False when nothing could be drawn (no logo, or the font can't be used).
	 */
	public static function draw( $image, $settings ) {
		$w       = imagesx( $image );
		$h       = imagesy( $image );
		$opacity = max( 0, min( 100, (int) $settings['opacity'] ) ) / 100;
		$margin  = (int) round( $w * (int) $settings['margin'] / 100 );
		imagealphablending( $image, true );

		if ( 'image' === $settings['type'] ) {
			$logo = self::logo( $settings, (int) max( 1, round( $w * (int) $settings['image_size'] / 100 ) ), $opacity );
			if ( $logo ) {
				list( $x, $y ) = self::place( $settings['position'], $w, $h, imagesx( $logo ), imagesy( $logo ), $margin );
				imagecopy( $image, $logo, $x, $y, 0, 0, imagesx( $logo ), imagesy( $logo ) );
				self::free( $logo );
				return true;
			}
			return false;
		}

		$font = RWPWM_DIR . 'fonts/DejaVuSans-Bold.ttf';
		$text = Rwpwm_Settings::text( $settings );
		$px   = max( 8, $w * (int) $settings['text_size'] / 100 );
		$pt   = $px * 0.75; // GD sizes text in points at 96 DPI.
		$box  = @imagettfbbox( $pt, 0, $font, $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handled: nothing is drawn or saved.
		if ( ! is_array( $box ) ) {
			return false;
		}
		// Text wider (or taller) than the image inside its margins is made smaller, so it never runs off the edge.
		$fit_w = $w - 2 * $margin - max( 1, (int) round( $px / 24 ) );
		$fit_h = $h - 2 * $margin - max( 1, (int) round( $px / 24 ) );
		$scale = min( 1, $fit_w / max( 1, max( $box[2], $box[4] ) - min( $box[0], $box[6] ) ), $fit_h / max( 1, max( $box[1], $box[3] ) - min( $box[5], $box[7] ) ) );
		if ( $scale < 1 && $scale > 0 ) {
			$px  = $px * $scale;
			$pt  = $px * 0.75;
			$box = @imagettfbbox( $pt, 0, $font, $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handled: nothing is drawn or saved.
			if ( ! is_array( $box ) ) {
				return false;
			}
		}
		$min_x         = min( $box[0], $box[6] );
		$min_y         = min( $box[5], $box[7] );
		$tw            = max( $box[2], $box[4] ) - $min_x;
		$th            = max( $box[1], $box[3] ) - $min_y;
		list( $x, $y ) = self::place( $settings['position'], $w, $h, $tw, $th, $margin );

		$rgb    = sscanf( $settings['text_color'], '#%02x%02x%02x' );
		$shadow = imagecolorallocatealpha( $image, 0, 0, 0, (int) round( 127 - 127 * $opacity * 0.45 ) );
		$color  = imagecolorallocatealpha( $image, (int) $rgb[0], (int) $rgb[1], (int) $rgb[2], (int) round( 127 - 127 * $opacity ) );
		$offset = max( 1, (int) round( $px / 24 ) );
		imagettftext( $image, $pt, 0, (int) ( $x - $min_x + $offset ), (int) ( $y - $min_y + $offset ), $shadow, $font, $text );
		return false !== imagettftext( $image, $pt, 0, (int) ( $x - $min_x ), (int) ( $y - $min_y ), $color, $font, $text );
	}

	/**
	 * A small copy of an image with the watermark, for the settings preview. Nothing is saved.
	 *
	 * @param int   $id       Attachment ID.
	 * @param array $settings Settings to preview.
	 * @return string|WP_Error JPEG data URI.
	 */
	public static function preview( $id, $settings ) {
		$src  = wp_get_attachment_image_src( $id, 'large' );
		$file = get_attached_file( $id );
		if ( $src && ! empty( $src[0] ) && $file ) {
			$large = dirname( $file ) . '/' . wp_basename( $src[0] );
			$file  = is_file( $large ) ? $large : $file;
		}
		// An image that already has the watermark: preview on its kept original, as a re-apply
		// draws on it, so the old mark doesn't show beside the new one.
		if ( $file && self::is_watermarked( $id ) ) {
			$dir      = self::originals_dir();
			$original = $dir ? $dir . '/' . self::relative( $file ) : '';
			$file     = $original && is_file( $original ) ? $original : $file;
		}
		$image = $file && is_file( $file ) ? self::load( $file, (string) wp_get_image_mime( $file ) ) : false;
		if ( ! $image ) {
			return new WP_Error( 'rwpwm_load', __( 'The image couldn\'t be opened.', 'reinvent-watermark' ) );
		}
		$w     = imagesx( $image );
		$h     = imagesy( $image );
		$scale = min( 1, 640 / max( 1, $w ) );
		$small = imagecreatetruecolor( (int) max( 1, round( $w * $scale ) ), (int) max( 1, round( $h * $scale ) ) );
		imagefill( $small, 0, 0, imagecolorallocate( $small, 255, 255, 255 ) );
		imagecopyresampled( $small, $image, 0, 0, 0, 0, imagesx( $small ), imagesy( $small ), $w, $h );
		self::free( $image );
		if ( ! self::draw( $small, $settings ) ) {
			self::free( $small );
			return new WP_Error( 'rwpwm_draw', __( 'The watermark couldn\'t be drawn. Choose a watermark image, or check that your server supports text watermarks.', 'reinvent-watermark' ) );
		}
		ob_start();
		imagejpeg( $small, null, 85 );
		$jpeg = ob_get_clean();
		self::free( $small );
		return 'data:image/jpeg;base64,' . base64_encode( (string) $jpeg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Image data for an <img> preview.
	}

	/**
	 * The watermark logo, resized to a width and faded to the opacity.
	 *
	 * @param array $settings Settings.
	 * @param int   $width    Target width.
	 * @param float $opacity  0 to 1.
	 * @return resource|GdImage|false
	 */
	private static function logo( $settings, $width, $opacity ) {
		$path = self::logo_path( $settings );
		$src  = $path ? self::load( $path, (string) wp_get_image_mime( $path ) ) : false;
		if ( ! $src ) {
			return false;
		}
		$height = (int) max( 1, round( imagesy( $src ) * $width / max( 1, imagesx( $src ) ) ) );
		$logo   = imagecreatetruecolor( $width, $height );
		imagealphablending( $logo, false );
		imagesavealpha( $logo, true );
		imagefill( $logo, 0, 0, imagecolorallocatealpha( $logo, 0, 0, 0, 127 ) );
		imagecopyresampled( $logo, $src, 0, 0, 0, 0, $width, $height, imagesx( $src ), imagesy( $src ) );
		self::free( $src );
		if ( $opacity < 1 ) {
			imagefilter( $logo, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round( 127 * ( 1 - $opacity ) ) );
		}
		imagealphablending( $logo, true );
		return $logo;
	}

	/**
	 * File of the chosen watermark image.
	 *
	 * @param array $settings Settings.
	 * @return string Empty when none is chosen or it's missing.
	 */
	public static function logo_path( $settings ) {
		$id   = (int) $settings['image_id'];
		$path = $id && wp_attachment_is_image( $id ) ? get_attached_file( $id ) : '';
		return $path && is_file( $path ) ? $path : '';
	}

	/**
	 * Top-left corner for a box of the given size at a grid position.
	 *
	 * @param string $position Position name.
	 * @param int    $w        Image width.
	 * @param int    $h        Image height.
	 * @param int    $bw       Box width.
	 * @param int    $bh       Box height.
	 * @param int    $margin   Margin.
	 * @return int[]
	 */
	public static function place( $position, $w, $h, $bw, $bh, $margin ) {
		list( $row, $col ) = array_pad( explode( '-', 'center' === $position ? 'center-center' : $position ), 2, 'center' );
		$x                 = 'left' === $col ? $margin : ( 'right' === $col ? $w - $bw - $margin : ( $w - $bw ) / 2 );
		$y                 = 'top' === $row ? $margin : ( 'bottom' === $row ? $h - $bh - $margin : ( $h - $bh ) / 2 );
		return array( (int) round( max( 0, $x ) ), (int) round( max( 0, $y ) ) );
	}

	/**
	 * Free a GD image. Only needed before PHP 8.0: since then GD images are objects that
	 * free themselves, and imagedestroy() is deprecated (PHP 8.5).
	 *
	 * @param resource|GdImage $image GD image.
	 * @return void
	 */
	private static function free( $image ) {
		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $image ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated -- Only runs on PHP 7.4, where it is still needed.
		}
	}

	/**
	 * Open an image file as a true-colour GD image.
	 *
	 * @param string $path File.
	 * @param string $mime MIME type.
	 * @return resource|GdImage|false
	 */
	private static function load( $path, $mime ) {
		$open = array(
			'image/jpeg' => 'imagecreatefromjpeg',
			'image/png'  => 'imagecreatefrompng',
			'image/webp' => 'imagecreatefromwebp',
			'image/avif' => 'imagecreatefromavif',
			'image/gif'  => 'imagecreatefromgif',
		);
		if ( ! isset( $open[ $mime ] ) || ! function_exists( $open[ $mime ] ) || ! is_file( $path ) ) {
			return false;
		}
		$image = @call_user_func( $open[ $mime ], $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Broken files return false.
		if ( ! $image ) {
			return false;
		}
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		imagesavealpha( $image, true );
		return $image;
	}

	/**
	 * Save a GD image in the given format.
	 *
	 * @param resource|GdImage $image Image.
	 * @param string           $path  File.
	 * @param string           $mime  MIME type.
	 * @return bool
	 */
	private static function save( $image, $path, $mime ) {
		imagesavealpha( $image, true );
		switch ( $mime ) {
			case 'image/jpeg':
				return imagejpeg( $image, $path, 90 );
			case 'image/png':
				return imagepng( $image, $path, 6 );
			case 'image/webp':
				return imagewebp( $image, $path, 90 );
			case 'image/avif':
				return imageavif( $image, $path, 75 );
		}
		return false;
	}

	/**
	 * Path relative to the uploads folder.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private static function relative( $path ) {
		$base = trailingslashit( wp_get_upload_dir()['basedir'] );
		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : wp_basename( $path );
	}

	/**
	 * Store the new file sizes in the metadata (WordPress shows them in the Media Library).
	 *
	 * @param int   $id   Attachment ID.
	 * @param array $meta Metadata.
	 * @return array
	 */
	private static function refresh_filesizes( $id, $meta ) {
		$file = get_attached_file( $id );
		if ( $file && isset( $meta['filesize'] ) && is_file( $file ) ) {
			clearstatcache( true, $file );
			$meta['filesize'] = filesize( $file );
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $name => $size ) {
			$path = $file && ! empty( $size['file'] ) ? dirname( $file ) . '/' . $size['file'] : '';
			if ( $path && isset( $size['filesize'] ) && is_file( $path ) ) {
				clearstatcache( true, $path );
				$meta['sizes'][ $name ]['filesize'] = filesize( $path );
			}
		}
		return $meta;
	}
}

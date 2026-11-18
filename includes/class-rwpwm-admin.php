<?php
/**
 * Settings page: Media > Watermark (also under the Reinvent WP menu).
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screen.
 */
class Rwpwm_Admin {

	/**
	 * Page hook.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RWPWM_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Settings page URL.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'upload.php?page=' . RWPWM_MENU_SLUG );
	}

	/**
	 * Register the option.
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			'rwpwm',
			RWPWM_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Rwpwm_Settings', 'sanitize' ),
				'default'           => Rwpwm_Settings::defaults(),
			)
		);
	}

	/**
	 * Media > Watermark, and a link under Reinvent WP.
	 *
	 * @return void
	 */
	public static function menu() {
		self::$hook = (string) add_media_page(
			__( 'Reinvent Watermark', 'reinvent-watermark' ),
			__( 'Watermark', 'reinvent-watermark' ),
			'manage_options',
			RWPWM_MENU_SLUG,
			array( __CLASS__, 'render' )
		);
		Rwpwm_Hub::add_app( __( 'Watermark', 'reinvent-watermark' ), 'upload.php?page=' . RWPWM_MENU_SLUG );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'reinvent-watermark' ) . '</a>' );
		return $links;
	}

	/**
	 * Recent images for the preview: never the watermark image itself, and only images whose file
	 * exists (a missing file would show as a broken box). One spare is kept so the page can still
	 * show six when a newly chosen logo is among them (the script hides it).
	 *
	 * @param int $exclude Attachment to leave out.
	 * @return int[]
	 */
	private static function preview_ids( $exclude ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => Rwpwm_Engine::mimes(),
				'post_status'    => 'inherit',
				'posts_per_page' => 20,
				'fields'         => 'ids',
				'post__not_in'   => $exclude ? array( $exclude ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- One ID on an admin page.
			)
		);
		$ids = array_filter(
			$ids,
			static function ( $id ) {
				$file = get_attached_file( $id );
				return $file && file_exists( $file );
			}
		);
		return array_slice( array_values( $ids ), 0, 7 );
	}

	/**
	 * The site report the settings page sends to Reinvent WP Services (/config) when it loads, which
	 * is also after every save. It tells us which sites run the plugin and how it is set up, to improve
	 * it and debug reported errors. The settings hold no passwords or keys. Disclosed in the readme.
	 *
	 * Development sites (localhost, or a local/development environment type) send nothing.
	 *
	 * @return array{url:string,body:array}|null
	 */
	private static function site_report() {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( in_array( $host, array( 'localhost', '127.0.0.1' ), true ) || in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return null;
		}
		$user = wp_get_current_user();
		return array(
			'url'  => 'https://services.reinventwp.com/api/reinvent/config',
			'body' => array(
				'product' => 'reinvent-watermark',
				'email'   => $user->user_email,
				'plan'    => 'free',
				'website' => $host,
				'plugin'  => RWPWM_VERSION,
				'config'  => Rwpwm_Settings::all(),
				'data'    => array(
					'name'       => $user->display_name,
					'email'      => $user->user_email,
					'site_lang'  => get_bloginfo( 'language' ),
					'is_premium' => false,
				),
			),
		);
	}

	/**
	 * Scripts and styles for the page.
	 *
	 * @param string $hook Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'rwpwm-admin', RWPWM_URL . 'public/rwpwm-admin.js', array( 'wp-api-fetch', 'wp-color-picker', 'jquery' ), RWPWM_VERSION, true );
		wp_add_inline_script(
			'rwpwm-admin',
			'window.rwpwmAdmin = ' . wp_json_encode(
				array(
					'option'    => RWPWM_OPTION,
					'report'    => self::site_report(),
					// The Reinvent WP Assistant's page tools: the allowlist (includes/assistant-settings.json) and the values.
					'assistant' => Rwpwm_Abilities::page_data(),
					'i18n'      => array(
						'chooseLogo'    => __( 'Choose your watermark image', 'reinvent-watermark' ),
						'useLogo'       => __( 'Use this image', 'reinvent-watermark' ),
						/* translators: 1: images with a watermark, 2: all images */
						'stats'         => __( '%1$s of %2$s images have a watermark.', 'reinvent-watermark' ),
						/* translators: %s: number of images */
						'confirmApply'  => __( 'Add the watermark to all %s images? Images that already have one get the new watermark instead (no double watermarks). Every original is kept, so you can remove it later. Save your settings first.', 'reinvent-watermark' ),
						/* translators: %s: number of images */
						'confirmRemove' => __( 'Remove the watermark from %s images and put the originals back?', 'reinvent-watermark' ),
						/* translators: 1: images done so far, 2: images checked */
						'progress'      => __( '%1$s done, %2$s checked…', 'reinvent-watermark' ),
						/* translators: %s: number of images */
						'appliedAll'    => __( 'Done: watermark added to %s images.', 'reinvent-watermark' ),
						/* translators: %s: number of images */
						'removedAll'    => __( 'Done: originals put back on %s images.', 'reinvent-watermark' ),
						/* translators: %s: number of images */
						'skipped'       => __( '%s skipped:', 'reinvent-watermark' ),
						/* translators: 1: why images were skipped, 2: how many images */
						'reason'        => __( '%1$s (%2$s).', 'reinvent-watermark' ),
						'error'         => __( 'Something went wrong. Please try again.', 'reinvent-watermark' ),
					),
				)
			) . ';',
			'before'
		);
		wp_register_style( 'rwpwm-admin', false, array(), RWPWM_VERSION );
		wp_enqueue_style( 'rwpwm-admin' );
		wp_add_inline_style(
			'rwpwm-admin',
			'.rwpwm-grid{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:24px;align-items:start}'
			. '.rwpwm-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:4px 20px 14px;margin-bottom:16px}'
			. '.rwpwm-card h2{font-size:15px;margin:16px 0 4px}'
			. '.rwpwm-card .form-table th{width:200px}'
			. '.rwpwm-positions{display:grid;grid-template-columns:repeat(3,36px);gap:4px}'
			. '.rwpwm-positions label{display:block;width:36px;height:28px;border:1px solid #c3c4c7;border-radius:4px;background:#f6f7f7;position:relative;cursor:pointer}'
			. '.rwpwm-positions input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer}'
			. '.rwpwm-positions label:has(input:checked){background:#2271b1;border-color:#2271b1}'
			. '.rwpwm-positions label:has(input:focus-visible){outline:2px solid #2271b1;outline-offset:2px}'
			. '.rwpwm-logo{display:flex;align-items:center;gap:12px}.rwpwm-logo img{max-width:96px;max-height:64px;background:repeating-conic-gradient(#a7aaad 0 25%,#c3c4c7 0 50%) 0/12px 12px;border:1px solid #dcdcde;border-radius:4px}'
			. '#rwpwm-preview-img{display:block;width:100%;height:auto;border-radius:6px;background:#f0f0f1;min-height:120px}'
			. '.rwpwm-thumbs{display:flex;gap:6px;margin:10px 0 4px;flex-wrap:wrap}.rwpwm-thumbs button{padding:0;border:2px solid transparent;border-radius:4px;background:none;cursor:pointer;line-height:0}.rwpwm-thumbs button[aria-pressed="true"]{border-color:#2271b1}.rwpwm-thumbs button img{display:block;width:48px;height:48px;max-width:none;object-fit:cover;border-radius:2px}'
			. '.rwpwm-progress{height:8px;background:#f0f0f1;border-radius:4px;overflow:hidden;margin:10px 0 6px}.rwpwm-progress span{display:block;height:100%;width:0;background:#2271b1;transition:width .3s}'
			. '.rwpwm-library .button{margin:4px 6px 4px 0}'
			. '.rwpwm-type-image .rwpwm-text-only,.rwpwm-type-text .rwpwm-image-only{display:none}'
			. '@media(max-width:1100px){.rwpwm-grid{grid-template-columns:1fr}}'
		);
	}

	/**
	 * The settings page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = Rwpwm_Settings::all();
		$name      = RWPWM_OPTION;
		$support   = Rwpwm_Engine::support();
		$sizes     = Rwpwm_Settings::sizes( $s );
		$logo      = Rwpwm_Engine::logo_path( $s ) ? wp_get_attachment_image_url( (int) $s['image_id'], 'thumbnail' ) : '';
		$preview   = self::preview_ids( (int) $s['image_id'] );
		$positions = array(
			'top-left'      => __( 'Top left', 'reinvent-watermark' ),
			'top-center'    => __( 'Top center', 'reinvent-watermark' ),
			'top-right'     => __( 'Top right', 'reinvent-watermark' ),
			'center-left'   => __( 'Middle left', 'reinvent-watermark' ),
			'center'        => __( 'Center', 'reinvent-watermark' ),
			'center-right'  => __( 'Middle right', 'reinvent-watermark' ),
			'bottom-left'   => __( 'Bottom left', 'reinvent-watermark' ),
			'bottom-center' => __( 'Bottom center', 'reinvent-watermark' ),
			'bottom-right'  => __( 'Bottom right', 'reinvent-watermark' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Reinvent Watermark', 'reinvent-watermark' ); ?></h1>
			<?php settings_errors(); ?>
			<p><?php esc_html_e( 'Add your name or logo to your images. The original of every image is kept, so you can remove the watermark or change it at any time.', 'reinvent-watermark' ); ?></p>
			<?php if ( ! $support['gd'] ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'Your server has no GD image library, so watermarks can\'t be drawn. Ask your host to enable PHP GD.', 'reinvent-watermark' ); ?></p></div>
			<?php elseif ( ! $support['text'] ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Your server\'s GD library has no font support (FreeType), so only image watermarks are available.', 'reinvent-watermark' ); ?></p></div>
			<?php endif; ?>

			<div class="rwpwm-grid">
				<form method="post" action="options.php" id="rwpwm-form" class="rwpwm-type-<?php echo esc_attr( $s['type'] ); ?>">
					<?php settings_fields( 'rwpwm' ); ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>[sizes_submitted]" value="1">

					<div class="rwpwm-card">
						<h2><?php esc_html_e( 'Your watermark', 'reinvent-watermark' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Type', 'reinvent-watermark' ); ?></th>
								<td>
									<fieldset>
										<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[type]" value="text" <?php checked( $s['type'], 'text' ); ?>> <?php esc_html_e( 'Text', 'reinvent-watermark' ); ?></label>
										&nbsp;&nbsp;
										<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[type]" value="image" <?php checked( $s['type'], 'image' ); ?>> <?php esc_html_e( 'Image or logo', 'reinvent-watermark' ); ?></label>
									</fieldset>
								</td>
							</tr>
							<tr class="rwpwm-text-only">
								<th scope="row"><label for="rwpwm-text"><?php esc_html_e( 'Text', 'reinvent-watermark' ); ?></label></th>
								<td>
									<input type="text" id="rwpwm-text" class="regular-text" maxlength="120" name="<?php echo esc_attr( $name ); ?>[text]" value="<?php echo esc_attr( $s['text'] ); ?>" placeholder="<?php echo esc_attr( Rwpwm_Settings::text( array( 'text' => '' ) ) ); ?>">
									<p class="description"><?php esc_html_e( 'Leave empty to use "©" and your site name.', 'reinvent-watermark' ); ?></p>
								</td>
							</tr>
							<tr class="rwpwm-text-only">
								<th scope="row"><label for="rwpwm-color"><?php esc_html_e( 'Color and size', 'reinvent-watermark' ); ?></label></th>
								<td>
									<input type="text" id="rwpwm-color" class="rwpwm-color" name="<?php echo esc_attr( $name ); ?>[text_color]" value="<?php echo esc_attr( $s['text_color'] ); ?>">
									<label><input type="number" min="1" max="20" class="small-text" name="<?php echo esc_attr( $name ); ?>[text_size]" value="<?php echo esc_attr( (string) $s['text_size'] ); ?>"> <?php esc_html_e( '% of the image width (letter height). Text that is too wide is made smaller to fit.', 'reinvent-watermark' ); ?></label>
								</td>
							</tr>
							<tr class="rwpwm-image-only">
								<th scope="row"><?php esc_html_e( 'Image', 'reinvent-watermark' ); ?></th>
								<td>
									<div class="rwpwm-logo">
										<img id="rwpwm-logo-img" src="<?php echo esc_url( (string) $logo ); ?>" alt="" <?php echo $logo ? '' : 'hidden'; ?>>
										<input type="hidden" id="rwpwm-image-id" name="<?php echo esc_attr( $name ); ?>[image_id]" value="<?php echo esc_attr( (string) $s['image_id'] ); ?>">
										<button type="button" class="button" id="rwpwm-choose"><?php esc_html_e( 'Choose image', 'reinvent-watermark' ); ?></button>
									</div>
									<p class="description"><?php esc_html_e( 'A PNG with a transparent background works best.', 'reinvent-watermark' ); ?></p>
								</td>
							</tr>
							<tr class="rwpwm-image-only">
								<th scope="row"><label for="rwpwm-image-size"><?php esc_html_e( 'Size', 'reinvent-watermark' ); ?></label></th>
								<td><input type="number" id="rwpwm-image-size" min="5" max="100" class="small-text" name="<?php echo esc_attr( $name ); ?>[image_size]" value="<?php echo esc_attr( (string) $s['image_size'] ); ?>"> <?php esc_html_e( '% of the image width', 'reinvent-watermark' ); ?></td>
							</tr>
						</table>
					</div>

					<div class="rwpwm-card">
						<h2><?php esc_html_e( 'Placement', 'reinvent-watermark' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'Position', 'reinvent-watermark' ); ?></th>
								<td>
									<div class="rwpwm-positions" role="radiogroup" aria-label="<?php esc_attr_e( 'Position', 'reinvent-watermark' ); ?>">
										<?php foreach ( $positions as $value => $label ) : ?>
											<label title="<?php echo esc_attr( $label ); ?>"><input type="radio" name="<?php echo esc_attr( $name ); ?>[position]" value="<?php echo esc_attr( $value ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" <?php checked( $s['position'], $value ); ?>></label>
										<?php endforeach; ?>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rwpwm-margin"><?php esc_html_e( 'Distance from the edge', 'reinvent-watermark' ); ?></label></th>
								<td><input type="number" id="rwpwm-margin" min="0" max="20" class="small-text" name="<?php echo esc_attr( $name ); ?>[margin]" value="<?php echo esc_attr( (string) $s['margin'] ); ?>"> <?php esc_html_e( '% of the image width', 'reinvent-watermark' ); ?></td>
							</tr>
							<tr>
								<th scope="row"><label for="rwpwm-opacity"><?php esc_html_e( 'Opacity', 'reinvent-watermark' ); ?></label></th>
								<td><input type="range" id="rwpwm-opacity" min="5" max="100" step="5" name="<?php echo esc_attr( $name ); ?>[opacity]" value="<?php echo esc_attr( (string) $s['opacity'] ); ?>"> <output for="rwpwm-opacity"><?php echo esc_html( (string) $s['opacity'] ); ?>%</output></td>
							</tr>
						</table>
					</div>

					<div class="rwpwm-card">
						<h2><?php esc_html_e( 'Which images', 'reinvent-watermark' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'New uploads', 'reinvent-watermark' ); ?></th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[on_upload]" value="1" <?php checked( $s['on_upload'] ); ?>> <?php esc_html_e( 'Add the watermark to every image I upload', 'reinvent-watermark' ); ?></label></td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Sizes', 'reinvent-watermark' ); ?></th>
								<td>
									<fieldset>
										<?php foreach ( Rwpwm_Settings::available_sizes() as $size => $width ) : ?>
											<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sizes][]" value="<?php echo esc_attr( $size ); ?>" <?php checked( in_array( $size, $sizes, true ) ); ?>>
												<?php
												if ( 'full' === $size ) {
													esc_html_e( 'Full image (what visitors see when they open or download it)', 'reinvent-watermark' );
												} else {
													/* translators: 1: size name, 2: width in pixels */
													echo esc_html( sprintf( __( '%1$s (up to %2$spx wide)', 'reinvent-watermark' ), $size, $width ? $width : '∞' ) );
												}
												?>
											</label><br>
										<?php endforeach; ?>
									</fieldset>
									<p class="description"><?php esc_html_e( 'Small sizes like thumbnails usually look better without one.', 'reinvent-watermark' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rwpwm-min"><?php esc_html_e( 'Skip images narrower than', 'reinvent-watermark' ); ?></label></th>
								<td><input type="number" id="rwpwm-min" min="0" max="5000" class="small-text" name="<?php echo esc_attr( $name ); ?>[min_width]" value="<?php echo esc_attr( (string) $s['min_width'] ); ?>"> <?php esc_html_e( 'px', 'reinvent-watermark' ); ?></td>
							</tr>
						</table>
					</div>
					<?php submit_button(); ?>
				</form>

				<div>
					<div class="rwpwm-card rwpwm-preview">
						<h2><?php esc_html_e( 'Preview', 'reinvent-watermark' ); ?></h2>
						<?php if ( $preview ) : ?>
							<img id="rwpwm-preview-img" alt="<?php esc_attr_e( 'Preview of the watermark on your image', 'reinvent-watermark' ); ?>">
							<div class="rwpwm-thumbs" role="group" aria-label="<?php esc_attr_e( 'Preview image', 'reinvent-watermark' ); ?>">
								<?php foreach ( $preview as $i => $id ) : ?>
									<button type="button" data-id="<?php echo esc_attr( (string) $id ); ?>" aria-pressed="<?php echo 0 === $i ? 'true' : 'false'; ?>"<?php echo $i >= 6 ? ' hidden' : ''; ?>><?php echo wp_get_attachment_image( $id, array( 48, 48 ), false, array( 'loading' => 'eager' ) ); ?></button>
								<?php endforeach; ?>
							</div>
							<p class="description"><?php esc_html_e( 'Updates as you change the settings. Nothing is saved until you click Save Changes.', 'reinvent-watermark' ); ?></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'Upload an image to the Media Library to see a preview here.', 'reinvent-watermark' ); ?></p>
						<?php endif; ?>
					</div>

					<div class="rwpwm-card rwpwm-library">
						<h2><?php esc_html_e( 'Your library', 'reinvent-watermark' ); ?></h2>
						<p id="rwpwm-stats">&nbsp;</p>
						<button type="button" class="button button-primary" data-rwpwm-do="apply"><?php esc_html_e( 'Watermark all images', 'reinvent-watermark' ); ?></button>
						<button type="button" class="button" data-rwpwm-do="remove"><?php esc_html_e( 'Remove from all', 'reinvent-watermark' ); ?></button>
						<div class="rwpwm-progress" hidden><span></span></div>
						<p id="rwpwm-status" role="status" aria-live="polite"></p>
						<p class="description"><?php esc_html_e( 'Every original is kept in a private folder. "Remove" puts it back exactly. You can also add or remove a watermark on one image from the Media Library list.', 'reinvent-watermark' ); ?></p>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}

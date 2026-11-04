<?php
/**
 * "Reinvent WP" admin menu shared by all Reinvent WP plugins.
 *
 * Same idea as Meow Apps' common/admin.php: every plugin ships its own copy of
 * this file under its own class name. The copy with the highest HUB_VERSION
 * registers the top-level menu and the dashboard; every plugin then adds its
 * own submenu with Rwpwm_Hub::add_app(). Keep the shared names below
 * (reinventwp_hub, reinventwp-apps) identical in every plugin.
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared Reinvent WP menu.
 */
class Rwpwm_Hub {

	/**
	 * Bump when the menu or dashboard changes; the highest version wins.
	 */
	const HUB_VERSION = '1.0.12';

	/**
	 * Top-level menu slug shared by all Reinvent WP plugins.
	 */
	const SLUG = 'reinventwp-apps';

	/**
	 * Register this copy as a candidate.
	 *
	 * @return void
	 */
	public static function init() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared across all Reinvent WP plugins on purpose.
		$GLOBALS['reinventwp_hub'][ self::HUB_VERSION ] = __CLASS__;
		add_action( 'admin_menu', array( __CLASS__, 'maybe_register' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'icon_style' ) );
	}

	/**
	 * Only the newest copy registers the menu.
	 *
	 * @return void
	 */
	public static function maybe_register() {
		global $submenu;
		$versions = array_keys( (array) $GLOBALS['reinventwp_hub'] );
		usort( $versions, 'version_compare' );
		if ( end( $versions ) !== self::HUB_VERSION || isset( $submenu[ self::SLUG ] ) ) {
			return;
		}
		$cap = 'manage_options';
		add_menu_page(
			__( 'Reinvent WP', 'reinvent-watermark' ),
			__( 'Reinvent WP', 'reinvent-watermark' ),
			$cap,
			self::SLUG,
			array( __CLASS__, 'render' ),
			self::icon(),
			81
		);
		add_submenu_page( self::SLUG, __( 'Reinvent WP Apps', 'reinvent-watermark' ), __( 'Dashboard', 'reinvent-watermark' ), $cap, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Add a plugin's page to the Reinvent WP menu. Call it from an admin_menu callback
	 * (default priority), after the menu exists.
	 *
	 * Pass a full admin URL path (e.g. "upload.php?page=x") to link to a page that
	 * lives elsewhere, so the plugin keeps one real page and appears in both menus.
	 *
	 * @param string $title Menu label.
	 * @param string $target Page path relative to wp-admin.
	 * @param string $cap Capability.
	 * @return void
	 */
	public static function add_app( $title, $target, $cap = 'manage_options' ) {
		add_submenu_page( self::SLUG, $title, $title, $cap, $target );
	}

	/**
	 * Every Reinvent WP app. Each copy can know a different list, so keep it in sync.
	 * Apps with 'released' => false only get a card on sites where they're already installed.
	 *
	 * @return array
	 */
	public static function catalog() {
		$apps = array(
			array(
				'name'        => 'Text to Speech',
				'description' => __( 'Read posts aloud with natural voices and highlight words as they are spoken.', 'reinvent-watermark' ),
				'file'        => 'natural-text-to-speech/natural-text-to-speech.php',
				'slug'        => 'natural-text-to-speech',
				'page'        => 'admin.php?page=natuteto-settings',
				'released'    => true,
				'category'    => __( 'Content', 'reinvent-watermark' ),
			),
			array(
				'name'        => 'Media Cleanup',
				'description' => __( 'Find unused images and files and remove them safely, with a safety net.', 'reinvent-watermark' ),
				'file'        => 'reinvent-media-cleanup/reinvent-media-cleanup.php',
				'slug'        => 'reinvent-media-cleanup',
				'page'        => 'upload.php?page=rwpmc-media-cleanup',
				'released'    => true,
				'category'    => __( 'Media', 'reinvent-watermark' ),
			),
			array(
				'name'        => 'Retina Images',
				'description' => __( 'Sharp retina images, fix blurry or missing image sizes and free up space.', 'reinvent-watermark' ),
				'file'        => 'reinvent-retina-images/reinvent-retina-images.php',
				'slug'        => 'reinvent-retina-images',
				'page'        => 'upload.php?page=rwprt-thumbnails',
				// Set to true once it's live on WordPress.org (the Install button needs it).
				'released'    => false,
				'category'    => __( 'Media', 'reinvent-watermark' ),
			),
			array(
				'name'        => 'Rename & Replace Media',
				'description' => __( 'Give images SEO-friendly names and swap files without breaking links, with undo.', 'reinvent-watermark' ),
				'file'        => 'reinvent-rename-replace-media/reinvent-rename-replace-media.php',
				'slug'        => 'reinvent-rename-replace-media',
				'page'        => 'upload.php?page=rwprm-rename',
				// Set to true once it's live on WordPress.org (the Install button needs it).
				'released'    => false,
				'category'    => __( 'Media', 'reinvent-watermark' ),
			),
			array(
				'name'        => 'Database Cleaner',
				'description' => __( 'Clean up and speed up your database, see which plugin left what behind, and undo anything.', 'reinvent-watermark' ),
				'file'        => 'reinvent-database-cleaner/reinvent-database-cleaner.php',
				'slug'        => 'reinvent-database-cleaner',
				'page'        => 'tools.php?page=rwpdc-cleaner',
				// Set to true once it's live on WordPress.org (the Install button needs it).
				'released'    => false,
				'category'    => __( 'Tools', 'reinvent-watermark' ),
			),
			array(
				'name'        => 'Lightbox',
				'description' => __( 'Open images and galleries in a fast lightbox with photo details, slideshow, zoom and shareable links.', 'reinvent-watermark' ),
				'file'        => 'reinvent-lightbox/reinvent-lightbox.php',
				'slug'        => 'reinvent-lightbox',
				'page'        => 'admin.php?page=rwplb-settings',
				// Set to true once it's live on WordPress.org (the Install button needs it).
				'released'    => false,
				'category'    => __( 'Media', 'reinvent-watermark' ),
			),
			array(
				'name'        => 'Watermark',
				'description' => __( 'Add a text or logo watermark on upload or in bulk, and remove it any time: the original is kept.', 'reinvent-watermark' ),
				'file'        => 'reinvent-watermark/reinvent-watermark.php',
				'slug'        => 'reinvent-watermark',
				'page'        => 'upload.php?page=rwpwm-watermark',
				// Set to true once it's live on WordPress.org (the Install button needs it).
				'released'    => false,
				'category'    => __( 'Media', 'reinvent-watermark' ),
			),
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared across all Reinvent WP plugins on purpose.
		return (array) apply_filters( 'reinventwp_hub_apps', $apps );
	}

	/**
	 * Dashboard: one card per app with its status.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$apps      = array_values(
			array_filter(
				self::catalog(),
				function ( $app ) use ( $installed ) {
					return ! empty( $app['released'] ) || isset( $installed[ $app['file'] ] );
				}
			)
		);
		$active    = 0;
		foreach ( $apps as $app ) {
			$active += is_plugin_active( $app['file'] ) ? 1 : 0;
		}
		?>
		<div class="wrap rwp-hub">
			<div class="rwp-hub-head">
				<div>
					<h1><?php esc_html_e( 'Reinvent WP Apps', 'reinvent-watermark' ); ?></h1>
					<p>
						<?php
						/* translators: 1: number of active apps, 2: total apps */
						echo esc_html( sprintf( __( '%1$d of %2$d apps active on this site.', 'reinvent-watermark' ), $active, count( $apps ) ) );
						?>
					</p>
				</div>
			</div>
			<div class="rwp-hub-grid">
				<?php
				foreach ( $apps as $app ) :
					$is_installed = isset( $installed[ $app['file'] ] );
					$is_active    = $is_installed && is_plugin_active( $app['file'] );
					?>
					<div class="rwp-hub-card">
						<h2><?php echo esc_html( $app['name'] ); ?></h2>
						<p><?php echo esc_html( $app['description'] ); ?></p>
						<div class="rwp-hub-meta">
							<span class="rwp-hub-tag"><?php echo esc_html( $app['category'] ); ?></span>
							<?php if ( $is_active ) : ?>
								<span class="rwp-hub-status is-active"><?php esc_html_e( 'Active', 'reinvent-watermark' ); ?></span>
							<?php elseif ( $is_installed ) : ?>
								<span class="rwp-hub-status is-inactive"><?php esc_html_e( 'Inactive', 'reinvent-watermark' ); ?></span>
							<?php else : ?>
								<span class="rwp-hub-status is-missing"><?php esc_html_e( 'Not installed', 'reinvent-watermark' ); ?></span>
							<?php endif; ?>
						</div>
						<div>
							<?php if ( $is_active ) : ?>
								<a class="button button-primary" href="<?php echo esc_url( admin_url( $app['page'] ) ); ?>"><?php esc_html_e( 'Open', 'reinvent-watermark' ); ?></a>
							<?php elseif ( $is_installed && current_user_can( 'activate_plugins' ) ) : ?>
								<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $app['file'] ) ), 'activate-plugin_' . $app['file'] ) ); ?>"><?php esc_html_e( 'Activate', 'reinvent-watermark' ); ?></a>
							<?php elseif ( ! $is_installed && current_user_can( 'install_plugins' ) ) : ?>
								<a class="button" href="<?php echo esc_url( admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $app['slug'] ) ) ); ?>"><?php esc_html_e( 'Install', 'reinvent-watermark' ); ?></a>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Menu icon: the Reinvent WP "R" in a light tint of the brand blue (#004984 is too dark
	 * on the admin sidebar). A file URL, not a data URI, so WordPress keeps the color.
	 *
	 * @return string
	 */
	private static function icon() {
		return add_query_arg( 'ver', self::HUB_VERSION, plugins_url( 'reinventwp-hub-icon.svg', __FILE__ ) );
	}

	/**
	 * Dashboard styles (hub page only), and the menu icon: WordPress dims image menu
	 * icons, so show ours at full color, and white on the highlighted (current) item.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function icon_style( $hook = '' ) {
		if ( 'toplevel_page_' . self::SLUG === $hook && ! wp_style_is( 'reinventwp-hub', 'registered' ) ) {
			wp_register_style( 'reinventwp-hub', false, array(), self::HUB_VERSION );
			wp_enqueue_style( 'reinventwp-hub' );
			wp_add_inline_style( 'reinventwp-hub', '.rwp-hub-head{display:flex;align-items:center;gap:14px;margin:16px 0 20px;padding:20px 24px;border-radius:10px;color:#0b2a3d;background:linear-gradient(120deg,#e3f4f1 0%,#e6eefb 55%,#f3ecfb 100%);border:1px solid rgba(11,42,61,.08)}.rwp-hub-head h1{margin:0;padding:0;font-size:24px;font-weight:700}.rwp-hub-head p{margin:4px 0 0;opacity:.8}.rwp-hub-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px}.rwp-hub-card{display:flex;flex-direction:column;gap:8px;padding:18px;background:#fff;border:1px solid #dcdcde;border-radius:8px}.rwp-hub-card h2{margin:0;font-size:16px}.rwp-hub-card p{margin:0;color:#50575e;flex:1}.rwp-hub-meta{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:6px}.rwp-hub-tag{font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#646970}.rwp-hub-status{font-size:12px;font-weight:600}.rwp-hub-status.is-active{color:#008a20}.rwp-hub-status.is-inactive{color:#996800}.rwp-hub-status.is-missing{color:#646970}' );
		}
		$item = '#toplevel_page_' . self::SLUG;
		wp_add_inline_style(
			'admin-menu',
			$item . ' .wp-menu-image img{width:20px;height:20px;padding:7px 0 0;opacity:1}'
			. $item . '.wp-has-current-submenu .wp-menu-image img{filter:brightness(0) invert(1)}'
		);
	}
}

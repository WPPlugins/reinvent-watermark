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
 * Generated from plugins/dashboard/php/class-hub.php by scripts/install-into.sh;
 * edit it there, not here. From 2.0.0 the dashboard is a React + MUI page
 * (public/hub/reinventwp-apps.js) and the app list comes from Reinvent WP
 * Services, cached for a day, with the list below as the fallback. The
 * assistant (public/hub/bot.js) runs on the dashboard and on the own pages of
 * the plugins that ship this class.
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
	const HUB_VERSION = '2.7.0';

	/**
	 * Top-level menu slug shared by all Reinvent WP plugins.
	 */
	const SLUG = 'reinventwp-apps';

	/**
	 * Reinvent WP Services plugin endpoints (the app list and the assistant).
	 */
	const SERVICES_URL = 'https://services.reinventwp.com/api/reinvent/plugins';

	/**
	 * The app list last downloaded with the Refresh button (shared by every copy of this version).
	 */
	const CATALOG_TRANSIENT = 'reinventwp_hub_catalog_v3';

	/**
	 * Product pages on the catalog are paths on this site.
	 */
	const SITE_URL = 'https://reinventwp.com';

	/**
	 * Nonce action of the Refresh button.
	 */
	const REFRESH_ACTION = 'reinventwp_apps_refresh';

	/**
	 * The admin-post action of the Deactivate button (hub 2.3.0+): deactivates an app and comes back here.
	 */
	const DEACTIVATE_ACTION = 'reinventwp_apps_deactivate';

	/**
	 * The admin-post action of the Activate button (hub 2.5.0+): activates an app and comes back here, without the app's
	 * own "open it after activation" redirect (that one stays for the Plugins screen).
	 */
	const ACTIVATE_ACTION = 'reinventwp_apps_activate';

	/**
	 * Whether this copy registered the menu (and so owns the dashboard).
	 *
	 * @var bool
	 */
	private static $owner = false;

	/**
	 * Register this copy as a candidate.
	 *
	 * @return void
	 */
	public static function init() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared across all Reinvent WP plugins on purpose.
		$GLOBALS['reinventwp_hub'][ self::HUB_VERSION ] = __CLASS__;
		// This plugin's own page shows the assistant too (only plugins that ship this class).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared across all Reinvent WP plugins on purpose.
		$GLOBALS['reinventwp_bot_plugins']['reinvent-watermark'] = true;
		add_action( 'admin_menu', array( __CLASS__, 'maybe_register' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// Every copy registers it (admin-post.php doesn't build the menu, so the owner isn't known there); the first one
		// to run handles the request and exits.
		add_action( 'admin_post_' . self::DEACTIVATE_ACTION, array( __CLASS__, 'deactivate' ) );
		add_action( 'admin_post_' . self::ACTIVATE_ACTION, array( __CLASS__, 'activate' ) );
	}

	/**
	 * The app an Activate or Deactivate request is for, after its nonce and the user's right are checked. The page sends
	 * these in the background (`format=json`) and gets a JSON error back; a plain link gets the WordPress error page.
	 *
	 * @param string $action     ACTIVATE_ACTION or DEACTIVATE_ACTION.
	 * @param string $capability activate_plugin or deactivate_plugin.
	 * @return array{slug:string,file:string,json:bool}
	 */
	private static function app_request( $action, $capability ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked right below, per app.
		$slug = isset( $_GET['app'] ) ? sanitize_key( wp_unslash( $_GET['app'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the answer's format.
		$json = isset( $_GET['format'] ) && 'json' === $_GET['format'];
		if ( $json && ! check_ajax_referer( $action . '_' . $slug, '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page is out of date. Reload it and try again.', 'reinvent-watermark' ) ), 403 );
		}
		if ( ! $json ) {
			check_admin_referer( $action . '_' . $slug );
		}
		$file = '';
		foreach ( self::catalog() as $app ) {
			if ( $app['slug'] === $slug ) {
				$file = $app['file'];
			}
		}
		if ( '' === $file || ! current_user_can( $capability, $file ) ) {
			self::fail( $json, __( 'Sorry, you are not allowed to change this plugin.', 'reinvent-watermark' ), 403 );
		}
		return array(
			'slug' => $slug,
			'file' => $file,
			'json' => $json,
		);
	}

	/**
	 * Stops with an error: JSON for the page, the WordPress error page for a plain link.
	 *
	 * @param bool   $json    Answer with JSON.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return void
	 */
	private static function fail( $json, $message, $status = 500 ) {
		if ( $json ) {
			wp_send_json_error( array( 'message' => $message ), $status );
		}
		wp_die(
			esc_html( $message ),
			'',
			array(
				'response'  => (int) $status,
				'back_link' => true,
			)
		);
	}

	/**
	 * The page's card for one app, as it is now.
	 *
	 * @param string $slug App slug.
	 * @return array|null
	 */
	private static function card( $slug ) {
		foreach ( self::apps_for_page() as $card ) {
			if ( $card['slug'] === $slug ) {
				return $card;
			}
		}
		return null;
	}

	/**
	 * The "open the plugin after activation" flags in the options table: every Reinvent WP plugin's
	 * `<prefix>_do_activation_redirect` and Freemius' `fs_<type>_<slug>_activated` transient.
	 *
	 * @return string[] Option names.
	 */
	private static function activation_flags() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off lookup of option names around one activation.
		return (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				'%' . $wpdb->esc_like( '_do_activation_redirect' ),
				$wpdb->esc_like( '_transient_fs_' ) . '%' . $wpdb->esc_like( '_activated' )
			)
		);
	}

	/**
	 * The Activate button: activates one app of the catalog. The page calls it in the background (`format=json`) and
	 * gets the app's new card back, so the card shows Open and Deactivate without a reload; the flags the activation
	 * set to open the plugin on the next page load are removed. Without JavaScript it comes back to the dashboard with
	 * `activate-multi`, WordPress' bulk-activation flag, which every Reinvent WP plugin and Freemius read as "don't
	 * open the plugin". The Plugins screen keeps the plugins' own redirect.
	 *
	 * @return void
	 */
	public static function activate() {
		$request = self::app_request( self::ACTIVATE_ACTION, 'activate_plugin' );
		$before  = $request['json'] ? self::activation_flags() : array();
		$result  = activate_plugin( $request['file'] );
		// Output during activation (a notice, a stray space) doesn't stop it; WordPress still activates the plugin.
		if ( is_wp_error( $result ) && 'unexpected_output' !== $result->get_error_code() ) {
			self::fail( $request['json'], $result->get_error_message() );
		}
		if ( ! $request['json'] ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&activate-multi=true' ) );
			exit;
		}
		foreach ( array_diff( self::activation_flags(), $before ) as $flag ) {
			if ( 0 === strpos( $flag, '_transient_' ) ) {
				delete_transient( substr( $flag, strlen( '_transient_' ) ) );
			} else {
				delete_option( $flag );
			}
		}
		wp_send_json_success( array( 'app' => self::card( $request['slug'] ) ) );
	}

	/**
	 * The Deactivate button: deactivates one app of the catalog. In the background (`format=json`) the page gets the
	 * app's new card back, or `reload` with the Plugins screen when no Reinvent WP app is left active (the dashboard
	 * goes with the last one). A plain link goes back to the dashboard, or to the Plugins screen in that case.
	 *
	 * @return void
	 */
	public static function deactivate() {
		$request = self::app_request( self::DEACTIVATE_ACTION, 'deactivate_plugin' );
		if ( is_plugin_active( $request['file'] ) ) {
			deactivate_plugins( $request['file'] );
		}

		$still_active = false;
		foreach ( self::catalog() as $app ) {
			if ( $app['file'] !== $request['file'] && is_plugin_active( $app['file'] ) ) {
				$still_active = true;
			}
		}
		$back = $still_active ? admin_url( 'admin.php?page=' . self::SLUG ) : admin_url( 'plugins.php?deactivate=true' );
		if ( $request['json'] ) {
			wp_send_json_success( $still_active ? array( 'app' => self::card( $request['slug'] ) ) : array( 'reload' => $back ) );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * The site's Suite Pass for the badge next to the title: when it ends and how many sites it covers. Read from
	 * `reinventwp_suite_pass`, which Text to Speech and AI Agent save when the key is activated; the key and the signing
	 * secret in it never leave PHP. Null when the site has no Suite Pass.
	 *
	 * @return array|null { expires_at: ISO date or null (no end date), expired: bool, sites: int|null }
	 */
	private static function suite_pass() {
		$saved   = get_option( 'reinventwp_suite_pass' );
		$license = is_array( $saved ) && ! empty( $saved['success'] ) && isset( $saved['license'] ) && is_array( $saved['license'] ) ? $saved['license'] : null;
		if ( ! $license || 'suite' !== ( $license['source'] ?? '' ) ) {
			return null;
		}
		$ends = empty( $license['expires_at'] ) ? false : strtotime( (string) $license['expires_at'] );
		return array(
			'expires_at' => $ends ? gmdate( 'c', $ends ) : null,
			'expired'    => $ends && $ends < time(),
			'sites'      => isset( $license['quota'] ) && is_numeric( $license['quota'] ) ? (int) $license['quota'] : null,
		);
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
		self::$owner = true;
		$cap         = 'manage_options';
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
	 * Every Reinvent WP app: the list an admin last downloaded with the Refresh button, otherwise the built-in one.
	 * Reading it never contacts Reinvent WP Services (see download_catalog()). Apps with 'released' => false only get a
	 * card on sites where they're already installed, or a "Coming soon" card when the catalog says so.
	 *
	 * @return array
	 */
	public static function catalog() {
		$apps = self::saved_catalog();
		if ( empty( $apps ) ) {
			$apps = self::bundled_catalog();
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared across all Reinvent WP plugins on purpose.
		return (array) apply_filters( 'reinventwp_hub_apps', $apps );
	}

	/**
	 * Built-in list, shown until an admin downloads the current one with the Refresh button (and when that download
	 * fails). Same order and pages as the default catalog in reinventwp-services (src/reinvent/utils/pluginCatalog.ts).
	 *
	 * @return array
	 */
	private static function bundled_catalog() {
		$app  = function ( $slug, $name, $description, $category, $page = '', $released = false, $href = '', $categories = array() ) {
			return array(
				'name'        => $name,
				'description' => $description,
				'file'        => $slug . '/' . $slug . '.php',
				'slug'        => $slug,
				'page'        => $page,
				'released'    => $released,
				'coming_soon' => ! $released,
				'category'    => $category,
				'categories'  => $categories,
				'href'        => $href,
			);
		};
		$apps = array(
			$app( 'natural-text-to-speech', 'Text to Speech', __( 'Read posts aloud with natural voices and highlight words as they are spoken.', 'reinvent-watermark' ), __( 'Content', 'reinvent-watermark' ), 'admin.php?page=natuteto-settings', true, self::SITE_URL . '/text-to-speech' ),
			$app( 'reinvent-media-cleanup', 'Media Cleanup', __( 'Find unused images and files and remove them safely, with a safety net.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'upload.php?page=rwpmc-media-cleanup', true, self::SITE_URL . '/media-cleanup', array( 'Popular', 'Must have', 'Performance' ) ),
			$app( 'reinvent-retina-images', 'Retina Images', __( 'Sharp retina images, fix blurry or missing image sizes and free up space.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'upload.php?page=rwprt-thumbnails', true, self::SITE_URL . '/retina-images' ),
			$app( 'reinvent-rename-replace-media', 'Rename & Replace Media', __( 'Give images SEO-friendly names and swap files without breaking links, with undo.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'upload.php?page=rwprm-rename', true, self::SITE_URL . '/rename-replace-media' ),
			$app( 'reinvent-database-cleaner', 'Database Cleaner', __( 'Clean up and speed up your database, see which plugin left what behind, and undo anything.', 'reinvent-watermark' ), __( 'Performance', 'reinvent-watermark' ), 'tools.php?page=rwpdc-cleaner', true, self::SITE_URL . '/database-cleaner', array( 'Must have' ) ),
			$app( 'reinvent-auto-featured-image', 'Auto Featured Image', __( 'Give every post a featured image from its first image or a fallback, and undo it in one click.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'upload.php?page=rwpaf-auto-featured-image', true, self::SITE_URL . '/auto-featured-image' ),
			$app( 'reinvent-lightbox', 'Lightbox', __( 'Open images and galleries in a fast lightbox with photo details, slideshow, zoom and shareable links.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'admin.php?page=rwplb-settings', false, self::SITE_URL . '/lightbox' ),
			$app( 'reinvent-watermark', 'Watermark', __( 'Add a text or logo watermark to your images on upload or in bulk, and remove it any time.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'upload.php?page=rwpwm-watermark', true, self::SITE_URL . '/watermark' ),
			$app( 'ai-agent', 'AI Agent', __( 'Bring life to your WordPress: an assistant that does admin tasks for you and answers your visitors.', 'reinvent-watermark' ), __( 'AI', 'reinvent-watermark' ), 'admin.php?page=rwpai-settings', true, self::SITE_URL . '/ai-agent' ),
		);
		// Apps not on WordPress.org yet: listed so the assistant knows their pages, but only shown on sites where they
		// are installed (no "Coming soon" card: they can already be downloaded from their pages).
		$unlisted = array(
			$app( 'reinvent-image-zoom', 'Image Zoom', __( 'Hover zoom for every image, gallery and WooCommerce product photo, with a round lens and touch zoom on phones.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'admin.php?page=rwpiz-settings', false, self::SITE_URL . '/image-zoom' ),
			$app( 'reinvent-image-hotspot', 'Image Hotspot', __( 'A block that adds points with tooltips to any image: click to add, drag to move.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), '', false, self::SITE_URL . '/image-hotspot' ),
			$app( 'reinvent-alt-text', 'Alt Text', __( 'Give every image alt text from its file name, only where it is missing, and undo it in one click.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'upload.php?page=rwpat-alt-text', false, self::SITE_URL . '/alt-text' ),
			$app( 'reinvent-image-comparison', 'Image Comparison', __( 'A before/after block: visitors drag, click or swipe to compare two images.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'admin.php?page=rwpic-image-comparison', false, self::SITE_URL . '/image-comparison' ),
			$app( 'reinvent-audio-player', 'Audio Player', __( 'A better player for every Audio block: playback speed, skip buttons, resume and a sticky mini player.', 'reinvent-watermark' ), __( 'Content', 'reinvent-watermark' ), 'admin.php?page=rwpap-settings', false ),
			$app( 'reinvent-image-links', 'Image Links', __( 'Link each gallery image to any page or URL: product pages, case studies, or partner sites.', 'reinvent-watermark' ), __( 'Media', 'reinvent-watermark' ), 'admin.php?page=rwpgl-image-links', false, self::SITE_URL . '/image-links' ),
			$app( 'reinvent-rss-featured-image', 'RSS Featured Image', __( 'Add featured images to your RSS feed, so newsletters and feed readers show a picture with every post.', 'reinvent-watermark' ), __( 'Content', 'reinvent-watermark' ), 'admin.php?page=rwprf-rss-featured-image', false, self::SITE_URL . '/rss-featured-image' ),
		);
		foreach ( $unlisted as $item ) {
			$item['coming_soon'] = false;
			$apps[]              = $item;
		}
		return $apps;
	}

	/**
	 * A Reinvent WP Services plugin endpoint. Local sites use a local Reinvent WP Services
	 * instance, like the Text to Speech plugin does.
	 *
	 * @param string $path Endpoint after /plugins, like "/catalog".
	 * @return string
	 */
	private static function services_url( $path ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$base = in_array( strtolower( (string) $host ), array( 'localhost', '127.0.0.1', '::1' ), true )
			? 'http://localhost:3005/api/reinvent/plugins'
			: self::SERVICES_URL;
		return $base . $path;
	}

	/**
	 * Where to read the app list.
	 *
	 * @return string
	 */
	private static function catalog_url() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared across all Reinvent WP plugins on purpose.
		return (string) apply_filters( 'reinventwp_hub_catalog_url', self::services_url( '/catalog' ) );
	}

	/**
	 * Where the Apps page assistant sends questions (from the browser, only when the user asks).
	 *
	 * @return string
	 */
	private static function assistant_url() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared across all Reinvent WP plugins on purpose.
		return (string) apply_filters( 'reinventwp_hub_assistant_url', self::services_url( '/assistant' ) );
	}

	/**
	 * Where the assistant's feedback form sends to (Reinvent WP Services /feedback).
	 *
	 * @return string
	 */
	private static function feedback_url() {
		return (string) preg_replace( '#/plugins$#', '/feedback', self::services_url( '' ) );
	}

	/**
	 * The app list an admin last downloaded with the Refresh button, kept for 30 days.
	 *
	 * @return array Cleaned apps, or an empty array when there is none.
	 */
	private static function saved_catalog() {
		$saved = get_transient( self::CATALOG_TRANSIENT );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Downloads the app list from Reinvent WP Services. Only the Dashboard's Refresh button calls this (an admin's
	 * click, nonce-checked): nothing in the hub contacts Reinvent WP Services on its own (WordPress.org guidelines 7
	 * and 9). Nothing about the site is sent: it's a plain GET of a public list, with our own user agent instead of
	 * WordPress's (which contains the site URL). A failed download keeps the list the site already has.
	 *
	 * @return bool Whether a new list was saved.
	 */
	private static function download_catalog() {
		$apps     = array();
		$response = wp_remote_get(
			self::catalog_url(),
			array(
				'timeout'    => 5,
				'user-agent' => 'ReinventWP-Apps/' . self::HUB_VERSION,
			)
		);
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && isset( $body['data']['plugins'] ) && is_array( $body['data']['plugins'] ) ) {
				$apps = self::clean_remote( $body['data']['plugins'] );
			}
		}
		if ( empty( $apps ) ) {
			return false;
		}
		set_transient( self::CATALOG_TRANSIENT, $apps, MONTH_IN_SECONDS );
		return true;
	}

	/**
	 * Keep only well-formed, visible apps from the remote list, in its order.
	 *
	 * @param array $items Raw "plugins" array from the API.
	 * @return array
	 */
	private static function clean_remote( $items ) {
		$apps = array();
		foreach ( array_slice( $items, 0, 100 ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$slug    = isset( $item['slug'] ) ? (string) $item['slug'] : '';
			$file    = isset( $item['plugin_file'] ) ? (string) $item['plugin_file'] : '';
			$page    = isset( $item['admin_page'] ) ? (string) $item['admin_page'] : '';
			$status  = isset( $item['status'] ) ? (string) $item['status'] : '';
			$title   = isset( $item['title'] ) ? sanitize_text_field( (string) $item['title'] ) : '';
			$short   = isset( $item['short_title'] ) ? sanitize_text_field( (string) $item['short_title'] ) : '';
			$version = isset( $item['version'] ) && is_string( $item['version'] ) ? $item['version'] : '';
			if (
				! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug )
				|| ! preg_match( '/^[a-z0-9-]+\/[a-z0-9._-]+\.php$/i', $file )
				|| ( '' !== $page && ! preg_match( '/^[a-z0-9-]+\.php(\?[a-z0-9=&_-]*)?$/i', $page ) )
				|| ! in_array( $status, array( 'available', 'coming-soon' ), true )
				|| '' === $title
			) {
				continue;
			}
			$apps[] = array(
				'name'        => '' !== $short ? $short : preg_replace( '/^Reinvent (WP )?/', '', $title ),
				'description' => isset( $item['description'] ) ? sanitize_text_field( (string) $item['description'] ) : '',
				'file'        => $file,
				'slug'        => $slug,
				'page'        => $page,
				'released'    => isset( $item['released'] ) && true === $item['released'],
				'coming_soon' => 'coming-soon' === $status,
				// The zip's version on reinventwp.com, for apps not on WordPress.org yet ('' = no zip).
				'version'     => preg_match( '/^\d+(\.\d+){1,3}$/', $version ) ? $version : '',
				'category'    => isset( $item['category'] ) ? sanitize_text_field( (string) $item['category'] ) : '',
				'categories'  => self::clean_categories( isset( $item['extra_categories'] ) ? $item['extra_categories'] : array() ),
				'href'        => self::product_url( isset( $item['href'] ) ? (string) $item['href'] : '' ),
			);
		}
		return $apps;
	}

	/**
	 * The catalog's extra categories of an app (like "Must have"), as plain names.
	 *
	 * @param mixed $names Raw "extra_categories" value from the API.
	 * @return string[]
	 */
	private static function clean_categories( $names ) {
		if ( ! is_array( $names ) ) {
			return array();
		}
		$clean = array();
		foreach ( array_slice( $names, 0, 10 ) as $name ) {
			$name = is_string( $name ) ? sanitize_text_field( $name ) : '';
			if ( '' !== $name ) {
				$clean[] = $name;
			}
		}
		return $clean;
	}

	/**
	 * Absolute product page URL: "/path" is on reinventwp.com, full URLs must be http(s).
	 *
	 * @param string $href Link from the catalog.
	 * @return string
	 */
	private static function product_url( $href ) {
		if ( '' === $href ) {
			return '';
		}
		if ( '/' === $href[0] && ( ! isset( $href[1] ) || '/' !== $href[1] ) ) {
			$href = self::SITE_URL . $href;
		}
		return (string) esc_url_raw( $href, array( 'http', 'https' ) );
	}

	/**
	 * The Activate button's link (see activate()). Built with add_query_arg, not wp_nonce_url: that one
	 * returns an HTML-escaped URL ("&amp;"), which breaks once React puts it in an href.
	 *
	 * @param string $slug App slug.
	 * @return string
	 */
	private static function activate_url( $slug ) {
		return add_query_arg(
			array(
				'action'   => self::ACTIVATE_ACTION,
				'app'      => $slug,
				'_wpnonce' => wp_create_nonce( self::ACTIVATE_ACTION . '_' . $slug ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The Deactivate button's link (see deactivate()).
	 *
	 * @param string $slug App slug.
	 * @return string
	 */
	private static function deactivate_url( $slug ) {
		return add_query_arg(
			array(
				'action'   => self::DEACTIVATE_ACTION,
				'app'      => $slug,
				'_wpnonce' => wp_create_nonce( self::DEACTIVATE_ACTION . '_' . $slug ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Cards for the React page: the visible apps with their state and links.
	 *
	 * @return array
	 */
	private static function apps_for_page() {
		$installed    = get_plugins();
		$can_activate = current_user_can( 'activate_plugins' );
		$can_install  = current_user_can( 'install_plugins' );
		$cards        = array();
		foreach ( self::catalog() as $app ) {
			$is_installed = isset( $installed[ $app['file'] ] );
			// Not on WordPress.org yet: a "Get it" link to the plugin's own page on reinventwp.com when there
			// is a zip (the page offers the zip; the hub never links to, downloads or installs it), else
			// "Coming soon", or nothing.
			$unreleased   = empty( $app['released'] ) && ! $is_installed;
			$downloadable = $unreleased && ! empty( $app['version'] );
			$coming_soon  = $unreleased && ! $downloadable;
			if ( $coming_soon && empty( $app['coming_soon'] ) ) {
				continue;
			}
			$is_active = $is_installed && is_plugin_active( $app['file'] );
			$cards[]   = array(
				'slug'           => $app['slug'],
				'name'           => $app['name'],
				'description'    => $app['description'],
				'category'       => $app['category'],
				'categories'     => isset( $app['categories'] ) && is_array( $app['categories'] ) ? array_values( $app['categories'] ) : array(),
				'state'          => $is_active ? 'active' : ( $is_installed ? 'inactive' : 'missing' ),
				'version'        => $is_installed ? (string) $installed[ $app['file'] ]['Version'] : '',
				'open_url'       => $is_active && ! empty( $app['page'] ) ? admin_url( $app['page'] ) : '',
				'activate_url'   => $is_installed && ! $is_active && $can_activate ? self::activate_url( $app['slug'] ) : '',
				'deactivate_url' => $is_active && current_user_can( 'deactivate_plugin', $app['file'] ) ? self::deactivate_url( $app['slug'] ) : '',
				'coming_soon'    => $coming_soon,
				'install_url'    => ! $is_installed && $can_install && ! $unreleased ? admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $app['slug'] ) ) : '',
				'download_url'   => $downloadable && $can_install ? self::product_url( ! empty( $app['href'] ) ? (string) $app['href'] : '/plugins' ) : '',
				'learn_url'      => isset( $app['href'] ) ? (string) $app['href'] : '',
			);
		}
		return $cards;
	}

	/**
	 * Dashboard: the React page mounts here.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div id="reinventwp-apps-root"></div>
		<noscript><p><?php esc_html_e( 'The Reinvent WP Apps page needs JavaScript.', 'reinvent-watermark' ); ?></p></noscript>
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
	 * Where the assistant runs: "apps" on the dashboard, the plugin's slug on the own page of
	 * a plugin that ships this class, else "" (not shown).
	 *
	 * @param string $hook Current admin page hook.
	 * @return string
	 */
	private static function bot_page( $hook ) {
		if ( 'toplevel_page_' . self::SLUG === $hook ) {
			return 'apps';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which admin page is open.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( '' !== $page ) {
			$plugins = isset( $GLOBALS['reinventwp_bot_plugins'] ) ? (array) $GLOBALS['reinventwp_bot_plugins'] : array();
			foreach ( self::catalog() as $app ) {
				if ( empty( $plugins[ $app['slug'] ] ) || empty( $app['page'] ) ) {
					continue;
				}
				parse_str( (string) wp_parse_url( $app['page'], PHP_URL_QUERY ), $args );
				if ( isset( $args['page'] ) && $args['page'] === $page ) {
					return $app['slug'];
				}
			}
		}
		/**
		 * Any other wp-admin page: '' keeps the assistant away. AI Agent returns its slug here to show
		 * the assistant on every wp-admin page (its "where it shows" setting, on by default).
		 *
		 * @param string $page The page id the assistant gets ('' = don't show it here).
		 * @param string $hook The admin page hook.
		 */
		$other = apply_filters( 'reinventwp_bot_everywhere', '', $hook );
		return is_string( $other ) ? sanitize_key( $other ) : '';
	}

	/**
	 * A bundled file's URL version: HUB_VERSION plus its build time, since the file changes
	 * with every plugin release while HUB_VERSION may not.
	 *
	 * @param string $name File name in public/hub.
	 * @return string
	 */
	private static function asset_version( $name ) {
		$file = dirname( __DIR__ ) . '/public/hub/' . $name;
		return self::HUB_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
	}

	/**
	 * The menu icon on every admin page (WordPress dims image menu icons, so show ours
	 * at full color, and white on the highlighted item), and, when this copy owns the
	 * menu, the React dashboard and the assistant.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue( $hook = '' ) {
		$item = '#toplevel_page_' . self::SLUG;
		wp_add_inline_style(
			'admin-menu',
			$item . ' .wp-menu-image img{width:20px;height:20px;padding:7px 0 0;opacity:1}'
			. $item . '.wp-has-current-submenu .wp-menu-image img{filter:brightness(0) invert(1)}'
		);
		if ( ! self::$owner || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bot_page = self::bot_page( $hook );
		if ( '' !== $bot_page ) {
			// React 19 + MUI, standalone: the same assistant as on reinventwp.com.
			wp_enqueue_script( 'reinventwp-bot', plugin_dir_url( __DIR__ ) . 'public/hub/bot.js', array(), self::asset_version( 'bot.js' ), true );
			$bot = array(
				'surface'  => 'wp-admin',
				'page'     => $bot_page,
				'url'      => esc_url_raw( self::assistant_url() ),
				'apps'     => self::apps_for_page(),
				'shift'    => '#wpcontent',
				// A paid licence in any Reinvent WP plugin: the assistant's usage popup then never offers the Suite Pass.
				'paid'     => (bool) apply_filters( 'reinventwp_hub_has_paid_license', false ),
				// The feedback form prefills the admin's email; nothing is sent unless they press Send.
				'feedback' => array(
					'url'    => esc_url_raw( self::feedback_url() ),
					'email'  => (string) wp_get_current_user()->user_email,
					'origin' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				),
			);
			wp_add_inline_script( 'reinventwp-bot', 'window.reinventwpBot = ' . wp_json_encode( $bot ) . ';', 'before' );
		}
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		// Refresh button: the only place the hub downloads the current app list.
		if ( isset( $_GET['refresh'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::REFRESH_ACTION ) ) {
			self::download_catalog();
		}
		// React 19 + MUI, bundled (same stack as the plugins' own admin screens).
		wp_enqueue_script( 'reinventwp-apps', plugin_dir_url( __DIR__ ) . 'public/hub/reinventwp-apps.js', array(), self::asset_version( 'reinventwp-apps.js' ), true );
		$data = array(
			'apps'        => self::apps_for_page(),
			'refresh_url' => add_query_arg(
				array(
					'refresh'  => 1,
					'_wpnonce' => wp_create_nonce( self::REFRESH_ACTION ),
				),
				admin_url( 'admin.php?page=' . self::SLUG )
			),
			'page_url'    => admin_url( 'admin.php?page=' . self::SLUG ),
			// The Suite Pass offer is for sites without a paid licence only: a plugin with PRO
			// returns true here (Text to Speech: its Freemius licence), and the offer stays hidden.
			'show_suite'  => ! apply_filters( 'reinventwp_hub_has_paid_license', false ),
			'suite_pass'  => self::suite_pass(),
			// For the welcome and the summary; they stay on the page.
			'user_name'   => (string) wp_get_current_user()->display_name,
			'site_name'   => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		);
		wp_add_inline_script( 'reinventwp-apps', 'window.reinventwpApps = ' . wp_json_encode( $data ) . ';', 'before' );
	}
}

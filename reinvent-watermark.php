<?php
/**
 * Plugin Name:       Reinvent Watermark
 * Plugin URI:        https://wordpress.org/plugins/reinvent-watermark
 * Description:       Add a text or logo watermark to your images on upload or in bulk, and remove it any time: the original is always kept.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Reinvent WP
 * Author URI:        https://reinventwp.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       reinvent-watermark
 *
 * @package ReinventWatermark
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RWPWM_VERSION', '1.1.0' );
define( 'RWPWM_FILE', __FILE__ );
define( 'RWPWM_DIR', plugin_dir_path( __FILE__ ) );
define( 'RWPWM_URL', plugin_dir_url( __FILE__ ) );
define( 'RWPWM_OPTION', 'rwpwm_settings' );
define( 'RWPWM_MENU_SLUG', 'rwpwm-watermark' );

require_once RWPWM_DIR . 'includes/class-rwpwm-settings.php';
require_once RWPWM_DIR . 'includes/class-rwpwm-engine.php';
require_once RWPWM_DIR . 'includes/class-rwpwm-media.php';
require_once RWPWM_DIR . 'includes/class-rwpwm-rest.php';
require_once RWPWM_DIR . 'includes/class-rwpwm-hub.php';
require_once RWPWM_DIR . 'includes/class-rwpwm-admin.php';
require_once RWPWM_DIR . 'includes/class-rwpwm-abilities.php';

add_action( 'plugins_loaded', 'rwpwm_boot' );

/**
 * Wire up every component.
 *
 * @return void
 */
function rwpwm_boot() {
	Rwpwm_Media::init();
	Rwpwm_Rest::init();
	Rwpwm_Hub::init();
	Rwpwm_Admin::init();
	Rwpwm_Abilities::init();
}

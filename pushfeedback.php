<?php
/**
 * Plugin Name: PushFeedback – Feedback Widget with Screenshots
 * Plugin URI:  https://pushfeedback.com
 * Description: Add a feedback widget to your site. Visitors send feedback and annotated screenshots. Two-minute setup, free plan included.
 * Version:     1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:      TechDocs Studio
 * Author URI:  https://techdocs.studio
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: pushfeedback
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PUSHFEEDBACK_VERSION', '1.0.0' );
define( 'PUSHFEEDBACK_PLUGIN_FILE', __FILE__ );
define( 'PUSHFEEDBACK_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PUSHFEEDBACK_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PUSHFEEDBACK_API_BASE', 'https://app.pushfeedback.com' );
define( 'PUSHFEEDBACK_CONNECT_URL', PUSHFEEDBACK_API_BASE . '/wordpress/connect' );

require_once PUSHFEEDBACK_PLUGIN_DIR . 'includes/class-pushfeedback-settings.php';
require_once PUSHFEEDBACK_PLUGIN_DIR . 'includes/class-pushfeedback-api.php';
require_once PUSHFEEDBACK_PLUGIN_DIR . 'includes/class-pushfeedback-frontend.php';
require_once PUSHFEEDBACK_PLUGIN_DIR . 'includes/class-pushfeedback-shortcode.php';

add_action( 'plugins_loaded', array( 'PushFeedback_Settings', 'maybe_migrate' ) );

if ( is_admin() ) {
	require_once PUSHFEEDBACK_PLUGIN_DIR . 'admin/class-pushfeedback-admin.php';
	require_once PUSHFEEDBACK_PLUGIN_DIR . 'admin/class-pushfeedback-feedback-page.php';
	PushFeedback_Admin::init();
}

PushFeedback_Frontend::init();
PushFeedback_Shortcode::init();

register_activation_hook(
	__FILE__,
	static function () {
		// One-time "almost ready" notice; removed on dismiss or once connected.
		if ( ! PushFeedback_Settings::is_connected() ) {
			update_option( 'pushfeedback_show_activation_notice', 1, false );
		}
	}
);

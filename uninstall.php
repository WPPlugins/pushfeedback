<?php
/**
 * Uninstall: delete the plugin's options and transients. Feedback data lives
 * in the PushFeedback account and is untouched.
 *
 * @package PushFeedback
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Load the settings class (definition only, no side effects) so the option
// list and the feedback-cache prefix come from one source and cannot drift.
require_once __DIR__ . '/includes/class-pushfeedback-settings.php';

foreach ( PushFeedback_Settings::option_names() as $pushfeedback_option ) {
	delete_option( $pushfeedback_option );
}

// Admin transients: values mirror PushFeedback_Admin::STATE_TRANSIENT and the
// site-URL error notice, kept as literals so uninstall needs no admin class.
delete_transient( 'pushfeedback_connect_state' );
delete_transient( 'pushfeedback_siteurl_error' );

// Cached feedback list pages (per-page transients under FEEDBACK_CACHE_PREFIX).
global $wpdb;
$pushfeedback_prefix = PushFeedback_Settings::FEEDBACK_CACHE_PREFIX;
$pushfeedback_like   = $wpdb->esc_like( '_transient_' . $pushfeedback_prefix ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pushfeedback_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$pushfeedback_like = $wpdb->esc_like( '_transient_timeout_' . $pushfeedback_prefix ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pushfeedback_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

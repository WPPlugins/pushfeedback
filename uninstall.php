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

/**
 * Remove every option and transient this plugin created on the current site.
 *
 * Options and transients are per-site tables, so on a network this has to run
 * once per site. Uninstall itself runs a single time, in the context of
 * whichever site triggered it: without the loop below, a network with the
 * plugin active on twenty sites keeps nineteen copies of its settings --
 * including the stored API key -- with the plugin gone and no way to reach
 * them from the admin.
 */
function pushfeedback_uninstall_current_site() {
	global $wpdb;

	foreach ( PushFeedback_Settings::option_names() as $pushfeedback_option ) {
		delete_option( $pushfeedback_option );
	}

	// Admin transients: values mirror PushFeedback_Admin::STATE_TRANSIENT and
	// the error notices, kept as literals so uninstall needs no admin class.
	delete_transient( 'pushfeedback_connect_state' );
	delete_transient( 'pushfeedback_siteurl_error' );
	delete_transient( 'pushfeedback_notify_error' );

	// Settings-read throttle, from the settings class already required above.
	delete_transient( PushFeedback_Settings::SETTINGS_SYNC_TRANSIENT );

	// Cached feedback list pages, plus the caches written before the prefix
	// rename. Nothing reads the old names any more, so WordPress never expires
	// them lazily and the rows would outlive the plugin. The legacy prefix is
	// spelled out rather than derived: the constant it came from is gone, and
	// this literal must keep matching the old name even as the current prefix
	// changes.
	$pushfeedback_prefixes = array(
		PushFeedback_Settings::FEEDBACK_CACHE_PREFIX,
		'pf_feedback_',
	);
	foreach ( $pushfeedback_prefixes as $pushfeedback_prefix ) {
		foreach ( array( '_transient_', '_transient_timeout_' ) as $pushfeedback_kind ) {
			$pushfeedback_like = $wpdb->esc_like( $pushfeedback_kind . $pushfeedback_prefix ) . '%';
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pushfeedback_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}

if ( is_multisite() ) {
	// Batched: get_sites() defaults to 100 and a large network would otherwise
	// be silently truncated, leaving exactly the orphaned rows this is for.
	$pushfeedback_offset = 0;
	do {
		$pushfeedback_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $pushfeedback_offset,
			)
		);
		foreach ( $pushfeedback_sites as $pushfeedback_site_id ) {
			switch_to_blog( $pushfeedback_site_id );
			pushfeedback_uninstall_current_site();
			restore_current_blog();
		}
		$pushfeedback_offset += 100;
	} while ( count( $pushfeedback_sites ) === 100 );
} else {
	pushfeedback_uninstall_current_site();
}

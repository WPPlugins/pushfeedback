<?php
/**
 * Settings storage and widget attribute mapping.
 *
 * Every stored field maps 1:1 to a documented widget attribute or CSS custom
 * property. An empty value means "use the widget default" and is never emitted.
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Access to plugin options and the settings -> widget attribute mapping.
 */
class PushFeedback_Settings {

	const OPTION_WIDGET        = 'pushfeedback_widget_settings';
	const OPTION_PROJECT_KEY   = 'pushfeedback_project_key';
	const OPTION_PROJECT_NAME  = 'pushfeedback_project_name';
	const OPTION_CONNECTED_AT  = 'pushfeedback_connected_at';
	const OPTION_PLAN          = 'pushfeedback_plan';
	const OPTION_SCHEMA        = 'pushfeedback_schema_version';
	const OPTION_API_KEY       = 'pushfeedback_api_key';
	const OPTION_API_PROJECT   = 'pushfeedback_api_project';
	const OPTION_SITE_URL      = 'pushfeedback_site_url';
	const OPTION_NOTIFICATIONS = 'pushfeedback_notifications';

	/**
	 * Throttles the settings read. Present means the API was asked recently,
	 * so the settings screen renders from the stored mirror instead. A whole
	 * name in one literal, never a concatenation, so the wp.org analyzer can
	 * resolve it.
	 */
	const SETTINGS_SYNC_TRANSIENT = 'pushfeedback_settings_synced';

	/**
	 * Prefix of the per-page feedback list transients. Every feedback
	 * transient name is this constant followed by feedback_cache_id().
	 */
	const FEEDBACK_CACHE_PREFIX = 'pushfeedback_feedback_';

	/**
	 * The part of a feedback list transient name that follows
	 * FEEDBACK_CACHE_PREFIX: a fingerprint of the API key (so a re-connect
	 * to another project cannot read the previous project's cache) and the
	 * page number.
	 *
	 * @param string $api_key API key the page is fetched with.
	 * @param int    $page    1-based page number.
	 * @return string
	 */
	public static function feedback_cache_id( $api_key, $page ) {
		return PushFeedback_API::key_prefix( $api_key ) . '_p' . (int) $page;
	}

	/**
	 * Current settings schema version. Bump when stored defaults change and
	 * add the upgrade path to maybe_migrate().
	 */
	const SCHEMA_VERSION = 4;

	/**
	 * All plugin option names (used by disconnect and uninstall).
	 *
	 * @return string[]
	 */
	public static function option_names() {
		return array(
			self::OPTION_WIDGET,
			self::OPTION_PROJECT_KEY,
			self::OPTION_PROJECT_NAME,
			self::OPTION_CONNECTED_AT,
			self::OPTION_PLAN,
			self::OPTION_SCHEMA,
			self::OPTION_API_KEY,
			self::OPTION_API_PROJECT,
			self::OPTION_SITE_URL,
			self::OPTION_NOTIFICATIONS,
			'pushfeedback_show_activation_notice',
		);
	}

	/**
	 * Whether a project is connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::project_key();
	}

	/**
	 * Connected project key.
	 *
	 * @return string
	 */
	public static function project_key() {
		return (string) get_option( self::OPTION_PROJECT_KEY, '' );
	}

	/**
	 * Connected project display name.
	 *
	 * @return string
	 */
	public static function project_name() {
		$name = (string) get_option( self::OPTION_PROJECT_NAME, '' );
		return '' !== $name ? $name : self::project_key();
	}

	/**
	 * Plan slug reported by the config endpoint ('' when unknown).
	 *
	 * @return string
	 */
	public static function plan() {
		return (string) get_option( self::OPTION_PLAN, '' );
	}

	/**
	 * Upgrade destination for all upgrade links.
	 *
	 * Connected sites deep-link into the dashboard's upgrade flow: the
	 * /upgrade endpoint logs the user in if needed and lands on their team's
	 * subscription page, with the project slug picking the right team for
	 * multi-team accounts. Without a connection there is no account to log
	 * into, so the marketing pricing page is the right destination.
	 *
	 * @return string
	 */
	public static function upgrade_url() {
		$key = self::project_key();
		if ( '' === $key ) {
			return 'https://pushfeedback.com/pricing';
		}
		return 'https://app.pushfeedback.com/upgrade?project=' . rawurlencode( $key );
	}

	/**
	 * Locally cached copy of the server's notification settings, so the
	 * settings screen can render without an extra API round trip. The server
	 * stays authoritative: this is only ever written from an API response.
	 *
	 * @return array array( 'emails' => string[], 'enabled' => bool )
	 */
	public static function notification_settings() {
		$stored = get_option( self::OPTION_NOTIFICATIONS, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array(
			'emails'  => isset( $stored['emails'] ) && is_array( $stored['emails'] ) ? $stored['emails'] : array(),
			// Never guess: the server owns this switch, and a project can be
			// created with it off. Claiming "on" before an API response has
			// arrived would tell the site owner mail is going out when none is.
			'enabled' => isset( $stored['enabled'] ) && ! empty( $stored['enabled'] ),
			'known'   => isset( $stored['enabled'] ),
		);
	}

	/**
	 * Store the notification settings returned by the API.
	 *
	 * @param string[] $emails  Recipient addresses.
	 * @param bool     $enabled Whether notifications are switched on.
	 */
	public static function save_notification_settings( $emails, $enabled ) {
		update_option(
			self::OPTION_NOTIFICATIONS,
			array(
				'emails'  => array_values( array_filter( array_map( 'sanitize_email', (array) $emails ) ) ),
				'enabled' => (bool) $enabled,
			),
			false
		);
	}

	/**
	 * Dashboard destination for one feedback entry.
	 *
	 * @param string $entry_slug Entry slug ('' lands on the project).
	 * @return string
	 */
	public static function entry_url( $entry_slug = '' ) {
		$key = self::project_key();
		if ( '' === $key ) {
			return trailingslashit( PUSHFEEDBACK_API_BASE );
		}
		$args = array( 'project' => $key );
		if ( '' !== $entry_slug ) {
			$args['entry'] = $entry_slug;
		}
		// Same shape as upgrade_url(): the plugin knows the project and the
		// entry but never the team, so the app resolves the team and lands on
		// the right dashboard URL, logging the user in on the way.
		return add_query_arg( $args, PUSHFEEDBACK_API_BASE . '/feedback' );
	}

	/**
	 * Notification settings destination for the "Manage notifications" link.
	 *
	 * Mirrors upgrade_url(): the plugin knows its project slug but never the
	 * team slug, so the app resolves the team from the slug and logs the user
	 * in on the way.
	 *
	 * @return string
	 */
	public static function notifications_url() {
		$key = self::project_key();
		if ( '' === $key ) {
			return 'https://app.pushfeedback.com/';
		}
		return 'https://app.pushfeedback.com/notifications?project=' . rawurlencode( $key );
	}

	/**
	 * API key obtained via the connect exchange or pasted manually.
	 * Treat like a password: never log it, never echo it into HTML.
	 *
	 * @return string
	 */
	public static function api_key() {
		return (string) get_option( self::OPTION_API_KEY, '' );
	}

	/**
	 * Whether an API key is stored (drives the default admin page).
	 *
	 * @return bool
	 */
	public static function has_api_key() {
		return '' !== self::api_key();
	}

	/**
	 * Project slug the API key is scoped to. Falls back to the connected
	 * project key (they are the same slug in the connect flow).
	 *
	 * @return string
	 */
	public static function api_project() {
		$project = (string) get_option( self::OPTION_API_PROJECT, '' );
		return '' !== $project ? $project : self::project_key();
	}

	/**
	 * Store the API key and the project it is scoped to.
	 *
	 * @param string $key     Full API key.
	 * @param string $project Project slug ('' falls back to the connected project).
	 */
	public static function save_api_key( $key, $project = '' ) {
		self::flush_feedback_cache();
		update_option( self::OPTION_API_KEY, (string) $key, false );
		update_option( self::OPTION_API_PROJECT, (string) $project, false );
	}

	/**
	 * Remove the stored API key (e.g. before a reconnect to another project).
	 */
	public static function clear_api_key() {
		self::clear_connection_cache();
		delete_option( self::OPTION_API_KEY );
		delete_option( self::OPTION_API_PROJECT );
	}

	/**
	 * Forget everything cached about the project currently connected.
	 *
	 * Called whenever the connection changes hands. The notification mirror,
	 * its sync throttle and the one-off error notices all describe one
	 * specific project: carried into the next one, the settings screen shows
	 * the previous project's recipients, and the next save writes them onto
	 * the new project. The throttle matters as much as the mirror, because
	 * while it is set the screen will not re-read the server to correct
	 * itself.
	 */
	public static function clear_connection_cache() {
		self::flush_feedback_cache();
		delete_option( self::OPTION_NOTIFICATIONS );
		delete_transient( self::SETTINGS_SYNC_TRANSIENT );
		// Literals, matching uninstall.php: these belong to the admin class
		// but outlive any single request, so they are cleared with the rest.
		delete_transient( 'pushfeedback_siteurl_error' );
		delete_transient( 'pushfeedback_notify_error' );
	}

	/**
	 * Stored site URL of the connected project ('' when unknown).
	 *
	 * @return string
	 */
	public static function site_url() {
		return (string) get_option( self::OPTION_SITE_URL, '' );
	}

	/**
	 * Store the connected project's site URL.
	 *
	 * @param string $url Site URL.
	 */
	public static function set_site_url( $url ) {
		update_option( self::OPTION_SITE_URL, esc_url_raw( (string) $url ), false );
	}

	/**
	 * Delete all cached feedback list pages. Direct query because the page
	 * numbers cached are unknown; with an external object cache the rows are
	 * not in wp_options, and the 60-second freshness window bounds staleness
	 * instead.
	 */
	public static function flush_feedback_cache() {
		global $wpdb;
		$like = $wpdb->esc_like( '_transient_' . self::FEEDBACK_CACHE_PREFIX ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$like = $wpdb->esc_like( '_transient_timeout_' . self::FEEDBACK_CACHE_PREFIX ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Save connection details.
	 *
	 * @param string $key    Project key.
	 * @param string $name   Project display name.
	 * @param string $method 'connect' or 'manual'.
	 * @param string $plan   Plan slug (may be empty).
	 */
	public static function save_connection( $key, $name, $method, $plan = '' ) {
		update_option( self::OPTION_PROJECT_KEY, $key );
		update_option( self::OPTION_PROJECT_NAME, $name );
		update_option(
			self::OPTION_CONNECTED_AT,
			array(
				'time'   => time(),
				'method' => $method,
			)
		);
		update_option( self::OPTION_PLAN, sanitize_key( $plan ) );
		delete_option( 'pushfeedback_show_activation_notice' );
		if ( false === get_option( self::OPTION_WIDGET, false ) ) {
			update_option( self::OPTION_WIDGET, self::defaults() );
		}
	}

	/**
	 * Remove the connection and all plugin options, and flush the cached
	 * feedback pages.
	 */
	public static function disconnect() {
		self::clear_connection_cache();
		foreach ( self::option_names() as $option ) {
			// Keep the widget's appearance and text. Disconnecting is told to
			// the user as "this only removes the widget from this site", and
			// throwing away every color, label and URL rule they tuned would
			// make reconnecting a rebuild. Uninstall still removes it, since
			// it walks option_names() itself.
			if ( self::OPTION_WIDGET === $option ) {
				continue;
			}
			delete_option( $option );
		}
	}

	/**
	 * One-time settings migration, guarded by a schema-version option.
	 *
	 * Schema 2: the plugin defaults changed from "empty string = widget
	 * default" (plain inline button, centered modal) to the pushfeedback.com
	 * look (dark right-edge tab, right sidebar, prefilled colors). Keys the
	 * user never touched still hold the old build's default '' and are
	 * upgraded to the new defaults; anything else was a user choice and is
	 * left alone.
	 */
	public static function maybe_migrate() {
		$version = (int) get_option( self::OPTION_SCHEMA, 0 );
		if ( $version >= self::SCHEMA_VERSION ) {
			return;
		}

		$stored = get_option( self::OPTION_WIDGET, false );
		if ( is_array( $stored ) ) {
			$defaults = self::defaults();
			$upgrade  = array(
				'button_style',
				'button_position',
				'modal_position',
				'rating_mode',
				'primary_color',
				'secondary_color',
				'text_color',
				'highlight_color',
			);
			foreach ( $upgrade as $key ) {
				if ( isset( $stored[ $key ] ) && '' === $stored[ $key ] ) {
					$stored[ $key ] = $defaults[ $key ];
				}
			}
			update_option( self::OPTION_WIDGET, $stored );
		}

		// Cached feedback pages hold the normalized shape produced by the
		// build that fetched them, and they live for an hour. An upgrade that
		// adds, removes or reinterprets a field would otherwise render the
		// previous build's rows through the new renderer until they expire.
		// Cheaper to refetch once than to keep every past shape readable.
		self::flush_feedback_cache();

		update_option( self::OPTION_SCHEMA, self::SCHEMA_VERSION );
	}

	/**
	 * Widget settings with defaults applied.
	 *
	 * @return array
	 */
	public static function get_widget_settings() {
		$stored = get_option( self::OPTION_WIDGET, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return wp_parse_args( $stored, self::defaults() );
	}

	/**
	 * The widget's own defaults, verified against the vendored bundle source
	 * (assets/vendor/pushfeedback: feedback-button.js, feedback-modal.js and
	 * the :root block in pushfeedback.css). A stored value equal to one of
	 * these is not emitted to the front end.
	 *
	 * @return array
	 */
	public static function widget_defaults() {
		return array(
			'button_position'      => 'default',
			'button_style'         => 'default',
			'rating_mode'          => 'thumbs',
			'modal_position'       => 'center',
			'primary_color'        => '#0070F4',
			'secondary_color'      => '#f1f3f4',
			'text_color'           => '#5f6368',
			'highlight_color'      => '#ffb422',
			'button_border_radius' => '20',
		);
	}

	/**
	 * Default stored values for a fresh install. Empty string means "widget
	 * default". Positions and style intentionally differ from the widget's
	 * own defaults: the plugin ships the right-edge tab + right sidebar look
	 * used on pushfeedback.com.
	 *
	 * Existing installs are not affected: get_widget_settings() only fills
	 * keys absent from the stored option.
	 *
	 * @return array
	 */
	public static function defaults() {
		$widget   = self::widget_defaults();
		$defaults = array(
			// Plugin-level.
			'floating_enabled'     => '1',
			'include_urls'         => '',
			'exclude_urls'         => '',
			// Essentials.
			'button_text'          => '',
			'button_position'      => 'center-right',
			'button_style'         => 'dark',
			'primary_color'        => $widget['primary_color'],
			'rating_mode'          => 'thumbs',
			'screenshots_enabled'  => '1',
			'screenshot_positioning' => '1',
			'email_mode'           => 'optional',
			'show_branding'        => '',
			// Appearance.
			'secondary_color'      => $widget['secondary_color'],
			'text_color'           => $widget['text_color'],
			'highlight_color'      => $widget['highlight_color'],
			'button_border_radius' => '',
			// On by default: with the widget font active the vendored bundle
			// loads the Inter font from fonts.googleapis.com at runtime, which
			// wordpress.org rejects as an out-of-the-box remote request
			// (privacy). Inheriting the theme font keeps a fresh install free
			// of third-party font calls; enabling Inter is an explicit opt-in
			// (disclosed in readme.txt). Existing installs keep their stored
			// choice.
			'use_theme_font'       => '1',
			// Layout.
			'modal_position'       => 'sidebar-right',
			'hide_mobile'          => '',
			'hide_icon'            => '',
			'hide_rating'          => '',
			'privacy_checkbox'     => '',
			'click_outside_close'  => '1',
			'history_close'        => '1',
		);
		foreach ( array_keys( self::text_fields() ) as $key ) {
			$defaults[ $key ] = '';
		}
		return $defaults;
	}

	/**
	 * Text customization fields: stored key => [ attribute, widget default ].
	 *
	 * Defaults from https://docs.pushfeedback.com/customization/text and are
	 * used as placeholders in the settings UI.
	 *
	 * @return array
	 */
	public static function text_fields() {
		return array(
			'modal_title'                            => array( 'modal-title', 'Share your feedback' ),
			'modal_title_success'                    => array( 'modal-title-success', 'Thanks for your feedback!' ),
			'success_message'                        => array( 'success-message', '' ),
			'message_placeholder'                    => array( 'message-placeholder', 'Share your thoughts...' ),
			'email_placeholder'                      => array( 'email-placeholder', 'Email address (optional)' ),
			'rating_placeholder'                     => array( 'rating-placeholder', 'Was this page helpful?' ),
			'rating_stars_placeholder'               => array( 'rating-stars-placeholder', 'How would you rate this page' ),
			'send_button_text'                       => array( 'send-button-text', 'Send' ),
			'footer_text'                            => array( 'footer-text', '' ),
			'privacy_policy_text'                    => array( 'privacy-policy-text', 'I have read and expressly consent to the terms of the Privacy Policy.' ),
			'screenshot_button_text'                 => array( 'screenshot-button-text', 'Take a screenshot' ),
			'modal_title_error'                      => array( 'modal-title-error', 'Oops!' ),
			'error_message'                          => array( 'error-message', 'Please try again later.' ),
			'error_message_4_0_3'                    => array( 'error-message-4-0-3', 'The request URL does not match the one defined in PushFeedback for this project.' ),
			'error_message_4_0_4'                    => array( 'error-message-4-0-4', 'We could not find the provided project id in PushFeedback.' ),
			'screenshot_attached_text'               => array( 'screenshot-attached-text', 'Screenshot attached' ),
			'screenshot_taking_text'                 => array( 'screenshot-taking-text', 'Taking screenshot...' ),
			'screenshot_positioning_text'            => array( 'screenshot-positioning-text', 'Scroll to the area you want to capture.' ),
			'screenshot_positioning_capture_text'    => array( 'screenshot-positioning-capture-text', 'Capture' ),
			'screenshot_positioning_cancel_text'     => array( 'screenshot-positioning-cancel-text', 'Cancel' ),
			'screenshot_editor_title'                => array( 'screenshot-editor-title', 'Edit screenshot' ),
			'screenshot_editor_cancel_text'          => array( 'screenshot-editor-cancel-text', 'Cancel' ),
			'screenshot_editor_save_text'            => array( 'screenshot-editor-save-text', 'Save' ),
			'screenshot_edit_text_button_text'       => array( 'screenshot-edit-text-button-text', 'Edit text' ),
			'screenshot_edit_text_prompt_text'       => array( 'screenshot-edit-text-prompt-text', 'Edit text:' ),
			'screenshot_size_label_text'             => array( 'screenshot-size-label-text', 'Size:' ),
			'screenshot_border_label_text'           => array( 'screenshot-border-label-text', 'Border:' ),
			'screenshot_error_general'               => array( 'screenshot-error-general', 'Failed to capture screenshot.' ),
			'screenshot_error_permission'            => array( 'screenshot-error-permission', 'Permission denied. Please allow screen sharing to take screenshots.' ),
			'screenshot_error_not_supported'         => array( 'screenshot-error-not-supported', 'Screen capture is not supported in this browser.' ),
			'screenshot_error_not_found'             => array( 'screenshot-error-not-found', 'No screen sources available for capture.' ),
			'screenshot_error_cancelled'             => array( 'screenshot-error-cancelled', 'Screenshot capture was cancelled.' ),
			'screenshot_error_browser_not_supported' => array( 'screenshot-error-browser-not-supported', 'Your browser does not support screen capture. Please use Chrome, Firefox, or Safari on desktop.' ),
			'screenshot_error_unexpected'            => array( 'screenshot-error-unexpected', 'An unexpected error occurred. Please try again.' ),
		);
	}

	/**
	 * Build the widget attribute map ( attribute-name => value ) from the
	 * saved global settings. Only non-default values are emitted.
	 *
	 * @return array
	 */
	public static function global_attributes() {
		$s      = self::get_widget_settings();
		$widget = self::widget_defaults();
		$attrs  = array();

		if ( '' !== $s['button_position'] && $widget['button_position'] !== $s['button_position'] ) {
			$attrs['button-position'] = $s['button_position'];
		}
		if ( '' !== $s['rating_mode'] && $widget['rating_mode'] !== $s['rating_mode'] ) {
			$attrs['rating-mode'] = $s['rating_mode'];
		}
		if ( '1' !== $s['screenshots_enabled'] ) {
			$attrs['hide-screenshot-button'] = 'true';
		}
		if ( '1' !== $s['screenshot_positioning'] ) {
			$attrs['screenshot-positioning'] = 'false'; // Widget default is on.
		}
		if ( 'off' === $s['email_mode'] ) {
			$attrs['hide-email'] = 'true';
		} elseif ( 'required' === $s['email_mode'] ) {
			$attrs['is-email-required'] = 'true';
		}
		if ( '' !== $s['button_style'] && $widget['button_style'] !== $s['button_style'] ) {
			$attrs['button-style'] = $s['button_style'];
		}
		if ( '1' === $s['use_theme_font'] ) {
			$attrs['custom-font'] = 'true';
		}
		if ( '' !== $s['modal_position'] && $widget['modal_position'] !== $s['modal_position'] ) {
			$attrs['modal-position'] = $s['modal_position'];
		}
		if ( '1' === $s['hide_mobile'] ) {
			$attrs['hide-mobile'] = 'true';
		}
		if ( '1' === $s['hide_icon'] ) {
			$attrs['hide-icon'] = 'true';
		}
		if ( '1' === $s['hide_rating'] ) {
			$attrs['hide-rating'] = 'true';
		}
		if ( '1' === $s['privacy_checkbox'] ) {
			$attrs['hide-privacy-policy'] = 'false'; // Widget default is hidden.
		}
		if ( '1' !== $s['click_outside_close'] ) {
			$attrs['click-outside-close'] = 'false';
		}
		if ( '1' !== $s['history_close'] ) {
			$attrs['history-close'] = 'false';
		}
		foreach ( self::text_fields() as $key => $field ) {
			if ( '' !== $s[ $key ] ) {
				$attrs[ $field[0] ] = $s[ $key ];
			}
		}

		return $attrs;
	}

	/**
	 * CSS custom properties from saved color / appearance settings.
	 *
	 * @return array property => value.
	 */
	public static function css_custom_properties() {
		$s      = self::get_widget_settings();
		$widget = self::widget_defaults();
		$props  = array();

		$colors = array(
			'primary_color'   => '--feedback-primary-color',
			'secondary_color' => '--feedback-secondary-color',
			'text_color'      => '--feedback-text-color',
			'highlight_color' => '--feedback-highlight-color',
		);
		foreach ( $colors as $key => $prop ) {
			$color = sanitize_hex_color( $s[ $key ] );
			// Prefilled-but-untouched pickers hold the widget default; emit
			// nothing for those so the style block stays minimal.
			if ( $color && 0 !== strcasecmp( $color, $widget[ $key ] ) ) {
				$props[ $prop ] = $color;
			}
		}
		if ( '' !== $s['button_border_radius'] && is_numeric( $s['button_border_radius'] )
			&& absint( $s['button_border_radius'] ) !== absint( $widget['button_border_radius'] ) ) {
			$props['--feedback-button-border-radius'] = absint( $s['button_border_radius'] ) . 'px';
		}
		if ( '1' === $s['use_theme_font'] ) {
			$props['--feedback-font-family'] = 'inherit';
		}

		return $props;
	}

	/**
	 * Sanitize the widget settings array (register_setting callback).
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_widget_settings( $input ) {
		$defaults = self::defaults();
		$clean    = array();
		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		$checkboxes = array(
			'floating_enabled',
			'show_branding',
			'screenshots_enabled',
			'screenshot_positioning',
			'use_theme_font',
			'hide_mobile',
			'hide_icon',
			'hide_rating',
			'privacy_checkbox',
			'click_outside_close',
			'history_close',
		);
		foreach ( $checkboxes as $key ) {
			$clean[ $key ] = empty( $input[ $key ] ) ? '' : '1';
		}

		$enums = array(
			'button_position' => array( '', 'default', 'bottom-right', 'bottom-left', 'top-right', 'top-left', 'center-right', 'center-left' ),
			'rating_mode'     => array( '', 'thumbs', 'stars' ),
			'email_mode'      => array( 'off', 'optional', 'required' ),
			'button_style'    => array( '', 'default', 'dark', 'light' ),
			'modal_position'  => array( '', 'center', 'sidebar-right', 'sidebar-left', 'top-right', 'top-left', 'bottom-right', 'bottom-left', 'center-right', 'center-left' ),
		);
		foreach ( $enums as $key => $allowed ) {
			$value         = isset( $input[ $key ] ) ? (string) $input[ $key ] : '';
			$clean[ $key ] = in_array( $value, $allowed, true ) ? $value : $defaults[ $key ];
		}

		$colors = array( 'primary_color', 'secondary_color', 'text_color', 'highlight_color' );
		foreach ( $colors as $key ) {
			$color         = isset( $input[ $key ] ) ? sanitize_hex_color( trim( (string) $input[ $key ] ) ) : '';
			$clean[ $key ] = $color ? $color : '';
		}

		$radius                        = isset( $input['button_border_radius'] ) ? trim( (string) $input['button_border_radius'] ) : '';
		$clean['button_border_radius'] = is_numeric( $radius ) ? (string) absint( $radius ) : '';

		$clean['button_text'] = isset( $input['button_text'] ) ? sanitize_text_field( $input['button_text'] ) : '';

		foreach ( array( 'include_urls', 'exclude_urls' ) as $key ) {
			$clean[ $key ] = isset( $input[ $key ] ) ? sanitize_textarea_field( $input[ $key ] ) : '';
		}

		foreach ( array_keys( self::text_fields() ) as $key ) {
			// privacy-policy-text may legitimately contain a link.
			if ( 'privacy_policy_text' === $key ) {
				$clean[ $key ] = isset( $input[ $key ] ) ? wp_kses( (string) $input[ $key ], array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) ) ) : '';
			} else {
				$clean[ $key ] = isset( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '';
			}
		}

		return $clean;
	}
}

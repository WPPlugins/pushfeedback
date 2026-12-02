<?php
/**
 * Admin menu, settings page, and connect flow.
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings screen plus the one-click connect and paste-ID flows.
 */
class PushFeedback_Admin {

	const PAGE_SLUG       = 'pushfeedback';
	const SETTINGS_SLUG   = 'pushfeedback-settings';
	const FEEDBACK_SLUG   = 'pushfeedback-feedback';
	const STATE_TRANSIENT = 'pushfeedback_connect_state';

	/**
	 * How many notification recipients the form accepts. A fixed field limit,
	 * the same on every plan, so it carries no plan logic. The API validates
	 * the addresses again and stays the authority on what a plan allows.
	 */
	const MAX_NOTIFICATION_EMAILS = 3;

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_notice_dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'activation_notice' ) );
		add_action( 'admin_post_pushfeedback_connect', array( __CLASS__, 'handle_connect_redirect' ) );
		add_action( 'admin_post_pushfeedback_manual_connect', array( __CLASS__, 'handle_manual_connect' ) );
		add_action( 'admin_post_pushfeedback_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_pushfeedback_save_api_key', array( __CLASS__, 'handle_save_api_key' ) );
		add_action( 'admin_post_pushfeedback_update_site_url', array( __CLASS__, 'handle_update_site_url' ) );
		add_action( 'admin_post_pushfeedback_update_notifications', array( __CLASS__, 'handle_update_notifications' ) );
	}

	/**
	 * Top-level menu. The parent slug is a dispatcher: with an API key it is
	 * the Feedback page (the default), otherwise Settings stays the default
	 * and Feedback lives on its own slug showing the finish-setup prompt.
	 */
	public static function register_menu() {
		$has_key = PushFeedback_Settings::has_api_key();

		$hook = add_menu_page(
			__( 'PushFeedback', 'pushfeedback' ),
			__( 'PushFeedback', 'pushfeedback' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_root_page' ),
			'dashicons-format-chat',
			58
		);
		add_action( 'load-' . $hook, array( __CLASS__, $has_key ? 'on_feedback_load' : 'on_settings_load' ) );

		if ( $has_key ) {
			// Rename the auto-created first submenu entry to "Feedback".
			add_submenu_page(
				self::PAGE_SLUG,
				__( 'Feedback', 'pushfeedback' ),
				__( 'Feedback', 'pushfeedback' ),
				'manage_options',
				self::PAGE_SLUG,
				array( __CLASS__, 'render_root_page' )
			);
			$settings_hook = add_submenu_page(
				self::PAGE_SLUG,
				__( 'PushFeedback settings', 'pushfeedback' ),
				__( 'Settings', 'pushfeedback' ),
				'manage_options',
				self::SETTINGS_SLUG,
				array( __CLASS__, 'render_settings_screen' )
			);
			add_action( 'load-' . $settings_hook, array( __CLASS__, 'on_settings_load' ) );
		} else {
			add_submenu_page(
				self::PAGE_SLUG,
				__( 'PushFeedback settings', 'pushfeedback' ),
				__( 'Settings', 'pushfeedback' ),
				'manage_options',
				self::PAGE_SLUG,
				array( __CLASS__, 'render_root_page' )
			);
			$feedback_hook = add_submenu_page(
				self::PAGE_SLUG,
				__( 'Feedback', 'pushfeedback' ),
				__( 'Feedback', 'pushfeedback' ),
				'manage_options',
				self::FEEDBACK_SLUG,
				array( __CLASS__, 'render_feedback_screen' )
			);
			add_action( 'load-' . $feedback_hook, array( __CLASS__, 'on_feedback_load' ) );
		}
	}

	/**
	 * Parent-slug dispatcher: Feedback when an API key exists, Settings
	 * otherwise.
	 */
	public static function render_root_page() {
		if ( PushFeedback_Settings::has_api_key() ) {
			self::render_feedback_screen();
		} else {
			self::render_settings_screen();
		}
	}

	/**
	 * URL of the Feedback page (its slug depends on whether a key exists).
	 *
	 * @return string
	 */
	public static function feedback_url() {
		$slug = PushFeedback_Settings::has_api_key() ? self::PAGE_SLUG : self::FEEDBACK_SLUG;
		return admin_url( 'admin.php?page=' . $slug );
	}

	/**
	 * URL of the Settings page (its slug depends on whether a key exists).
	 *
	 * @return string
	 */
	public static function settings_url() {
		$slug = PushFeedback_Settings::has_api_key() ? self::SETTINGS_SLUG : self::PAGE_SLUG;
		return admin_url( 'admin.php?page=' . $slug );
	}

	/**
	 * Register the single widget-settings option.
	 */
	public static function register_settings() {
		register_setting(
			'pushfeedback_settings',
			PushFeedback_Settings::OPTION_WIDGET,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'PushFeedback_Settings', 'sanitize_widget_settings' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Runs before the settings page renders: process the connect callback,
	 * refresh the cached project details, and enqueue admin assets.
	 */
	public static function on_settings_load() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		self::maybe_handle_connect_callback();
		self::maybe_refresh_project();
		self::maybe_sync_notification_settings();
		self::enqueue_assets();
	}

	/**
	 * Pull the notification settings the API has stored.
	 *
	 * The plugin is not the only writer -- the same fields can be changed in
	 * the PushFeedback dashboard -- so the screen would otherwise show what it
	 * last wrote forever. Throttled: the answer changes rarely, and the screen
	 * already makes one API call per load.
	 */
	private static function maybe_sync_notification_settings() {
		if ( ! PushFeedback_Settings::has_api_key() ) {
			return;
		}
		if ( get_transient( PushFeedback_Settings::SETTINGS_SYNC_TRANSIENT ) ) {
			return;
		}
		// Throttle before the request, so an endpoint that times out cannot
		// make every reload of this screen wait for it again.
		set_transient( PushFeedback_Settings::SETTINGS_SYNC_TRANSIENT, 1, MINUTE_IN_SECONDS );

		$settings = PushFeedback_API::get_project_settings(
			PushFeedback_Settings::api_project(),
			PushFeedback_Settings::api_key()
		);
		if ( is_wp_error( $settings ) ) {
			return; // Keep the last known values.
		}
		// Both fields are additive: an API without them (or without GET at
		// all) leaves the mirror alone rather than blanking it.
		if ( is_array( $settings['notification_emails'] ) && null !== $settings['notifications_enabled'] ) {
			PushFeedback_Settings::save_notification_settings(
				$settings['notification_emails'],
				$settings['notifications_enabled']
			);
		}
	}

	/**
	 * Runs before the feedback page renders. Also processes the connect
	 * callback: after a reconnect the return URL lands on the parent slug,
	 * which is the Feedback page while a key exists. No project refresh here,
	 * so listing feedback stays a single (cached) API call.
	 */
	public static function on_feedback_load() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		self::maybe_handle_connect_callback();
		PushFeedback_Feedback_Page::maybe_handle_refresh();
		self::enqueue_assets();
	}

	/**
	 * Admin CSS/JS shared by the settings and feedback screens.
	 */
	private static function enqueue_assets() {
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_enqueue_style(
			'pushfeedback-admin',
			PUSHFEEDBACK_PLUGIN_URL . 'admin/css/admin.css',
			array(),
			PUSHFEEDBACK_VERSION
		);
		wp_enqueue_script(
			'pushfeedback-admin',
			PUSHFEEDBACK_PLUGIN_URL . 'admin/js/admin.js',
			array( 'jquery', 'wp-color-picker' ),
			PUSHFEEDBACK_VERSION,
			true
		);
		$vendor = PUSHFEEDBACK_PLUGIN_URL . 'assets/vendor/pushfeedback/pushfeedback/';
		wp_localize_script(
			'pushfeedback-admin',
			'pushfeedbackAdmin',
			array(
				'disconnectConfirm' => __( 'Your feedback stays safe in your PushFeedback account — this only removes the widget from this site.', 'pushfeedback' ),
				'reconnectConfirm'  => __( 'Reconnecting will replace the project currently linked to this site. Continue?', 'pushfeedback' ),
				'widgetCssUrl'      => add_query_arg( 'ver', PUSHFEEDBACK_VERSION, $vendor . 'pushfeedback.css' ),
				'widgetJsUrl'       => add_query_arg( 'ver', PUSHFEEDBACK_VERSION, $vendor . 'pushfeedback.esm.js' ),
				'connected'         => PushFeedback_Settings::is_connected(),
				'projectKey'        => PushFeedback_Settings::project_key(),
				'previewHeading'    => __( 'Your page', 'pushfeedback' ),
				'previewBody'       => __( 'This is how the feedback widget will look to your visitors. Change any setting and the preview updates instantly.', 'pushfeedback' ),
				'defaultButtonText' => __( 'Feedback', 'pushfeedback' ),
				'siteUrlInvalid'    => __( 'Enter a full URL, like https://example.com.', 'pushfeedback' ),
			)
		);
	}

	/**
	 * Handle the redirect back from app.pushfeedback.com.
	 *
	 * Expected params: pf_connected=1, pf_project, pf_project_name, pf_state.
	 */
	private static function maybe_handle_connect_callback() {
		if ( ! isset( $_GET['pf_connected'] ) || '1' !== $_GET['pf_connected'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- state transient below is the CSRF check.
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- single-use state transient replaces a nonce here.
		$state        = isset( $_GET['pf_state'] ) ? sanitize_text_field( wp_unslash( $_GET['pf_state'] ) ) : '';
		$project      = isset( $_GET['pf_project'] ) ? sanitize_text_field( wp_unslash( $_GET['pf_project'] ) ) : '';
		$project_name = isset( $_GET['pf_project_name'] ) ? sanitize_text_field( wp_unslash( $_GET['pf_project_name'] ) ) : '';
		$exchange     = isset( $_GET['pf_exchange'] ) ? preg_replace( '/[^A-Za-z0-9._~-]/', '', (string) wp_unslash( $_GET['pf_exchange'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the preg_replace character allowlist is the sanitizer.
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// 1. State must match the stored transient; delete it either way (single use).
		$expected = get_transient( self::STATE_TRANSIENT );
		delete_transient( self::STATE_TRANSIENT );
		if ( empty( $expected ) || ! hash_equals( (string) $expected, $state ) ) {
			self::redirect_to_settings( array( 'pf_notice' => 'expired' ) );
		}

		// 2. Key format sanity.
		if ( ! PushFeedback_API::is_valid_key_format( $project ) ) {
			self::redirect_to_settings( array( 'pf_notice' => 'expired' ) );
		}

		// 3. Server-side verify against the public project-config endpoint.
		$verified = PushFeedback_API::verify_project( $project );
		if ( is_wp_error( $verified ) ) {
			self::redirect_to_settings( array( 'pf_notice' => 'verify_failed' ) );
		}

		// 4. Save. A key scoped to a previously connected project is useless
		// for the new one, so drop it (and the site URL learned with it).
		if ( PushFeedback_Settings::has_api_key() && PushFeedback_Settings::api_project() !== $project ) {
			PushFeedback_Settings::clear_api_key();
			delete_option( PushFeedback_Settings::OPTION_SITE_URL );
		}
		$name = '' !== $project_name ? $project_name : $verified['name'];
		PushFeedback_Settings::save_connection( $project, $name, 'connect', $verified['plan'] );

		// 5. Redeem the single-use exchange code for the read API key,
		// server-to-server. Failure is non-fatal: the widget connection is
		// complete either way, and the Feedback page offers a retry and a
		// manual key field. Never log or display the full key.
		$notice = 'connected';
		if ( '' !== $exchange ) {
			$redeemed = PushFeedback_API::redeem_exchange_code( $exchange );
			if ( is_wp_error( $redeemed ) ) {
				if ( ! PushFeedback_Settings::has_api_key() ) {
					$notice = 'exchange_failed';
				}
			} else {
				$key_project = '' !== $redeemed['project'] ? $redeemed['project'] : $project;
				PushFeedback_Settings::save_api_key( $redeemed['api_key'], $key_project );
				if ( '' === PushFeedback_Settings::site_url() ) {
					PushFeedback_Settings::set_site_url( home_url() );
				}
			}
		} elseif ( ! PushFeedback_Settings::has_api_key() ) {
			$notice = 'exchange_failed';
		}

		// 6. Redirect to a clean URL so refresh can't replay.
		self::redirect_to_settings( array( 'pf_notice' => $notice ) );
	}

	/**
	 * Re-verify the connected project on each settings-page load, refreshing
	 * the display name and plan label (keeps a mid-cycle plan change from
	 * requiring a reconnect).
	 */
	private static function maybe_refresh_project() {
		if ( ! PushFeedback_Settings::is_connected() ) {
			return;
		}
		$verified = PushFeedback_API::verify_project( PushFeedback_Settings::project_key() );
		if ( is_wp_error( $verified ) ) {
			if ( 'pushfeedback_not_found' === $verified->get_error_code() ) {
				self::$project_missing = true;
			}
			return; // Network errors: keep cached values.
		}
		update_option( PushFeedback_Settings::OPTION_PROJECT_NAME, $verified['name'] );
		update_option( PushFeedback_Settings::OPTION_PLAN, $verified['plan'] );
		// Config does not currently expose the project URL; adopt it only as
		// a fallback if a future API revision adds it (never overwrite a URL
		// learned from connect or a site-url update).
		if ( '' === PushFeedback_Settings::site_url() && ! empty( $verified['url'] ) ) {
			PushFeedback_Settings::set_site_url( $verified['url'] );
		}
	}

	/**
	 * Whether the connected project no longer exists on PushFeedback.
	 *
	 * @var bool
	 */
	private static $project_missing = false;

	/**
	 * Connect click: create the single-use state transient, then send the
	 * user to app.pushfeedback.com. The transient is created only here —
	 * never on page load — so an unsolicited callback finds no transient.
	 */
	public static function handle_connect_redirect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pushfeedback' ) );
		}
		check_admin_referer( 'pushfeedback_connect' );

		$state = wp_generate_password( 32, false, false );
		set_transient( self::STATE_TRANSIENT, $state, 15 * MINUTE_IN_SECONDS );

		$connect_url = add_query_arg(
			array(
				'site_url'       => rawurlencode( home_url() ),
				'site_name'      => rawurlencode( get_bloginfo( 'name' ) ),
				'return_url'     => rawurlencode( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ),
				'state'          => $state,
				'plugin_version' => PUSHFEEDBACK_VERSION,
			),
			PUSHFEEDBACK_CONNECT_URL
		);

		wp_redirect( $connect_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external by design.
		exit;
	}

	/**
	 * Paste-ID fallback: validate server-side and save.
	 */
	public static function handle_manual_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pushfeedback' ) );
		}
		check_admin_referer( 'pushfeedback_manual_connect' );

		$raw = isset( $_POST['pushfeedback_project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['pushfeedback_project_id'] ) ) : '';
		// People paste from code snippets: trim whitespace and quotes.
		$project = trim( $raw, " \t\n\r\0\x0B\"'" );

		$verified = PushFeedback_API::verify_project( $project );
		if ( is_wp_error( $verified ) ) {
			$notice = 'pushfeedback_http_error' === $verified->get_error_code() ? 'network_error' : 'invalid_id';
			self::redirect_to_settings(
				array(
					'pf_notice' => $notice,
					'pf_manual' => '1',
				)
			);
		}

		// Same guard as the connect callback: a key scoped to a previously
		// connected project cannot read this one. Without it the widget posts
		// to the pasted project while the Feedback page, the site URL row and
		// every settings write still address the old one, with nothing on
		// screen to say so.
		if ( PushFeedback_Settings::has_api_key() && PushFeedback_Settings::api_project() !== $project ) {
			PushFeedback_Settings::clear_api_key();
			delete_option( PushFeedback_Settings::OPTION_SITE_URL );
		}
		PushFeedback_Settings::save_connection( $project, $verified['name'], 'manual', $verified['plan'] );
		self::redirect_to_settings( array( 'pf_notice' => 'connected' ) );
	}

	/**
	 * Disconnect: delete the plugin options. Feedback stays in the
	 * PushFeedback account.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pushfeedback' ) );
		}
		check_admin_referer( 'pushfeedback_disconnect' );

		PushFeedback_Settings::disconnect();
		self::redirect_to_settings( array( 'pf_notice' => 'disconnected' ) );
	}

	/**
	 * Manual API key entry (the dashboard can generate team keys). The key is
	 * validated by making a real list call before it is stored.
	 */
	public static function handle_save_api_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pushfeedback' ) );
		}
		check_admin_referer( 'pushfeedback_save_api_key' );

		$raw = isset( $_POST['pushfeedback_api_key_input'] ) ? wp_unslash( $_POST['pushfeedback_api_key_input'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- secret, validated by format check below; never logged.
		$key = trim( (string) $raw, " \t\n\r\0\x0B\"'" );

		$project = PushFeedback_Settings::api_project();
		if ( '' === $project ) {
			self::redirect_to( self::settings_url(), array( 'pf_notice' => 'expired' ) );
		}
		if ( ! PushFeedback_API::is_valid_api_key_format( $key ) ) {
			self::redirect_to( self::feedback_url(), array( 'pf_notice' => 'invalid_key' ) );
		}

		$test = PushFeedback_API::list_feedback( $project, $key, 1 );
		if ( is_wp_error( $test ) ) {
			$code   = $test->get_error_code();
			$notice = 'network_error';
			if ( 'pushfeedback_unauthorized' === $code || 'pushfeedback_forbidden' === $code ) {
				$notice = 'invalid_key';
			} elseif ( 'pushfeedback_not_found' === $code ) {
				$notice = 'key_wrong_project';
			}
			self::redirect_to( self::feedback_url(), array( 'pf_notice' => $notice ) );
		}

		PushFeedback_Settings::save_api_key( $key, $project );
		if ( '' === PushFeedback_Settings::site_url() ) {
			PushFeedback_Settings::set_site_url( home_url() );
		}
		self::redirect_to( self::feedback_url(), array( 'pf_notice' => 'key_saved' ) );
	}

	/**
	 * Update the project's site URL through the settings API (requires a key
	 * with the project:manage scope).
	 */
	public static function handle_update_site_url() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pushfeedback' ) );
		}
		check_admin_referer( 'pushfeedback_update_site_url' );

		$raw = isset( $_POST['pushfeedback_site_url_input'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pushfeedback_site_url_input'] ) ) ) : '';

		// Validate the raw input, not the escaped form: esc_url_raw() prepends
		// a scheme to schemeless strings, which would launder invalid input.
		$parts = wp_parse_url( $raw );
		$url   = esc_url_raw( $raw );
		if ( '' === $url || ! is_array( $parts ) || empty( $parts['host'] )
			|| ! in_array( isset( $parts['scheme'] ) ? $parts['scheme'] : '', array( 'http', 'https' ), true ) ) {
			self::redirect_to( self::settings_url(), array( 'pf_notice' => 'siteurl_invalid' ) );
		}

		if ( ! PushFeedback_Settings::has_api_key() ) {
			self::redirect_to( self::settings_url(), array( 'pf_notice' => 'siteurl_unauthorized' ) );
		}

		$result = PushFeedback_API::update_project_settings(
			PushFeedback_Settings::api_project(),
			PushFeedback_Settings::api_key(),
			array( 'url' => $url )
		);

		if ( is_wp_error( $result ) ) {
			$code   = $result->get_error_code();
			$notice = 'network_error';
			if ( 'pushfeedback_forbidden' === $code ) {
				$notice = 'siteurl_forbidden';
				set_transient( 'pushfeedback_siteurl_error', $result->get_error_message(), MINUTE_IN_SECONDS );
			} elseif ( 'pushfeedback_unauthorized' === $code || 'pushfeedback_not_found' === $code ) {
				$notice = 'siteurl_unauthorized';
			} elseif ( 'pushfeedback_bad_request' === $code ) {
				$notice = 'siteurl_invalid';
			}
			self::redirect_to( self::settings_url(), array( 'pf_notice' => $notice ) );
		}

		// The API echoes what it stored and that wins, but a 200 that omits
		// url (or is not JSON) reads as ''. Storing that would blank a URL the
		// server just accepted, and an empty stored URL silences the drift
		// warning for good. Fall back to what was sent and accepted.
		PushFeedback_Settings::set_site_url( '' !== $result['url'] ? $result['url'] : $url );
		self::redirect_to( self::settings_url(), array( 'pf_notice' => 'siteurl_updated' ) );
	}

	/**
	 * One-time activation notice with a Connect CTA.
	 */
	public static function activation_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! get_option( 'pushfeedback_show_activation_notice' ) || PushFeedback_Settings::is_connected() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'toplevel_page_' . self::PAGE_SLUG === $screen->id ) {
			return; // Already on the settings page.
		}
		$settings_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$dismiss_url  = wp_nonce_url(
			add_query_arg( 'pushfeedback_dismiss_notice', '1' ),
			'pushfeedback_dismiss_notice'
		);
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'PushFeedback is almost ready.', 'pushfeedback' ); ?></strong>
				<?php esc_html_e( 'Connect your site to start collecting feedback.', 'pushfeedback' ); ?>
				<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Connect now', 'pushfeedback' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="float:right;text-decoration:none;" aria-label="<?php esc_attr_e( 'Dismiss this notice', 'pushfeedback' ); ?>">&times;</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Persist the activation-notice dismissal.
	 */
	public static function handle_notice_dismiss() {
		if ( ! isset( $_GET['pushfeedback_dismiss_notice'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'pushfeedback_dismiss_notice' );
		delete_option( 'pushfeedback_show_activation_notice' );
		wp_safe_redirect( remove_query_arg( array( 'pushfeedback_dismiss_notice', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Redirect to the plugin's default page (the parent slug dispatcher) with
	 * query args and exit.
	 *
	 * @param array $args Extra query args.
	 */
	private static function redirect_to_settings( $args = array() ) {
		self::redirect_to( admin_url( 'admin.php?page=' . self::PAGE_SLUG ), $args );
	}

	/**
	 * Redirect to an admin URL with query args and exit.
	 *
	 * @param string $url  Base admin URL.
	 * @param array  $args Extra query args.
	 */
	private static function redirect_to( $url, $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, $url ) );
		exit;
	}

	/**
	 * Mask a project key for display: pf_k7x2…9d4.
	 *
	 * @param string $key Project key.
	 * @return string
	 */
	private static function mask_key( $key ) {
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return $key;
		}
		return substr( $key, 0, 5 ) . '…' . substr( $key, -3 );
	}

	/**
	 * Page-level notices from pf_notice query arg.
	 *
	 * @param string $context 'settings' or 'feedback' (the drift warning only
	 *                        appears where the Site URL field lives).
	 */
	private static function render_notices( $context = 'settings' ) {
		$notice = isset( $_GET['pf_notice'] ) ? sanitize_key( wp_unslash( $_GET['pf_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

		if ( isset( $_GET['settings-updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved. The widget on your site is up to date.', 'pushfeedback' ) . '</p></div>';
		}

		if ( 'refreshed' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Feedback list refreshed.', 'pushfeedback' ) . '</p></div>';
		}

		if ( 'connected' === $notice ) {
			$site = wp_parse_url( home_url(), PHP_URL_HOST );
			echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Connected.', 'pushfeedback' ) . '</strong> ';
			/* translators: %s: site host name. */
			echo esc_html( sprintf( __( 'Your feedback widget is now live on %s.', 'pushfeedback' ), $site ) ) . '</p></div>';
		} elseif ( 'exchange_failed' === $notice ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Connected.', 'pushfeedback' ) . '</strong> ';
			echo esc_html__( 'Your widget is live, but we could not finish setting up the feedback view in wp-admin. Retry the connection or paste an API key on the Feedback page.', 'pushfeedback' );
			echo ' <a href="' . esc_url( self::feedback_url() ) . '">' . esc_html__( 'Finish setup', 'pushfeedback' ) . '</a></p></div>';
		} elseif ( 'expired' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This connection link expired or was already used. Click Connect to try again.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'verify_failed' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'We couldn\'t verify this project with PushFeedback. Try connecting again.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'network_error' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Could not reach PushFeedback. Please check your connection and try again.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'disconnected' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Disconnected. Your feedback is still available in your PushFeedback account.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'key_saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'API key saved. Your feedback appears below.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'invalid_key' === $notice && 'feedback' === $context ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'That API key was not accepted. Check it in your PushFeedback dashboard and try again.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'key_wrong_project' === $notice ) {
			echo '<div class="notice notice-error"><p>';
			/* translators: %s: project slug. */
			echo esc_html( sprintf( __( 'That API key does not have access to the connected project (%s). Generate a key for this project in your dashboard.', 'pushfeedback' ), PushFeedback_Settings::api_project() ) );
			echo '</p></div>';
		} elseif ( 'siteurl_updated' === $notice ) {
			$host = wp_parse_url( PushFeedback_Settings::site_url(), PHP_URL_HOST );
			echo '<div class="notice notice-success is-dismissible"><p>';
			/* translators: %s: site host name. */
			echo esc_html( sprintf( __( 'Updated — feedback from %s is now accepted.', 'pushfeedback' ), $host ? $host : PushFeedback_Settings::site_url() ) );
			echo '</p></div>';
		} elseif ( 'siteurl_forbidden' === $notice ) {
			$detail = get_transient( 'pushfeedback_siteurl_error' );
			delete_transient( 'pushfeedback_siteurl_error' );
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'The site URL was not updated: your API key is read-only, and changing the URL needs a key with the read and write scope.', 'pushfeedback' );
			if ( is_string( $detail ) && '' !== $detail ) {
				echo ' ' . esc_html( $detail );
			}
			echo ' <a href="' . esc_url( trailingslashit( PUSHFEEDBACK_API_BASE ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Manage API keys in your dashboard', 'pushfeedback' ) . '</a></p></div>';
		} elseif ( 'siteurl_unauthorized' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The site URL was not updated because your API key was not accepted. Reconnect or paste a new key on the Feedback page.', 'pushfeedback' );
			echo ' <a href="' . esc_url( self::feedback_url() ) . '">' . esc_html__( 'Fix the API key', 'pushfeedback' ) . '</a></p></div>';
		} elseif ( 'siteurl_invalid' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The site URL was not updated. Enter a full URL, like https://example.com.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'notifications_updated' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Notification settings saved.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'notifications_invalid' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Notification settings were not saved. Check that every recipient is a valid email address.', 'pushfeedback' ) . '</p></div>';
		} elseif ( 'notifications_forbidden' === $notice ) {
			$detail = get_transient( 'pushfeedback_notify_error' );
			delete_transient( 'pushfeedback_notify_error' );
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'Notification settings were not saved.', 'pushfeedback' );
			if ( is_string( $detail ) && '' !== $detail ) {
				echo ' ' . esc_html( $detail );
			}
			echo ' <a href="' . esc_url( PushFeedback_Settings::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'See plans', 'pushfeedback' ) . '</a></p></div>';
		} elseif ( 'notifications_unauthorized' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Notification settings were not saved because your API key was not accepted. Reconnect or paste a new key on the Feedback page.', 'pushfeedback' );
			echo ' <a href="' . esc_url( self::feedback_url() ) . '">' . esc_html__( 'Fix the API key', 'pushfeedback' ) . '</a></p></div>';
		}

		if ( self::$project_missing ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The connected project no longer exists on PushFeedback. Reconnect to keep collecting feedback.', 'pushfeedback' ) . '</p></div>';
		}

		if ( 'settings' === $context ) {
			self::maybe_render_drift_warning();
		}
	}

	/**
	 * Warn when the WordPress site address no longer matches the project's
	 * stored site URL (feedback submissions are validated against that URL's
	 * hostname), proposing the Site URL edit in the Connect step.
	 */
	private static function maybe_render_drift_warning() {
		if ( ! PushFeedback_Settings::is_connected() ) {
			return;
		}
		$stored = PushFeedback_Settings::site_url();
		if ( '' === $stored ) {
			return;
		}
		$stored_host = strtolower( (string) wp_parse_url( $stored, PHP_URL_HOST ) );
		$home_host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $stored_host || '' === $home_host || $stored_host === $home_host ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Site address mismatch.', 'pushfeedback' ) . '</strong> ';
		/* translators: 1: WordPress site host, 2: project site host. */
		echo esc_html( sprintf( __( 'This site runs on %1$s, but the connected project accepts feedback from %2$s. Update the Site URL in the Connect step below so visitor feedback is not rejected.', 'pushfeedback' ), $home_host, $stored_host ) );
		echo '</p></div>';
	}

	/**
	 * Render the settings page.
	 */
	public static function render_settings_screen() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap pushfeedback-wrap">
			<h1><?php esc_html_e( 'PushFeedback', 'pushfeedback' ); ?></h1>
			<?php
			// This is a top-level menu page, so WordPress does not print
			// settings errors for us the way it does under Settings; without
			// this, a message added while sanitizing (for example the service
			// declining a branding change) would be silently dropped.
			settings_errors( PushFeedback_Settings::OPTION_WIDGET );
			self::render_notices( 'settings' );
			if ( PushFeedback_Settings::is_connected() ) {
				self::render_connected();
			} else {
				self::render_not_connected();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render the feedback page.
	 */
	public static function render_feedback_screen() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap pushfeedback-wrap">
			<h1><?php esc_html_e( 'Feedback', 'pushfeedback' ); ?></h1>
			<?php
			self::render_notices( 'feedback' );
			PushFeedback_Feedback_Page::render_content();
			?>
		</div>
		<?php
	}

	/**
	 * Connect button form (shared by both states and the feedback page's
	 * finish-setup prompt).
	 *
	 * @param string $label   Button label.
	 * @param bool   $primary Whether to render as a plain primary button
	 *                        (true) instead of the hero connect CTA (false is
	 *                        only used on the not-connected settings card).
	 * @param bool   $confirm Whether submitting asks the "replace the current
	 *                        project" confirmation.
	 */
	public static function render_connect_button( $label, $primary = false, $confirm = false ) {
		$classes = $primary ? 'button button-primary' : 'button button-primary button-hero';
		if ( $confirm ) {
			$classes = 'button';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank" <?php echo $confirm ? 'class="pushfeedback-reconnect-form"' : ''; ?> style="display:inline;">
			<input type="hidden" name="action" value="pushfeedback_connect" />
			<?php wp_nonce_field( 'pushfeedback_connect' ); ?>
			<button type="submit" class="<?php echo esc_attr( $classes ); ?> pushfeedback-connect-btn"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Numbered step header used by the guided settings flow.
	 *
	 * @param string $num   Step number.
	 * @param string $title Step title.
	 * @param string $desc  One-line description.
	 */
	private static function step_header( $num, $title, $desc ) {
		?>
		<div class="pushfeedback-step-header">
			<span class="pushfeedback-step-num" aria-hidden="true"><?php echo esc_html( $num ); ?></span>
			<div>
				<h2><?php echo esc_html( $title ); ?></h2>
				<p class="description"><?php echo esc_html( $desc ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Value to show in a select or color picker: stored '' means "widget
	 * default", so display the widget's own default value. Saving that
	 * explicit value produces identical front-end output (defaults are never
	 * emitted), so existing installs are unaffected.
	 *
	 * @param array  $settings Widget settings.
	 * @param string $key      Field key.
	 * @return string
	 */
	private static function display_value( $settings, $key ) {
		if ( '' !== $settings[ $key ] ) {
			return $settings[ $key ];
		}
		$widget = PushFeedback_Settings::widget_defaults();
		return isset( $widget[ $key ] ) ? $widget[ $key ] : '';
	}

	/**
	 * Live preview panel. The iframe document is built client-side from the
	 * locally vendored widget bundle (no external hosts beyond what the
	 * widget itself loads).
	 */
	private static function render_preview_panel() {
		?>
		<div class="pushfeedback-preview" id="pf-preview-panel">
			<div class="pushfeedback-preview-toolbar">
				<strong><?php esc_html_e( 'Live preview', 'pushfeedback' ); ?></strong>
				<span class="pushfeedback-preview-controls">
					<label>
						<input type="checkbox" id="pf-preview-open-modal" />
						<?php esc_html_e( 'Keep modal open', 'pushfeedback' ); ?>
					</label>
					<label>
						<input type="checkbox" id="pf-preview-dark" />
						<?php esc_html_e( 'Dark page', 'pushfeedback' ); ?>
					</label>
				</span>
			</div>
			<iframe id="pf-preview-frame" title="<?php esc_attr_e( 'Feedback widget preview', 'pushfeedback' ); ?>"></iframe>
			<?php if ( PushFeedback_Settings::is_connected() ) : ?>
				<p class="description pushfeedback-preview-note"><?php esc_html_e( 'The preview is live: feedback sent here lands in your project.', 'pushfeedback' ); ?></p>
			<?php else : ?>
				<p class="description pushfeedback-preview-note"><?php esc_html_e( 'Preview only: sending feedback is disabled until you connect.', 'pushfeedback' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Step 4 "Want more?": dashboard promo card (connected state only).
	 *
	 * All cards link to the dashboard root: deeper paths on
	 * app.pushfeedback.com are team-scoped (/<team>/projects/...) and the
	 * config endpoint does not expose the team slug, so a deep link would
	 * 404. The root redirects a signed-in user to their team dashboard.
	 */
	private static function render_dashboard_card() {
		$dash = trailingslashit( PUSHFEEDBACK_API_BASE );
		?>
		<div class="card pushfeedback-card">
			<?php
			// The Notifications step renders only with an API key, so this
			// card follows 4 or 3 depending on whether it appeared. Numbering
			// it statically skipped a step on sites without a key yet.
			$step = PushFeedback_Settings::has_api_key() ? '5' : '4';
			self::step_header( $step, __( 'Want more?', 'pushfeedback' ), __( 'Everything visitors send lands in your PushFeedback dashboard.', 'pushfeedback' ) );
			?>
			<div class="pushfeedback-dash-grid">
				<?php
				// Dashicons ship with wp-admin, so the icons cost no extra
				// request and match whatever admin scheme the site uses.
				$dash_cards = array(
					array(
						'icon'  => 'dashicons-feedback',
						'title' => __( 'Manage feedback', 'pushfeedback' ),
						'desc'  => __( 'View, triage and reply to entries.', 'pushfeedback' ),
					),
					array(
						'icon'  => 'dashicons-admin-links',
						'title' => __( 'Integrations', 'pushfeedback' ),
						// Email is set up on this screen, so point here at the
						// destinations the plugin cannot configure itself.
						'desc'  => __( 'Slack, Jira, Microsoft Teams and webhooks.', 'pushfeedback' ),
					),
					array(
						'icon'  => 'dashicons-chart-bar',
						'title' => __( 'AI reports', 'pushfeedback' ),
						'desc'  => __( 'Summaries of what your users are telling you.', 'pushfeedback' ),
					),
				);
				foreach ( $dash_cards as $card ) :
					?>
					<a class="pushfeedback-dash-card" href="<?php echo esc_url( $dash ); ?>" target="_blank" rel="noopener">
						<span class="dashicons <?php echo esc_attr( $card['icon'] ); ?>" aria-hidden="true"></span>
						<strong><?php echo esc_html( $card['title'] ); ?></strong>
						<span class="pushfeedback-dash-desc"><?php echo esc_html( $card['desc'] ); ?></span>
					</a>
				<?php endforeach; ?>
			</div>
			<?php if ( 'free' === PushFeedback_Settings::plan() ) : ?>
				<p class="pushfeedback-dash-upgrade">
					<a class="button button-primary" href="<?php echo esc_url( PushFeedback_Settings::upgrade_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Upgrade now', 'pushfeedback' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Human label for the stored plan slug ('' when unknown).
	 *
	 * @return string
	 */
	/**
	 * One line under the project ID saying what the current plan covers.
	 *
	 * Its own row rather than a clause after the project ID: the two say
	 * unrelated things, and on a narrow screen the plan sentence wrapped into
	 * the ID and read as part of it. Informational only -- nothing here
	 * decides what the plugin will do.
	 */
	private static function render_plan_line() {
		$plan = PushFeedback_Settings::plan();
		?>
		<p class="description pushfeedback-plan-line">
			<?php if ( 'free' === $plan ) : ?>
				<?php esc_html_e( 'On Free, access feedback from the last 30 days. Your first 25 notifications are emailed as feedback arrives, followed by a monthly summary.', 'pushfeedback' ); ?>
				<a href="<?php echo esc_url( PushFeedback_Settings::upgrade_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Upgrade', 'pushfeedback' ); ?></a>
			<?php elseif ( 'professional' === $plan ) : ?>
				<?php esc_html_e( 'Email alerts, integrations, archiving and export are included on this plan.', 'pushfeedback' ); ?>
			<?php elseif ( 'business' === $plan || 'unlimited' === $plan ) : ?>
				<?php esc_html_e( 'Everything is included, across every site and teammate on your team.', 'pushfeedback' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private static function plan_label() {
		$plan = PushFeedback_Settings::plan();
		if ( 'free' === $plan ) {
			return __( 'Free plan', 'pushfeedback' );
		}
		if ( 'professional' === $plan ) {
			return __( 'Professional plan', 'pushfeedback' );
		}
		if ( 'business' === $plan || 'unlimited' === $plan ) {
			return __( 'Unlimited plan', 'pushfeedback' );
		}
		return '';
	}

	/**
	 * Not-connected state: connect card beside a preview of the widget with
	 * the plugin defaults.
	 */
	private static function render_not_connected() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-state flags only.
		$manual_open  = isset( $_GET['pf_manual'] );
		$notice       = isset( $_GET['pf_notice'] ) ? sanitize_key( wp_unslash( $_GET['pf_notice'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$invalid_id = 'invalid_id' === $notice;
		?>
		<div class="pushfeedback-columns">
			<div class="card pushfeedback-card">
				<h2><?php esc_html_e( 'Collect feedback without leaving your site', 'pushfeedback' ); ?></h2>
				<p><?php esc_html_e( 'Your visitors get a feedback button with screenshots and annotations. You get every entry in one dashboard.', 'pushfeedback' ); ?></p>
				<?php self::render_connect_button( __( 'Connect to PushFeedback', 'pushfeedback' ) ); ?>
				<p class="description"><?php esc_html_e( 'Free plan: unlimited feedback, no credit card required.', 'pushfeedback' ); ?></p>

				<p>
					<a href="#" id="pushfeedback-manual-toggle" aria-expanded="<?php echo $manual_open ? 'true' : 'false'; ?>">
						<?php esc_html_e( 'I already have a project ID', 'pushfeedback' ); ?>
					</a>
				</p>
				<div id="pushfeedback-manual-connect" <?php echo $manual_open ? '' : 'style="display:none;"'; ?>>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="pushfeedback_manual_connect" />
						<?php wp_nonce_field( 'pushfeedback_manual_connect' ); ?>
						<label for="pushfeedback_project_id"><strong><?php esc_html_e( 'Project ID', 'pushfeedback' ); ?></strong></label><br />
						<input type="text" id="pushfeedback_project_id" name="pushfeedback_project_id" class="regular-text code" value="" />
						<button type="submit" class="button"><?php esc_html_e( 'Connect', 'pushfeedback' ); ?></button>
						<?php if ( $invalid_id ) : ?>
							<p class="pushfeedback-inline-error" style="color:#d63638;">
								<?php esc_html_e( 'We couldn\'t find this project ID in PushFeedback.', 'pushfeedback' ); ?>
								<a href="<?php echo esc_url( PUSHFEEDBACK_API_BASE ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Check it in your dashboard → project settings.', 'pushfeedback' ); ?></a>
							</p>
						<?php endif; ?>
					</form>
				</div>
			</div>
			<?php self::render_preview_panel(); ?>
		</div>
		<?php
	}

	/**
	 * Connected state: guided three-step flow with a live preview.
	 */
	private static function render_connected() {
		$settings   = PushFeedback_Settings::get_widget_settings();
		$key        = PushFeedback_Settings::project_key();
		$plan_label = self::plan_label();
		?>
		<div class="card pushfeedback-card">
			<?php self::step_header( '1', __( 'Connect', 'pushfeedback' ), __( 'This site is linked to your PushFeedback project.', 'pushfeedback' ) ); ?>
			<div class="pushfeedback-connection">
				<p class="pushfeedback-project-line">
					<span class="pushfeedback-project-name"><?php echo esc_html( PushFeedback_Settings::project_name() ); ?></span>
					<span class="pushfeedback-chip"><?php esc_html_e( 'Connected', 'pushfeedback' ); ?></span>
					<?php if ( '' !== $plan_label ) : ?>
						<span class="pushfeedback-plan-chip"><?php echo esc_html( $plan_label ); ?></span>
					<?php endif; ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'Project ID:', 'pushfeedback' ); ?> <code><?php echo esc_html( self::mask_key( $key ) ); ?></code>
				</p>
				<?php self::render_plan_line(); ?>
				<?php self::render_site_url_row(); ?>
				<div class="pushfeedback-connection-actions">
					<a href="<?php echo esc_url( trailingslashit( PUSHFEEDBACK_API_BASE ) ); ?>" class="button" target="_blank" rel="noopener"><?php esc_html_e( 'Open dashboard', 'pushfeedback' ); ?></a>
					<?php self::render_connect_button( __( 'Reconnect', 'pushfeedback' ), false, true ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="pushfeedback-disconnect-form" style="display:inline;">
						<input type="hidden" name="action" value="pushfeedback_disconnect" />
						<?php wp_nonce_field( 'pushfeedback_disconnect' ); ?>
						<button type="submit" class="button-link-delete button"><?php esc_html_e( 'Disconnect', 'pushfeedback' ); ?></button>
					</form>
				</div>
			</div>
		</div>

		<form method="post" action="options.php" class="pushfeedback-settings-form">
			<?php settings_fields( 'pushfeedback_settings' ); ?>

			<div class="card pushfeedback-card pushfeedback-card--wide">
				<?php self::step_header( '2', __( 'Customize', 'pushfeedback' ), __( 'Make the widget yours. Every change shows up in the preview instantly.', 'pushfeedback' ) ); ?>
				<div class="pushfeedback-customize-layout">
					<div class="pushfeedback-fields">
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="pf-button-text"><?php esc_html_e( 'Button text', 'pushfeedback' ); ?></label></th>
								<td><input type="text" id="pf-button-text" class="regular-text" name="<?php self::name( 'button_text' ); ?>" value="<?php echo esc_attr( $settings['button_text'] ); ?>" placeholder="<?php esc_attr_e( 'Feedback', 'pushfeedback' ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="pf-button-style"><?php esc_html_e( 'Button style', 'pushfeedback' ); ?></label></th>
								<td>
									<select id="pf-button-style" name="<?php self::name( 'button_style' ); ?>">
										<option value="dark" <?php selected( self::display_value( $settings, 'button_style' ), 'dark' ); ?>><?php esc_html_e( 'Dark', 'pushfeedback' ); ?></option>
										<option value="light" <?php selected( self::display_value( $settings, 'button_style' ), 'light' ); ?>><?php esc_html_e( 'Light', 'pushfeedback' ); ?></option>
										<option value="default" <?php selected( self::display_value( $settings, 'button_style' ), 'default' ); ?>><?php esc_html_e( 'Plain link', 'pushfeedback' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="pf-button-position"><?php esc_html_e( 'Button position', 'pushfeedback' ); ?></label></th>
								<td>
									<select id="pf-button-position" name="<?php self::name( 'button_position' ); ?>">
										<option value="center-right" <?php selected( self::display_value( $settings, 'button_position' ), 'center-right' ); ?>><?php esc_html_e( 'Right edge (tab)', 'pushfeedback' ); ?></option>
										<option value="center-left" <?php selected( self::display_value( $settings, 'button_position' ), 'center-left' ); ?>><?php esc_html_e( 'Left edge (tab)', 'pushfeedback' ); ?></option>
										<option value="bottom-right" <?php selected( self::display_value( $settings, 'button_position' ), 'bottom-right' ); ?>><?php esc_html_e( 'Bottom right', 'pushfeedback' ); ?></option>
										<option value="bottom-left" <?php selected( self::display_value( $settings, 'button_position' ), 'bottom-left' ); ?>><?php esc_html_e( 'Bottom left', 'pushfeedback' ); ?></option>
										<option value="top-right" <?php selected( self::display_value( $settings, 'button_position' ), 'top-right' ); ?>><?php esc_html_e( 'Top right', 'pushfeedback' ); ?></option>
										<option value="top-left" <?php selected( self::display_value( $settings, 'button_position' ), 'top-left' ); ?>><?php esc_html_e( 'Top left', 'pushfeedback' ); ?></option>
										<option value="default" <?php selected( self::display_value( $settings, 'button_position' ), 'default' ); ?>><?php esc_html_e( 'Inline (where embedded)', 'pushfeedback' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="pf-modal-position"><?php esc_html_e( 'Modal position', 'pushfeedback' ); ?></label></th>
								<td>
									<select id="pf-modal-position" name="<?php self::name( 'modal_position' ); ?>">
										<?php
										$positions = array(
											'sidebar-right' => __( 'Sidebar right', 'pushfeedback' ),
											'sidebar-left'  => __( 'Sidebar left', 'pushfeedback' ),
											'center'        => __( 'Center', 'pushfeedback' ),
											'center-right'  => __( 'Center right', 'pushfeedback' ),
											'center-left'   => __( 'Center left', 'pushfeedback' ),
											'top-right'     => __( 'Top right', 'pushfeedback' ),
											'top-left'      => __( 'Top left', 'pushfeedback' ),
											'bottom-right'  => __( 'Bottom right', 'pushfeedback' ),
											'bottom-left'   => __( 'Bottom left', 'pushfeedback' ),
										);
										foreach ( $positions as $value => $label ) :
											?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( self::display_value( $settings, 'modal_position' ), $value ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="pf-primary-color"><?php esc_html_e( 'Primary color', 'pushfeedback' ); ?></label></th>
								<td><input type="text" id="pf-primary-color" class="pushfeedback-color" name="<?php self::name( 'primary_color' ); ?>" value="<?php echo esc_attr( self::display_value( $settings, 'primary_color' ) ); ?>" data-default-color="#0070F4" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="pf-rating-mode"><?php esc_html_e( 'Rating', 'pushfeedback' ); ?></label></th>
								<td>
									<select id="pf-rating-mode" name="<?php self::name( 'rating_mode' ); ?>">
										<option value="thumbs" <?php selected( self::display_value( $settings, 'rating_mode' ), 'thumbs' ); ?>><?php esc_html_e( 'Thumbs up / down', 'pushfeedback' ); ?></option>
										<option value="stars" <?php selected( self::display_value( $settings, 'rating_mode' ), 'stars' ); ?>><?php esc_html_e( 'Stars', 'pushfeedback' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Screenshots', 'pushfeedback' ); ?></th>
								<td>
									<label>
										<input type="checkbox" id="pf-screenshots-enabled" name="<?php self::name( 'screenshots_enabled' ); ?>" value="1" <?php checked( $settings['screenshots_enabled'], '1' ); ?> />
										<?php esc_html_e( 'Let visitors attach annotated screenshots', 'pushfeedback' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="pf-email-mode"><?php esc_html_e( 'Ask for email', 'pushfeedback' ); ?></label></th>
								<td>
									<select id="pf-email-mode" name="<?php self::name( 'email_mode' ); ?>">
										<option value="off" <?php selected( $settings['email_mode'], 'off' ); ?>><?php esc_html_e( 'Off', 'pushfeedback' ); ?></option>
										<option value="optional" <?php selected( $settings['email_mode'], 'optional' ); ?>><?php esc_html_e( 'Optional', 'pushfeedback' ); ?></option>
										<option value="required" <?php selected( $settings['email_mode'], 'required' ); ?>><?php esc_html_e( 'Required', 'pushfeedback' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Branding', 'pushfeedback' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php self::name( 'show_branding' ); ?>" value="1" <?php checked( $settings['show_branding'], '1' ); ?> />
										<?php esc_html_e( 'Show a "Powered by PushFeedback" link in the widget', 'pushfeedback' ); ?>
									</label>
								</td>
							</tr>
						</table>

						<details class="pushfeedback-advanced">
							<summary><?php esc_html_e( 'Appearance', 'pushfeedback' ); ?> <span class="description"><?php esc_html_e( 'more colors, fonts, border radius', 'pushfeedback' ); ?></span></summary>
							<table class="form-table" role="presentation">
								<tr>
									<th scope="row"><label for="pf-secondary-color"><?php esc_html_e( 'Secondary color', 'pushfeedback' ); ?></label></th>
									<td><input type="text" id="pf-secondary-color" class="pushfeedback-color" name="<?php self::name( 'secondary_color' ); ?>" value="<?php echo esc_attr( self::display_value( $settings, 'secondary_color' ) ); ?>" data-default-color="#f1f3f4" /></td>
								</tr>
								<tr>
									<th scope="row"><label for="pf-text-color"><?php esc_html_e( 'Text color', 'pushfeedback' ); ?></label></th>
									<td><input type="text" id="pf-text-color" class="pushfeedback-color" name="<?php self::name( 'text_color' ); ?>" value="<?php echo esc_attr( self::display_value( $settings, 'text_color' ) ); ?>" data-default-color="#5f6368" /></td>
								</tr>
								<tr>
									<th scope="row"><label for="pf-highlight-color"><?php esc_html_e( 'Highlight color (stars)', 'pushfeedback' ); ?></label></th>
									<td><input type="text" id="pf-highlight-color" class="pushfeedback-color" name="<?php self::name( 'highlight_color' ); ?>" value="<?php echo esc_attr( self::display_value( $settings, 'highlight_color' ) ); ?>" data-default-color="#ffb422" /></td>
								</tr>
								<tr>
									<th scope="row"><label for="pf-border-radius"><?php esc_html_e( 'Button border radius (px)', 'pushfeedback' ); ?></label></th>
									<td><input type="number" min="0" max="50" id="pf-border-radius" class="small-text" name="<?php self::name( 'button_border_radius' ); ?>" value="<?php echo esc_attr( $settings['button_border_radius'] ); ?>" placeholder="20" /></td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Use theme font', 'pushfeedback' ); ?></th>
									<td>
										<label>
											<input type="checkbox" id="pf-use-theme-font" name="<?php self::name( 'use_theme_font' ); ?>" value="1" <?php checked( $settings['use_theme_font'], '1' ); ?> />
											<?php esc_html_e( 'Inherit your theme\'s font instead of the widget default', 'pushfeedback' ); ?>
										</label>
									</td>
								</tr>
							</table>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to the styling documentation. */
									esc_html__( 'Need more control? The widget supports CSS custom properties for every color, size and radius. See %s.', 'pushfeedback' ),
									'<a href="https://docs.pushfeedback.com/customization/styles" target="_blank" rel="noopener">' . esc_html__( 'the styling docs', 'pushfeedback' ) . '</a>'
								);
								?>
							</p>
						</details>

						<details class="pushfeedback-advanced">
							<summary><?php esc_html_e( 'Behavior', 'pushfeedback' ); ?> <span class="description"><?php esc_html_e( 'visibility, mobile, closing', 'pushfeedback' ); ?></span></summary>
							<table class="form-table" role="presentation">
								<?php
								$layout_checkboxes = array(
									'hide_mobile'         => __( 'Hide on mobile', 'pushfeedback' ),
									'hide_icon'           => __( 'Hide button icon', 'pushfeedback' ),
									'hide_rating'         => __( 'Hide rating', 'pushfeedback' ),
									'privacy_checkbox'    => __( 'Show privacy checkbox', 'pushfeedback' ),
									'click_outside_close' => __( 'Click outside closes the modal', 'pushfeedback' ),
									'history_close'       => __( 'Back button closes the modal', 'pushfeedback' ),
									'screenshot_positioning' => __( 'Let visitors scroll before screenshots from inline buttons', 'pushfeedback' ),
								);
								foreach ( $layout_checkboxes as $field => $label ) :
									$field_id = 'pf-' . str_replace( '_', '-', $field );
									?>
									<tr>
										<th scope="row"><?php echo esc_html( $label ); ?></th>
										<td>
											<?php
											// The row heading is plain text in a presentation
											// table, so it names nothing. Repeat it in the
											// label, or a screen reader announces six
											// identical "Enabled" checkboxes.
											?>
											<label for="<?php echo esc_attr( $field_id ); ?>">
												<input type="checkbox" id="<?php echo esc_attr( $field_id ); ?>" name="<?php self::name( $field ); ?>" value="1" <?php checked( $settings[ $field ], '1' ); ?> />
												<?php echo esc_html( $label ); ?>
											</label>
										</td>
									</tr>
								<?php endforeach; ?>
							</table>
						</details>

						<details class="pushfeedback-advanced">
							<summary><?php esc_html_e( 'Text', 'pushfeedback' ); ?> <span class="description"><?php esc_html_e( 'every label, placeholder and message', 'pushfeedback' ); ?></span></summary>
							<table class="form-table" role="presentation">
								<?php
								$text_labels = self::text_field_labels();
								foreach ( PushFeedback_Settings::text_fields() as $field => $meta ) :
									$label = isset( $text_labels[ $field ] ) ? $text_labels[ $field ] : $meta[0];
									?>
									<tr>
										<th scope="row"><label for="pf-text-<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $label ); ?></label></th>
										<td><input type="text" id="pf-text-<?php echo esc_attr( $field ); ?>" class="large-text pushfeedback-text-field" data-pf-attr="<?php echo esc_attr( $meta[0] ); ?>" name="<?php self::name( $field ); ?>" value="<?php echo esc_attr( $settings[ $field ] ); ?>" placeholder="<?php echo esc_attr( $meta[1] ); ?>" /></td>
									</tr>
								<?php endforeach; ?>
							</table>
						</details>
					</div>

					<?php self::render_preview_panel(); ?>
				</div>
			</div>

			<div class="card pushfeedback-card">
				<?php self::step_header( '3', __( 'Where it shows', 'pushfeedback' ), __( 'Choose the pages that get the floating button.', 'pushfeedback' ) ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Floating button', 'pushfeedback' ); ?></th>
						<td>
							<label>
								<input type="checkbox" id="pf-floating-enabled" name="<?php self::name( 'floating_enabled' ); ?>" value="1" <?php checked( $settings['floating_enabled'], '1' ); ?> />
								<?php esc_html_e( 'Show the feedback button on the site front end', 'pushfeedback' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pf-include-urls"><?php esc_html_e( 'Only show on URLs containing', 'pushfeedback' ); ?></label></th>
						<td><textarea id="pf-include-urls" rows="3" class="large-text code" name="<?php self::name( 'include_urls' ); ?>" placeholder="/docs/"><?php echo esc_textarea( $settings['include_urls'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One URL fragment per line. A page matches when its URL contains the fragment. Leave empty to show everywhere.', 'pushfeedback' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="pf-exclude-urls"><?php esc_html_e( 'Never show on URLs containing', 'pushfeedback' ); ?></label></th>
						<td><textarea id="pf-exclude-urls" rows="3" class="large-text code" name="<?php self::name( 'exclude_urls' ); ?>" placeholder="/checkout/"><?php echo esc_textarea( $settings['exclude_urls'] ); ?></textarea></td>
					</tr>
				</table>
			</div>

			<?php submit_button(); ?>
		</form>

		<?php self::render_notifications_card(); ?>
		<?php self::render_dashboard_card(); ?>
		<?php
	}

	/**
	 * Editable "Site URL" row in the Connect step card. Shows the connected
	 * project's URL; saving PATCHes the API (needs a key with the read_write
	 * scope, which the connect exchange provides).
	 */
	private static function render_site_url_row() {
		$stored   = PushFeedback_Settings::site_url();
		$editable = PushFeedback_Settings::has_api_key();
		?>
		<div class="pushfeedback-siteurl-row">
			<span class="description"><?php esc_html_e( 'Site URL:', 'pushfeedback' ); ?></span>
			<span id="pf-siteurl-display">
				<?php if ( '' !== $stored ) : ?>
					<code><?php echo esc_html( $stored ); ?></code>
				<?php else : ?>
					<em class="description"><?php esc_html_e( 'not synced yet', 'pushfeedback' ); ?></em>
				<?php endif; ?>
			</span>
			<?php if ( $editable ) : ?>
				<button type="button" class="button-link" id="pf-siteurl-edit"><?php esc_html_e( 'Edit', 'pushfeedback' ); ?></button>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="pf-siteurl-form" style="display:none;">
					<input type="hidden" name="action" value="pushfeedback_update_site_url" />
					<?php wp_nonce_field( 'pushfeedback_update_site_url' ); ?>
					<label class="screen-reader-text" for="pf-siteurl-input"><?php esc_html_e( 'Site URL', 'pushfeedback' ); ?></label>
					<input type="url" id="pf-siteurl-input" name="pushfeedback_site_url_input" class="regular-text code" required placeholder="https://example.com" value="<?php echo esc_attr( '' !== $stored ? $stored : home_url() ); ?>" />
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'pushfeedback' ); ?></button>
					<button type="button" class="button" id="pf-siteurl-cancel"><?php esc_html_e( 'Cancel', 'pushfeedback' ); ?></button>
					<span class="pf-siteurl-error" style="display:none;"></span>
				</form>
				<p class="description pf-siteurl-help" style="display:none;"><?php esc_html_e( 'Feedback is only accepted from this URL\'s domain. Point it at this site if you have moved domains.', 'pushfeedback' ); ?></p>
			<?php else : ?>
				<span class="description"><?php esc_html_e( '(finish setup on the Feedback page to edit)', 'pushfeedback' ); ?></span>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Notifications step: who gets emailed, and an on/off switch.
	 *
	 * Its own card rather than a section inside the widget settings form:
	 * recipients live on the server, so this posts to admin-post.php and
	 * PATCHes the API, and a form cannot be nested inside the options.php
	 * form the Appearance/Behavior/Text sections belong to. The plugin holds
	 * no plan logic: the allowance and whether it has run out are read from
	 * the API on the Feedback page, and the link out covers the rest.
	 */
	private static function render_notifications_card() {
		if ( ! PushFeedback_Settings::has_api_key() ) {
			return;
		}
		$state      = PushFeedback_Settings::notification_settings();
		$recipients = isset( $state['emails'] ) ? $state['emails'] : array();
		$enabled    = ! empty( $state['enabled'] );
		$known      = ! empty( $state['known'] );
		?>
		<div class="card pushfeedback-card">
			<?php self::step_header( '4', __( 'Notifications', 'pushfeedback' ), __( 'Get an email as soon as someone sends feedback.', 'pushfeedback' ) ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="pf-notifications-form">
				<input type="hidden" name="action" value="pushfeedback_update_notifications" />
				<?php wp_nonce_field( 'pushfeedback_update_notifications' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Email notifications', 'pushfeedback' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="pushfeedback_notifications_enabled" value="1" <?php checked( $enabled ); ?> />
								<?php esc_html_e( 'Email me when feedback arrives', 'pushfeedback' ); ?>
							</label>
							<?php if ( ! $known ) : ?>
								<p class="description"><?php esc_html_e( 'Not loaded from PushFeedback yet. Saving here sets it for the project.', 'pushfeedback' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pf-notification-email"><?php esc_html_e( 'Send to', 'pushfeedback' ); ?></label></th>
						<td>
							<?php
							// One field, identical on every plan. Further addresses are
							// added in PushFeedback, which keeps every rule about how
							// many there may be out of the plugin entirely.
							$first = isset( $recipients[0] ) ? $recipients[0] : '';
							$extra = count( $recipients ) > 1 ? count( $recipients ) - 1 : 0;
							?>
							<input type="email" id="pf-notification-email" name="pushfeedback_notification_email" class="regular-text" value="<?php echo esc_attr( $first ); ?>" placeholder="you@example.com" />
							<p class="description">
								<?php if ( $extra > 0 ) : ?>
									<?php
									printf(
										/* translators: %d: how many further addresses are set in PushFeedback. */
										esc_html( _n( '%d more address also receives these emails.', '%d more addresses also receive these emails.', $extra, 'pushfeedback' ) ),
										(int) $extra
									);
									?>
								<?php else : ?>
									<?php esc_html_e( 'Leave empty to stop sending. To email more people, add them in PushFeedback.', 'pushfeedback' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
				</table>
				<?php if ( 'free' === PushFeedback_Settings::plan() ) : ?>
					<p class="description">
						<?php esc_html_e( 'The free plan emails your first 25 notifications as feedback arrives. After that, feedback keeps arriving and PushFeedback sends a monthly summary instead.', 'pushfeedback' ); ?>
						<a href="<?php echo esc_url( PushFeedback_Settings::notifications_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Send to more addresses in PushFeedback', 'pushfeedback' ); ?></a>
					</p>
				<?php endif; ?>
				<?php submit_button( __( 'Save notifications', 'pushfeedback' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Save the notification recipients and the on/off switch through the API.
	 *
	 * Neither is plan-gated: turning notifications off is always allowed, and
	 * because the allowance counts emails actually sent, switching them off
	 * preserves whatever is left of it.
	 */
	public static function handle_update_notifications() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pushfeedback' ) );
		}
		check_admin_referer( 'pushfeedback_update_notifications' );

		if ( ! PushFeedback_Settings::has_api_key() ) {
			self::redirect_to( self::settings_url(), array( 'pf_notice' => 'notifications_unauthorized' ) );
		}

		$raw     = isset( $_POST['pushfeedback_notification_email'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pushfeedback_notification_email'] ) ) ) : '';
		$enabled = ! empty( $_POST['pushfeedback_notifications_enabled'] );

		if ( '' !== $raw && ! is_email( $raw ) ) {
			self::redirect_to( self::settings_url(), array( 'pf_notice' => 'notifications_invalid' ) );
		}

		// The form edits the first recipient only. Any further addresses were
		// added in PushFeedback, so carry them through untouched: sending just
		// this field would silently delete them.
		$stored = PushFeedback_Settings::notification_settings();
		$rest   = isset( $stored['emails'] ) ? array_slice( (array) $stored['emails'], 1 ) : array();
		$emails = '' === $raw ? $rest : array_merge( array( sanitize_email( $raw ) ), $rest );
		$emails = array_slice( array_values( array_unique( $emails ) ), 0, self::MAX_NOTIFICATION_EMAILS );

		$result = PushFeedback_API::update_project_settings(
			PushFeedback_Settings::api_project(),
			PushFeedback_Settings::api_key(),
			array(
				'notification_emails'   => $emails,
				'notifications_enabled' => $enabled,
			)
		);

		if ( is_wp_error( $result ) ) {
			$code   = $result->get_error_code();
			$notice = 'network_error';
			if ( 'pushfeedback_forbidden' === $code ) {
				// The service declined the change itself -- a plan rule, or a
				// missing scope. Only it knows which, so repeat what it said
				// instead of guessing at a cause here.
				$notice = 'notifications_forbidden';
				set_transient( 'pushfeedback_notify_error', $result->get_error_message(), MINUTE_IN_SECONDS );
			} elseif ( 'pushfeedback_unauthorized' === $code || 'pushfeedback_not_found' === $code ) {
				$notice = 'notifications_unauthorized';
			} elseif ( 'pushfeedback_bad_request' === $code ) {
				$notice = 'notifications_invalid';
			}
			self::redirect_to( self::settings_url(), array( 'pf_notice' => $notice ) );
		}

		// The API echoes what it stored, and that wins. When it echoes nothing
		// (the fields are additive, so an older API accepts the PATCH without
		// returning them) fall back to what was just submitted, so the row
		// never reports "off" for a switch the user has just turned on.
		PushFeedback_Settings::save_notification_settings(
			is_array( $result['notification_emails'] ) ? $result['notification_emails'] : $emails,
			null !== $result['notifications_enabled'] ? $result['notifications_enabled'] : $enabled
		);
		self::redirect_to( self::settings_url(), array( 'pf_notice' => 'notifications_updated' ) );
	}

	/**
	 * Print a settings field name attribute value.
	 *
	 * @param string $key Field key inside the widget settings option.
	 */
	private static function name( $key ) {
		echo esc_attr( PushFeedback_Settings::OPTION_WIDGET . '[' . $key . ']' );
	}

	/**
	 * Human labels for the text fields.
	 *
	 * @return array
	 */
	private static function text_field_labels() {
		return array(
			'modal_title'                            => __( 'Modal title', 'pushfeedback' ),
			'modal_title_success'                    => __( 'Success title', 'pushfeedback' ),
			'success_message'                        => __( 'Success message', 'pushfeedback' ),
			'message_placeholder'                    => __( 'Message placeholder', 'pushfeedback' ),
			'email_placeholder'                      => __( 'Email placeholder', 'pushfeedback' ),
			'rating_placeholder'                     => __( 'Rating label (thumbs)', 'pushfeedback' ),
			'rating_stars_placeholder'               => __( 'Rating label (stars)', 'pushfeedback' ),
			'send_button_text'                       => __( 'Send button', 'pushfeedback' ),
			'footer_text'                            => __( 'Footer text', 'pushfeedback' ),
			'privacy_policy_text'                    => __( 'Privacy policy label', 'pushfeedback' ),
			'screenshot_button_text'                 => __( 'Screenshot button', 'pushfeedback' ),
			'modal_title_error'                      => __( 'Error title', 'pushfeedback' ),
			'error_message'                          => __( 'Error message', 'pushfeedback' ),
			'error_message_4_0_3'                    => __( 'Error message (URL mismatch)', 'pushfeedback' ),
			'error_message_4_0_4'                    => __( 'Error message (project not found)', 'pushfeedback' ),
			'screenshot_attached_text'               => __( 'Screenshot attached', 'pushfeedback' ),
			'screenshot_taking_text'                 => __( 'Taking screenshot', 'pushfeedback' ),
			'screenshot_positioning_text'            => __( 'Screenshot positioning instructions', 'pushfeedback' ),
			'screenshot_positioning_capture_text'    => __( 'Screenshot positioning capture button', 'pushfeedback' ),
			'screenshot_positioning_cancel_text'     => __( 'Screenshot positioning cancel button', 'pushfeedback' ),
			'screenshot_editor_title'                => __( 'Screenshot editor title', 'pushfeedback' ),
			'screenshot_editor_cancel_text'          => __( 'Screenshot editor cancel', 'pushfeedback' ),
			'screenshot_editor_save_text'            => __( 'Screenshot editor save', 'pushfeedback' ),
			'screenshot_edit_text_button_text'       => __( 'Screenshot edit-text button', 'pushfeedback' ),
			'screenshot_edit_text_prompt_text'       => __( 'Screenshot edit-text prompt', 'pushfeedback' ),
			'screenshot_size_label_text'             => __( 'Screenshot size label', 'pushfeedback' ),
			'screenshot_border_label_text'           => __( 'Screenshot border label', 'pushfeedback' ),
			'screenshot_error_general'               => __( 'Screenshot error (general)', 'pushfeedback' ),
			'screenshot_error_permission'            => __( 'Screenshot error (permission)', 'pushfeedback' ),
			'screenshot_error_not_supported'         => __( 'Screenshot error (not supported)', 'pushfeedback' ),
			'screenshot_error_not_found'             => __( 'Screenshot error (not found)', 'pushfeedback' ),
			'screenshot_error_cancelled'             => __( 'Screenshot error (cancelled)', 'pushfeedback' ),
			'screenshot_error_browser_not_supported' => __( 'Screenshot error (browser)', 'pushfeedback' ),
			'screenshot_error_unexpected'            => __( 'Screenshot error (unexpected)', 'pushfeedback' ),
		);
	}
}

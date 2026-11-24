<?php
/**
 * Server-side calls to the PushFeedback API.
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side client for the PushFeedback API (v1).
 *
 * Covers the public project-config endpoint (the same one the widget's
 * fetchData uses), the connect-flow exchange redemption, the authenticated
 * feedback list, and the project settings update. All authenticated calls send
 * "Authorization: Api-Key {key}". The full API key is treated like a
 * password: it is never logged and never echoed into HTML.
 */
class PushFeedback_API {

	/**
	 * Versioned API base for everything the plugin calls.
	 *
	 * @return string
	 */
	private static function api_base() {
		return PUSHFEEDBACK_API_BASE . '/api/v1';
	}

	/**
	 * Default request arguments.
	 *
	 * @param int $timeout Timeout in seconds.
	 * @return array
	 */
	private static function request_args( $timeout = 8 ) {
		return array(
			'timeout'    => $timeout,
			'user-agent' => 'pushfeedback-wordpress/' . PUSHFEEDBACK_VERSION . '; ' . home_url(),
		);
	}

	/**
	 * Verify a project ID against the public config endpoint.
	 *
	 * @param string $project_id Project ID to verify.
	 * @return array|WP_Error {
	 *     @type string $name Project display name (falls back to the ID).
	 *     @type string $plan Plan slug (e.g. 'free'), '' when the endpoint
	 *                        does not return it.
	 * }
	 */
	public static function verify_project( $project_id ) {
		$project_id = trim( (string) $project_id );
		if ( ! self::is_valid_key_format( $project_id ) ) {
			return new WP_Error( 'pushfeedback_invalid_format', __( 'Invalid project ID format.', 'pushfeedback' ) );
		}

		$url      = self::api_base() . '/projects/' . rawurlencode( $project_id ) . '/';
		$response = wp_remote_get( $url, self::request_args() );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'Could not reach PushFeedback. Please try again.', 'pushfeedback' ) );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 404 === $code ) {
			return new WP_Error( 'pushfeedback_not_found', __( 'We couldn\'t find this project ID in PushFeedback.', 'pushfeedback' ) );
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'Could not verify this project with PushFeedback. Please try again.', 'pushfeedback' ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$name = '';
		foreach ( array( 'name', 'project_name', 'title' ) as $field ) {
			if ( ! empty( $data[ $field ] ) && is_string( $data[ $field ] ) ) {
				$name = sanitize_text_field( $data[ $field ] );
				break;
			}
		}
		if ( '' === $name ) {
			$name = $project_id;
		}

		$plan = '';
		if ( isset( $data['plan'] ) && is_string( $data['plan'] ) ) {
			$plan = sanitize_key( $data['plan'] );
		}

		// Tolerant: the config endpoint does not currently expose the project
		// URL, but pick it up if a future API revision adds it.
		$site_url = '';
		foreach ( array( 'url', 'site_url' ) as $field ) {
			if ( ! empty( $data[ $field ] ) && is_string( $data[ $field ] ) ) {
				$candidate = esc_url_raw( $data[ $field ] );
				if ( '' !== $candidate ) {
					$site_url = $candidate;
					break;
				}
			}
		}

		return array(
			'name' => $name,
			'plan' => $plan,
			'url'  => $site_url,
		);
	}

	/**
	 * Redeem the single-use pf_exchange code from the connect callback for an
	 * API key (POST /wordpress/exchange, server-to-server).
	 *
	 * @param string $code Single-use exchange code.
	 * @return array|WP_Error {
	 *     @type string $api_key Full API key (returned by the API exactly once).
	 *     @type string $project Project slug the key is scoped to.
	 * }
	 */
	public static function redeem_exchange_code( $code ) {
		$code = trim( (string) $code );
		if ( '' === $code || strlen( $code ) > 128 ) {
			return new WP_Error( 'pushfeedback_invalid_code', __( 'Invalid exchange code.', 'pushfeedback' ) );
		}

		$args            = self::request_args( 5 );
		$args['headers'] = array( 'Content-Type' => 'application/json' );
		$args['body']    = wp_json_encode( array( 'code' => $code ) );
		$response        = wp_remote_post( PUSHFEEDBACK_API_BASE . '/wordpress/exchange', $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'Could not reach PushFeedback.', 'pushfeedback' ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( 200 !== $status || empty( $data['api_key'] ) || ! is_string( $data['api_key'] ) ) {
			return new WP_Error( 'pushfeedback_exchange_failed', __( 'The connection code could not be redeemed.', 'pushfeedback' ) );
		}

		$project = isset( $data['project'] ) && is_string( $data['project'] ) ? sanitize_text_field( $data['project'] ) : '';

		return array(
			'api_key' => trim( $data['api_key'] ),
			'project' => $project,
		);
	}

	/**
	 * Fetch one page of a project's feedback
	 * (GET /api/v1/projects/{slug}/feedback/?page=N).
	 *
	 * @param string $project Project slug.
	 * @param string $api_key API key.
	 * @param int    $page    1-based page number.
	 * @return array|WP_Error {
	 *     @type int|null $count        Total entries, null when the API omits it.
	 *     @type bool     $next         Whether a next page exists.
	 *     @type bool     $previous     Whether a previous page exists.
	 *     @type array[]  $results      Normalized feedback entries.
	 * }
	 */
	public static function list_feedback( $project, $api_key, $page = 1 ) {
		$url = self::api_base() . '/projects/' . rawurlencode( $project ) . '/feedback/';
		if ( $page > 1 ) {
			$url = add_query_arg( 'page', (int) $page, $url );
		}

		$args            = self::request_args();
		$args['headers'] = array( 'Authorization' => 'Api-Key ' . $api_key );
		$response        = wp_remote_get( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'Could not reach PushFeedback.', 'pushfeedback' ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			return new WP_Error( 'pushfeedback_unauthorized', __( 'The API key was not accepted.', 'pushfeedback' ) );
		}
		if ( 403 === $status ) {
			return new WP_Error( 'pushfeedback_forbidden', __( 'The API key does not allow reading feedback.', 'pushfeedback' ) );
		}
		if ( 404 === $status ) {
			// The list endpoint answers 404 for a page past the end as well as
			// for a project the key cannot see. Past page 1 the paging
			// explanation is the likely one, and it must not be reported as a
			// broken key: entries removed elsewhere shrink the list under a
			// reader who is sitting on the last page.
			if ( $page > 1 ) {
				return new WP_Error( 'pushfeedback_page_out_of_range', __( 'That page of feedback no longer exists.', 'pushfeedback' ) );
			}
			return new WP_Error( 'pushfeedback_not_found', __( 'The API key does not belong to this project.', 'pushfeedback' ) );
		}
		if ( 200 !== $status ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'PushFeedback returned an unexpected response.', 'pushfeedback' ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'PushFeedback returned an unexpected response.', 'pushfeedback' ) );
		}

		// DRF pagination envelope; tolerate a bare list as well.
		$raw_results = array();
		if ( isset( $data['results'] ) && is_array( $data['results'] ) ) {
			$raw_results = $data['results'];
		} elseif ( array_values( $data ) === $data ) {
			$raw_results = $data;
		}

		$results = array();
		foreach ( $raw_results as $item ) {
			if ( is_array( $item ) ) {
				$results[] = self::normalize_feedback_item( $item );
			}
		}

		return array(
			'count'           => isset( $data['count'] ) && is_numeric( $data['count'] ) ? (int) $data['count'] : null,
			'next'            => ! empty( $data['next'] ),
			'previous'        => ! empty( $data['previous'] ),
			// Additive field: the team's per-entry email allowance. Absent on
			// older API versions, which is why the caller must treat a null
			// state as "unknown" and simply say nothing about notifications.
			'notifications'   => self::normalize_notifications( $data ),
			'feedback_access' => self::normalize_feedback_access( $data ),
			'results'         => $results,
		);
	}

	/**
	 * Normalize the additive email_notifications envelope field.
	 *
	 * The limit is deliberately read from the server rather than hardcoded
	 * here: the free allowance is a server-side rule, and a copy in the plugin
	 * would need a plugin release every time it changed.
	 *
	 * @param array $data Decoded list response.
	 * @return array|null array( 'sent' => int, 'limit' => int|null, 'paused' => bool ) or null when absent.
	 */
	private static function normalize_notifications( $data ) {
		if ( ! isset( $data['email_notifications'] ) || ! is_array( $data['email_notifications'] ) ) {
			return null;
		}
		$state = $data['email_notifications'];
		return array(
			'sent'   => isset( $state['sent'] ) && is_numeric( $state['sent'] ) ? max( 0, (int) $state['sent'] ) : 0,
			// null means unlimited, which is not the same as zero.
			'limit'  => isset( $state['limit'] ) && is_numeric( $state['limit'] ) ? max( 0, (int) $state['limit'] ) : null,
			'paused' => ! empty( $state['paused'] ),
		);
	}

	/**
	 * Read the history window and hidden count supplied by PushFeedback.
	 *
	 * The service owns access decisions. Older APIs omit this state, so the
	 * plugin must not infer a restriction from the locally stored plan.
	 *
	 * @param array $data Decoded list response.
	 * @return array|null Server-reported access state, or null when absent.
	 */
	private static function normalize_feedback_access( $data ) {
		if ( ! isset( $data['feedback_access'] ) || ! is_array( $data['feedback_access'] ) ) {
			return null;
		}
		$state = $data['feedback_access'];
		if ( ! array_key_exists( 'history_days', $state ) || ! isset( $state['hidden_count'] ) || ! is_numeric( $state['hidden_count'] ) ) {
			return null;
		}
		if ( null !== $state['history_days'] && ( ! is_numeric( $state['history_days'] ) || (int) $state['history_days'] < 1 ) ) {
			return null;
		}
		return array(
			'history_days' => null === $state['history_days'] ? null : (int) $state['history_days'],
			'hidden_count' => max( 0, (int) $state['hidden_count'] ),
		);
	}

	/**
	 * Update project settings
	 * (PATCH /api/v1/projects/{slug}/settings/).
	 *
	 * @param string $project Project slug.
	 * @param string $api_key API key (requires the project:manage scope).
	 * @param array  $fields  Fields to update: 'url' (string),
	 *                        'notification_emails' (string[]) and
	 *                        'notifications_enabled' (bool).
	 * @return array|WP_Error {
	 *     @type string        $url                   Primary site URL stored by the API.
	 *     @type string        $project               Project slug.
	 *     @type string[]|null $notification_emails   Recipients stored by the API,
	 *                                                null when the response omits them.
	 *     @type bool|null     $notifications_enabled Whether per-entry email is on,
	 *                                                null when the response omits it.
	 * }
	 */
	public static function update_project_settings( $project, $api_key, $fields ) {
		return self::project_settings_request( $project, $api_key, 'PATCH', $fields );
	}

	/**
	 * Read the settings the API has stored for the project.
	 *
	 * The plugin is not the only writer: the same fields can be changed in the
	 * PushFeedback dashboard, so the settings screen has to ask rather than
	 * replay whatever it last sent.
	 *
	 * @param string $project Project slug.
	 * @param string $api_key API key (requires the project:manage scope).
	 * @return array|WP_Error Same shape as update_project_settings().
	 */
	public static function get_project_settings( $project, $api_key ) {
		return self::project_settings_request( $project, $api_key, 'GET', null );
	}

	/**
	 * Shared transport for the project settings endpoint.
	 *
	 * @param string     $project Project slug.
	 * @param string     $api_key API key (requires the project:manage scope).
	 * @param string     $method  HTTP method.
	 * @param array|null $fields  Body for writes, null for reads.
	 * @return array|WP_Error
	 */
	private static function project_settings_request( $project, $api_key, $method, $fields ) {
		$url             = self::api_base() . '/projects/' . rawurlencode( $project ) . '/settings/';
		$args            = self::request_args();
		$args['method']  = $method;
		$args['headers'] = array(
			'Authorization' => 'Api-Key ' . $api_key,
			'Content-Type'  => 'application/json',
		);
		if ( null !== $fields ) {
			$args['body'] = wp_json_encode( $fields );
		}
		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'Could not reach PushFeedback.', 'pushfeedback' ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( 401 === $status ) {
			return new WP_Error( 'pushfeedback_unauthorized', __( 'The API key was not accepted.', 'pushfeedback' ) );
		}
		if ( 403 === $status ) {
			// The API names the missing scope or plan requirement in a JSON
			// error field.
			$message = self::error_message_from_body( $data, __( 'This API key cannot manage project settings.', 'pushfeedback' ) );
			return new WP_Error( 'pushfeedback_forbidden', $message );
		}
		if ( 404 === $status ) {
			return new WP_Error( 'pushfeedback_not_found', __( 'The API key does not belong to this project.', 'pushfeedback' ) );
		}
		if ( 400 === $status ) {
			$message = self::error_message_from_body( $data, __( 'PushFeedback rejected these settings.', 'pushfeedback' ) );
			return new WP_Error( 'pushfeedback_bad_request', $message );
		}
		if ( 200 !== $status ) {
			return new WP_Error( 'pushfeedback_http_error', __( 'PushFeedback returned an unexpected response.', 'pushfeedback' ) );
		}

		// Both notification fields are additive and stay null when the response
		// does not carry them, so the caller can tell "the server said off"
		// apart from "the server said nothing" and keep the two from being
		// cached as the same thing.
		$emails = null;
		if ( isset( $data['notification_emails'] ) && is_array( $data['notification_emails'] ) ) {
			$emails = array();
			foreach ( $data['notification_emails'] as $email ) {
				if ( is_string( $email ) && '' !== trim( $email ) ) {
					$emails[] = sanitize_email( trim( $email ) );
				}
			}
		}

		return array(
			'url'                   => isset( $data['url'] ) && is_string( $data['url'] ) ? esc_url_raw( $data['url'] ) : '',
			'project'               => isset( $data['project'] ) && is_string( $data['project'] ) ? sanitize_text_field( $data['project'] ) : $project,
			'notification_emails'   => $emails,
			'notifications_enabled' => isset( $data['notifications_enabled'] ) ? ! empty( $data['notifications_enabled'] ) : null,
		);
	}

	/**
	 * Pull a human-readable message out of a JSON error body.
	 *
	 * @param array  $data     Decoded response body.
	 * @param string $fallback Message when the body has none.
	 * @return string
	 */
	private static function error_message_from_body( $data, $fallback ) {
		foreach ( array( 'error', 'detail', 'message' ) as $field ) {
			if ( ! empty( $data[ $field ] ) && is_string( $data[ $field ] ) ) {
				return sanitize_text_field( $data[ $field ] );
			}
		}
		return $fallback;
	}

	/**
	 * Normalize one feedback entry from the list API. Tolerant of missing
	 * fields and of the rating arriving as either "rating" (current API) or
	 * "rating_normalized".
	 *
	 * The server only returns entries the current plan allows reading.
	 *
	 * @param array $item Raw entry.
	 * @return array
	 */
	private static function normalize_feedback_item( $item ) {
		$rating = null;
		foreach ( array( 'rating_normalized', 'rating' ) as $field ) {
			if ( isset( $item[ $field ] ) && is_numeric( $item[ $field ] ) ) {
				$rating = (int) $item[ $field ];
				break;
			}
		}

		$screenshot_url = '';
		if ( ! empty( $item['screenshot_url'] ) && is_string( $item['screenshot_url'] ) ) {
			$screenshot_url = esc_url_raw( $item['screenshot_url'] );
		}

		return array(
			// Identifies the entry in the dashboard, for the per-entry link.
			// Additive: an API that omits it just yields no per-entry link.
			'slug'           => isset( $item['slug'] ) && is_string( $item['slug'] ) ? sanitize_key( $item['slug'] ) : '',
			'message'        => isset( $item['message'] ) && is_string( $item['message'] ) ? $item['message'] : '',
			'rating'         => $rating,
			'rating_mode'    => isset( $item['rating_mode'] ) && is_string( $item['rating_mode'] ) ? $item['rating_mode'] : 'stars',
			'url'            => isset( $item['url'] ) && is_string( $item['url'] ) ? $item['url'] : '',
			'email'          => isset( $item['email'] ) && is_string( $item['email'] ) ? $item['email'] : '',
			'status'         => isset( $item['status'] ) && is_string( $item['status'] ) ? sanitize_key( $item['status'] ) : 'new',
			'has_screenshot' => ! empty( $item['has_screenshot'] ),
			'screenshot_url' => $screenshot_url,
			'created_at'     => isset( $item['created_at'] ) && is_string( $item['created_at'] ) ? $item['created_at'] : '',
		);
	}

	/**
	 * Sanity check for a project key format.
	 *
	 * @param string $key Key candidate.
	 * @return bool
	 */
	public static function is_valid_key_format( $key ) {
		return (bool) preg_match( '/^[A-Za-z0-9_-]{4,64}$/', (string) $key );
	}

	/**
	 * Sanity check for an API key format ("prefix.secret" style, but tolerant
	 * of other shapes the dashboard may generate).
	 *
	 * @param string $key Key candidate.
	 * @return bool
	 */
	public static function is_valid_api_key_format( $key ) {
		return (bool) preg_match( '/^[A-Za-z0-9._~-]{16,128}$/', (string) $key );
	}

	/**
	 * Short non-secret identifier for an API key, safe to display and to use
	 * in cache keys: the key prefix (part before the dot) when present, else
	 * a truncated hash.
	 *
	 * @param string $key Full API key.
	 * @return string
	 */
	public static function key_prefix( $key ) {
		$key = (string) $key;
		$dot = strpos( $key, '.' );
		if ( false !== $dot && $dot >= 4 ) {
			return substr( $key, 0, min( $dot, 12 ) );
		}
		return substr( md5( $key ), 0, 8 );
	}
}

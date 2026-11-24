<?php
/**
 * The wp-admin Feedback page: read-only list of the connected project's
 * feedback, consumed from the v1 read API.
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the feedback list (with per-page transient caching) and the
 * finish-setup / recovery states.
 */
class PushFeedback_Feedback_Page {

	/**
	 * Seconds a cached page counts as fresh (no HTTP request).
	 */
	const CACHE_FRESH_SECONDS = 60;

	/**
	 * API page size (DRF pagination, fixed server-side).
	 */
	const PER_PAGE = 25;

	/**
	 * Nonce action for the Refresh button.
	 */
	const REFRESH_ACTION = 'pushfeedback_refresh_feedback';

	/**
	 * Drop the cached copy of the page being viewed, when asked to.
	 *
	 * Runs before the screen renders. Feedback pages are cached for
	 * CACHE_FRESH_SECONDS so that opening the screen does not call the API
	 * every time, which also means an entry sent moments ago is not there yet.
	 * Rather than shorten that window for everyone, let the reader ask.
	 *
	 * Redirects to the clean URL afterwards, so reloading does not refetch and
	 * the nonce is not left sitting in the address bar.
	 */
	public static function maybe_handle_refresh() {
		if ( ! isset( $_GET['pf_refresh'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked immediately below.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( self::REFRESH_ACTION );

		$page = self::current_page();
		if ( PushFeedback_Settings::has_api_key() ) {
			delete_transient(
				PushFeedback_Settings::FEEDBACK_CACHE_PREFIX
				. PushFeedback_Settings::feedback_cache_id( PushFeedback_Settings::api_key(), $page )
			);
		}

		$url = add_query_arg( 'pf_notice', 'refreshed', PushFeedback_Admin::feedback_url() );
		if ( $page > 1 ) {
			$url = add_query_arg( 'pf_page', $page, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Current 1-based list page from the query string.
	 *
	 * @return int
	 */
	public static function current_page() {
		$page = isset( $_GET['pf_page'] ) ? absint( wp_unslash( $_GET['pf_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		return max( 1, $page );
	}

	/**
	 * Fetch one feedback page through the transient cache.
	 *
	 * Fresh cache (younger than CACHE_FRESH_SECONDS) is served without any
	 * HTTP request. The transient itself lives longer so a network failure
	 * can fall back to the last known page.
	 *
	 * @param int $page Page number.
	 * @return array|WP_Error array( 'data' => array, 'stale' => bool ) or the API error.
	 */
	public static function fetch_page( $page ) {
		$api_key = PushFeedback_Settings::api_key();
		$project = PushFeedback_Settings::api_project();

		// Transient name: the prefix constant plus an opaque per-key, per-page
		// id, e.g. pushfeedback_feedback_a1b2c3d4_p2.
		$cache_key = PushFeedback_Settings::FEEDBACK_CACHE_PREFIX . PushFeedback_Settings::feedback_cache_id( $api_key, $page );
		$cached    = get_transient( $cache_key );
		$has_cache = is_array( $cached ) && isset( $cached['fetched_at'], $cached['data'] ) && is_array( $cached['data'] );

		if ( $has_cache && ( time() - (int) $cached['fetched_at'] ) < self::CACHE_FRESH_SECONDS ) {
			return array(
				'data'  => $cached['data'],
				'stale' => false,
			);
		}

		$result = PushFeedback_API::list_feedback( $project, $api_key, $page );

		if ( ! is_wp_error( $result ) ) {
			set_transient(
				$cache_key,
				array(
					'fetched_at' => time(),
					'data'       => $result,
				),
				HOUR_IN_SECONDS
			);
			return array(
				'data'  => $result,
				'stale' => false,
			);
		}

		// Network trouble: serve the last known copy of this page if we have
		// one. Auth errors never fall back — a revoked key must surface.
		if ( 'pushfeedback_http_error' === $result->get_error_code() && $has_cache ) {
			return array(
				'data'  => $cached['data'],
				'stale' => true,
			);
		}

		return $result;
	}

	/**
	 * Render the page body (inside the wrap, after the shared notices).
	 */
	public static function render_content() {
		if ( ! PushFeedback_Settings::is_connected() ) {
			self::render_not_connected();
			return;
		}

		if ( ! PushFeedback_Settings::has_api_key() ) {
			self::render_finish_setup();
			return;
		}

		$page   = self::current_page();
		$result = self::fetch_page( $page );

		// Entries removed elsewhere can shrink the list under a reader sitting
		// past page 1. Fall back to the first page rather than reporting the
		// key as broken, which is what the shared 404 used to look like.
		if ( is_wp_error( $result ) && 'pushfeedback_page_out_of_range' === $result->get_error_code() && $page > 1 ) {
			$page   = 1;
			$result = self::fetch_page( $page );
			if ( ! is_wp_error( $result ) ) {
				echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'That page no longer exists, so this is the first page.', 'pushfeedback' ) . '</p></div>';
			}
		}

		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			if ( 'pushfeedback_unauthorized' === $code || 'pushfeedback_forbidden' === $code ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Your API key was revoked — generate a new one in the dashboard or reconnect.', 'pushfeedback' ) . '</p></div>';
				self::render_finish_setup( true );
				return;
			}
			if ( 'pushfeedback_not_found' === $code ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Your API key does not have access to the connected project. Generate a matching key in the dashboard or reconnect.', 'pushfeedback' ) . '</p></div>';
				self::render_finish_setup( true );
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Could not load feedback from PushFeedback. Please check your connection and reload the page.', 'pushfeedback' ) . '</p></div>';
			return;
		}

		if ( ! empty( $result['stale'] ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'PushFeedback could not be reached, so this list shows the last cached copy and may be out of date.', 'pushfeedback' ) . '</p></div>';
		}

		self::render_list( $result['data'], $page );
	}

	/**
	 * Prompt shown when the plugin is not connected at all.
	 */
	private static function render_not_connected() {
		?>
		<div class="card pushfeedback-card">
			<h2><?php esc_html_e( 'Connect your site first', 'pushfeedback' ); ?></h2>
			<p><?php esc_html_e( 'Feedback from your visitors will appear here once your site is connected to a PushFeedback project.', 'pushfeedback' ); ?></p>
			<a class="button button-primary" href="<?php echo esc_url( PushFeedback_Admin::settings_url() ); ?>"><?php esc_html_e( 'Go to settings', 'pushfeedback' ); ?></a>
		</div>
		<?php
	}

	/**
	 * "Finish setup" prompt: the site is connected but no working API key is
	 * stored. Offers a retry (a fresh connect round trip issues a new
	 * exchange code) and a manual paste field for a dashboard-generated key.
	 *
	 * @param bool $recovery Whether this is key-recovery (revoked/mismatched)
	 *                       rather than first-time setup.
	 */
	private static function render_finish_setup( $recovery = false ) {
		?>
		<div class="card pushfeedback-card">
			<?php if ( $recovery ) : ?>
				<h2><?php esc_html_e( 'Restore access to your feedback', 'pushfeedback' ); ?></h2>
				<p><?php esc_html_e( 'The stored API key no longer works. Reconnect to get a new one automatically, or paste a key from your dashboard.', 'pushfeedback' ); ?></p>
			<?php else : ?>
				<h2><?php esc_html_e( 'One more step to see your feedback here', 'pushfeedback' ); ?></h2>
				<p><?php esc_html_e( 'Your widget is connected and collecting feedback. To also read it inside wp-admin, the plugin needs an API key.', 'pushfeedback' ); ?></p>
			<?php endif; ?>

			<div class="pushfeedback-connection-actions">
				<?php PushFeedback_Admin::render_connect_button( __( 'Retry connection', 'pushfeedback' ), true ); ?>
				<a href="<?php echo esc_url( trailingslashit( PUSHFEEDBACK_API_BASE ) ); ?>" class="button" target="_blank" rel="noopener"><?php esc_html_e( 'Open dashboard', 'pushfeedback' ); ?></a>
			</div>

			<p class="description" style="margin-top:16px;"><?php esc_html_e( 'Already have an API key? Generate one in your dashboard (team settings, API keys) and paste it here:', 'pushfeedback' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="pushfeedback_save_api_key" />
				<?php wp_nonce_field( 'pushfeedback_save_api_key' ); ?>
				<label class="screen-reader-text" for="pushfeedback_api_key_input"><?php esc_html_e( 'API key', 'pushfeedback' ); ?></label>
				<input type="password" id="pushfeedback_api_key_input" name="pushfeedback_api_key_input" class="regular-text code" autocomplete="off" placeholder="<?php esc_attr_e( 'Paste your API key', 'pushfeedback' ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Save key', 'pushfeedback' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the list table, pagination, and usage line.
	 *
	 * @param array $data Normalized list API payload.
	 * @param int   $page Current page.
	 */
	private static function render_list( $data, $page ) {
		$results       = isset( $data['results'] ) && is_array( $data['results'] ) ? $data['results'] : array();
		$count         = isset( $data['count'] ) ? $data['count'] : null;
		$notifications = isset( $data['notifications'] ) && is_array( $data['notifications'] ) ? $data['notifications'] : null;
		$access        = isset( $data['feedback_access'] ) && is_array( $data['feedback_access'] ) ? $data['feedback_access'] : null;

		if ( empty( $results ) && 1 === $page ) {
			if ( is_array( $access ) && $access['hidden_count'] > 0 ) {
				self::render_tablenav( $data, $page, 'top' );
				echo '<div class="card pushfeedback-card pushfeedback-empty-state"><h2>' . esc_html__( 'No feedback in the current window', 'pushfeedback' ) . '</h2><p>' . esc_html__( 'New feedback will appear here as visitors send it. Your older feedback is still saved.', 'pushfeedback' ) . '</p></div>';
			} else {
				self::render_empty_state();
			}
			self::render_history_footer( $access, $notifications );
			return;
		}

		?>
		<?php self::render_tablenav( $data, $page, 'top' ); ?>
		<table class="wp-list-table widefat fixed striped pushfeedback-feedback-table">
			<thead>
				<tr>
					<th scope="col" class="pf-col-rating"><?php esc_html_e( 'Rating', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-message"><?php esc_html_e( 'Message', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-page"><?php esc_html_e( 'Page', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-shot"><?php esc_html_e( 'Screenshot', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-date"><?php esc_html_e( 'Date', 'pushfeedback' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $entry ) : ?>
					<?php // No per-entry deep link is knowable (dashboard paths are team-scoped and the API does not expose the team slug), so rows open the dashboard root. ?>
					<tr>
						<td class="pf-col-rating"><?php self::render_rating( $entry ); ?></td>
						<td class="pf-col-message">
							<span class="pf-message" title="<?php echo esc_attr( $entry['message'] ); ?>">
								<?php
								if ( '' === trim( $entry['message'] ) ) {
									echo '<em class="pf-muted">' . esc_html__( '(no message)', 'pushfeedback' ) . '</em>';
								} else {
									echo esc_html( self::truncate( $entry['message'], 90 ) );
								}
								?>
							</span>
							<?php if ( '' !== $entry['email'] ) : ?>
								<span class="pf-muted pf-email"><?php echo esc_html( $entry['email'] ); ?></span>
							<?php endif; ?>
							<?php if ( 'archived' === $entry['status'] ) : ?>
								<span class="pf-badge-archived"><?php esc_html_e( 'Archived', 'pushfeedback' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="pf-col-page">
							<span title="<?php echo esc_attr( $entry['url'] ); ?>"><?php echo esc_html( self::page_path( $entry['url'] ) ); ?></span>
						</td>
						<td class="pf-col-shot">
							<?php if ( $entry['has_screenshot'] ) : ?>
								<a class="pf-shot-chip" href="<?php echo esc_url( PushFeedback_Settings::entry_url( isset( $entry['slug'] ) ? $entry['slug'] : '' ) ); ?>" target="_blank" rel="noopener" title="<?php esc_attr_e( 'Open this entry in PushFeedback to see the screenshot', 'pushfeedback' ); ?>">
									<span class="dashicons dashicons-camera" aria-hidden="true"></span><?php esc_html_e( 'View', 'pushfeedback' ); ?>
								</a>
							<?php endif; ?>
						</td>
						<td class="pf-col-date"><?php echo esc_html( self::relative_time( $entry['created_at'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php self::render_tablenav( $data, $page, 'bottom' ); ?>
		<?php self::render_history_footer( $access, $notifications ); ?>
		<?php
	}

	/**
	 * Explain saved older feedback after the accessible list and pagination.
	 * Skeletons are decoration only and never contain feedback content.
	 *
	 * @param array|null $access Server-reported feedback access.
	 * @param array|null $notifications Server-reported notification state.
	 */
	private static function render_history_footer( $access, $notifications ) {
		$has_history = is_array( $access ) && null !== $access['history_days'];
		$has_hidden  = $has_history && $access['hidden_count'] > 0;
		$paused      = is_array( $notifications ) && ! empty( $notifications['paused'] );
		if ( ! $has_hidden && ! $paused ) {
			return;
		}
		?>
		<section class="pushfeedback-history-footer<?php echo $has_hidden ? '' : ' pushfeedback-history-footer--compact'; ?>" aria-label="<?php echo esc_attr__( 'Feedback access', 'pushfeedback' ); ?>">
			<?php if ( $has_hidden ) : ?>
				<h2><?php
					/* translators: %s: number of older feedback entries. */
					echo esc_html( sprintf( _n( '%s older feedback entry', '%s older feedback entries', $access['hidden_count'], 'pushfeedback' ), number_format_i18n( $access['hidden_count'] ) ) );
				?></h2>
				<div class="pushfeedback-history-skeletons" aria-hidden="true">
					<div class="pushfeedback-history-skeleton-row"><span></span><span></span><span></span><span></span><span></span></div>
					<div class="pushfeedback-history-skeleton-row"><span></span><span></span><span></span><span></span><span></span></div>
				</div>
			<?php endif; ?>
			<div class="pushfeedback-history-actions">
				<p class="pushfeedback-history-copy">
					<?php if ( $has_hidden ) : ?>
						<?php
						/* translators: %d: number of days of accessible feedback history. */
						printf( esc_html__( 'Free shows feedback from the last %d days.', 'pushfeedback' ), (int) $access['history_days'] );
						?>
					<?php endif; ?>
					<?php if ( $paused ) : ?>
						<span class="pushfeedback-history-email"><?php esc_html_e( 'Email notifications are paused.', 'pushfeedback' ); ?></span>
					<?php endif; ?>
				</p>
				<a class="button" href="<?php echo esc_url( PushFeedback_Settings::upgrade_url() ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $has_hidden ? __( 'Upgrade to view all', 'pushfeedback' ) : __( 'Upgrade to resume', 'pushfeedback' ) ); ?></a>
			</div>
		</section>
		<?php
	}


	/**
	 * Empty state per spec.
	 */
	private static function render_empty_state() {
		?>
		<div class="card pushfeedback-card pushfeedback-empty-state">
			<h2><?php esc_html_e( 'No feedback yet.', 'pushfeedback' ); ?></h2>
			<p><?php esc_html_e( 'Your widget is live — entries appear here as visitors send them.', 'pushfeedback' ); ?></p>
			<a class="button" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See the widget on your site', 'pushfeedback' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Standard WP tablenav pagination mapped to the API pages.
	 *
	 * @param array  $data  List payload (count / next / previous).
	 * @param int    $page  Current page.
	 * @param string $which 'top' or 'bottom'.
	 */
	private static function render_tablenav( $data, $page, $which ) {
		$count       = isset( $data['count'] ) && null !== $data['count'] ? (int) $data['count'] : null;
		$total_pages = null !== $count ? max( 1, (int) ceil( $count / self::PER_PAGE ) ) : null;
		$has_prev    = ! empty( $data['previous'] ) || $page > 1;
		$has_next    = ! empty( $data['next'] );

		// Nothing to page through: the bottom bar would be empty, but the top
		// one still carries the count and the refresh button. ($count can only
		// be null when $total_pages is too, so it needs no separate test.)
		if ( null !== $total_pages && $total_pages <= 1 && ! $has_prev && ! $has_next && 'bottom' === $which ) {
			return;
		}

		$base = PushFeedback_Admin::feedback_url();
		?>
		<div class="tablenav <?php echo esc_attr( $which ); ?>">
			<?php if ( 'top' === $which ) : ?>
				<?php
				// The list is served from a 60-second cache, so an entry sent
				// seconds ago is not visible yet. This drops the cached page
				// for the view being looked at and reloads it.
				$refresh_url = wp_nonce_url(
					add_query_arg(
						array(
							'pf_page'    => $page,
							'pf_refresh' => '1',
						),
						$base
					),
					self::REFRESH_ACTION
				);
				?>
				<div class="pushfeedback-actions">
					<a class="button" href="<?php echo esc_url( $refresh_url ); ?>">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<?php esc_html_e( 'Refresh', 'pushfeedback' ); ?>
					</a>
					<a class="button" href="<?php echo esc_url( trailingslashit( PUSHFEEDBACK_API_BASE ) ); ?>" target="_blank" rel="noopener">
						<span class="dashicons dashicons-external" aria-hidden="true"></span>
						<?php esc_html_e( 'Manage feedback', 'pushfeedback' ); ?>
					</a>
				</div>
			<?php endif; ?>
			<div class="tablenav-pages">
				<?php if ( null !== $count ) : ?>
					<span class="displaying-num">
						<?php
						/* translators: %s: number of feedback entries. */
						echo esc_html( sprintf( _n( '%s entry', '%s entries', $count, 'pushfeedback' ), number_format_i18n( $count ) ) );
						?>
					</span>
				<?php endif; ?>
				<?php if ( $has_prev || $has_next || ( null !== $total_pages && $total_pages > 1 ) ) : ?>
					<span class="pagination-links">
						<?php if ( $has_prev ) : ?>
							<a class="first-page button" href="<?php echo esc_url( $base ); ?>"><span aria-hidden="true">&laquo;</span><span class="screen-reader-text"><?php esc_html_e( 'First page', 'pushfeedback' ); ?></span></a>
							<a class="prev-page button" href="<?php echo esc_url( add_query_arg( 'pf_page', $page - 1, $base ) ); ?>"><span aria-hidden="true">&lsaquo;</span><span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'pushfeedback' ); ?></span></a>
						<?php else : ?>
							<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span>
							<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>
						<?php endif; ?>
						<span class="paging-input">
							<?php
							if ( null !== $total_pages ) {
								/* translators: 1: current page, 2: total pages. */
								echo esc_html( sprintf( __( '%1$s of %2$s', 'pushfeedback' ), number_format_i18n( $page ), number_format_i18n( $total_pages ) ) );
							} else {
								echo esc_html( number_format_i18n( $page ) );
							}
							?>
						</span>
						<?php if ( $has_next ) : ?>
							<a class="next-page button" href="<?php echo esc_url( add_query_arg( 'pf_page', $page + 1, $base ) ); ?>"><span aria-hidden="true">&rsaquo;</span><span class="screen-reader-text"><?php esc_html_e( 'Next page', 'pushfeedback' ); ?></span></a>
							<?php if ( null !== $total_pages ) : ?>
								<a class="last-page button" href="<?php echo esc_url( add_query_arg( 'pf_page', $total_pages, $base ) ); ?>"><span aria-hidden="true">&raquo;</span><span class="screen-reader-text"><?php esc_html_e( 'Last page', 'pushfeedback' ); ?></span></a>
							<?php endif; ?>
						<?php else : ?>
							<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>
							<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>
						<?php endif; ?>
					</span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}


	/**
	 * Rating glyph: thumbs up/down or stars, from rating_mode plus the
	 * normalized rating (thumbs: 5 like, 0 dislike; stars: 1-5; -1 none).
	 *
	 * @param array $entry Normalized entry.
	 */
	private static function render_rating( $entry ) {
		$rating = $entry['rating'];
		if ( null === $rating || -1 === $rating ) {
			echo '<span class="pf-muted" aria-label="' . esc_attr__( 'No rating', 'pushfeedback' ) . '">&ndash;</span>';
			return;
		}

		if ( 'thumbs' === $entry['rating_mode'] ) {
			if ( $rating > 0 ) {
				echo '<span class="pf-rating-thumb pf-rating-thumb--up" title="' . esc_attr__( 'Thumbs up', 'pushfeedback' ) . '"><span class="dashicons dashicons-thumbs-up" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Thumbs up', 'pushfeedback' ) . '</span></span>';
			} else {
				echo '<span class="pf-rating-thumb pf-rating-thumb--down" title="' . esc_attr__( 'Thumbs down', 'pushfeedback' ) . '"><span class="dashicons dashicons-thumbs-down" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Thumbs down', 'pushfeedback' ) . '</span></span>';
			}
			return;
		}

		$filled = max( 0, min( 5, (int) $rating ) );
		/* translators: %d: star rating out of 5. */
		$label = sprintf( __( '%d of 5 stars', 'pushfeedback' ), $filled );
		echo '<span class="pf-rating-stars" title="' . esc_attr( $label ) . '">';
		for ( $i = 1; $i <= 5; $i++ ) {
			echo '<span class="dashicons ' . ( $i <= $filled ? 'dashicons-star-filled' : 'dashicons-star-empty' ) . '" aria-hidden="true"></span>';
		}
		echo '<span class="screen-reader-text">' . esc_html( $label ) . '</span>';
		echo '</span>';
	}

	/**
	 * Multibyte-safe truncation with an ellipsis.
	 *
	 * @param string $text   Text.
	 * @param int    $length Max length in characters.
	 * @return string
	 */
	private static function truncate( $text, $length ) {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );
		if ( mb_strlen( $text ) <= $length ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $length ) ) . '…';
	}

	/**
	 * Path (plus query) of the page the feedback was sent from.
	 *
	 * @param string $url Full page URL.
	 * @return string
	 */
	private static function page_path( $url ) {
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
			return $url;
		}
		$path = $parts['path'];
		if ( ! empty( $parts['query'] ) ) {
			$path .= '?' . $parts['query'];
		}
		return $path;
	}

	/**
	 * Relative time from an ISO 8601 timestamp.
	 *
	 * @param string $iso Timestamp string from the API.
	 * @return string
	 */
	private static function relative_time( $iso ) {
		$time = strtotime( $iso );
		if ( ! $time ) {
			return '';
		}
		$now = time();
		if ( $time > $now ) {
			return __( 'just now', 'pushfeedback' );
		}
		/* translators: %s: human-readable time difference, e.g. "2 hours". */
		return sprintf( __( '%s ago', 'pushfeedback' ), human_time_diff( $time, $now ) );
	}
}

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
	 * Free plan entry limit.
	 */
	const FREE_PLAN_LIMIT = 25;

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
		$results      = isset( $data['results'] ) && is_array( $data['results'] ) ? $data['results'] : array();
		$count        = isset( $data['count'] ) ? $data['count'] : null;
		$locked_count = isset( $data['locked_count'] ) ? max( 0, (int) $data['locked_count'] ) : 0;

		if ( empty( $results ) && 1 === $page ) {
			self::render_empty_state();
			return;
		}

		$dashboard = trailingslashit( PUSHFEEDBACK_API_BASE );
		?>
		<?php self::render_locked_notice( $locked_count ); ?>
		<?php self::render_tablenav( $data, $page, 'top' ); ?>
		<table class="wp-list-table widefat fixed striped pushfeedback-feedback-table">
			<thead>
				<tr>
					<th scope="col" class="pf-col-rating"><?php esc_html_e( 'Rating', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-message"><?php esc_html_e( 'Message', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-page"><?php esc_html_e( 'Page', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-shot"><?php esc_html_e( 'Screenshot', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-status"><?php esc_html_e( 'Status', 'pushfeedback' ); ?></th>
					<th scope="col" class="pf-col-date"><?php esc_html_e( 'Date', 'pushfeedback' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $entry ) : ?>
					<?php $is_locked = ! empty( $entry['locked'] ); // Absent on today's API and on pre-existing cached pages: nothing is locked. ?>
					<?php // No per-entry deep link is knowable (dashboard paths are team-scoped and the API does not expose the team slug), so rows open the dashboard root. For locked rows that is also where the upgrade path lives. ?>
					<tr<?php echo $is_locked ? ' class="pf-row-locked"' : ''; ?> data-href="<?php echo esc_url( $dashboard ); ?>" title="<?php esc_attr_e( 'Open your PushFeedback dashboard', 'pushfeedback' ); ?>">
						<td class="pf-col-rating"><?php if ( $is_locked ) { self::render_lock_icon(); } else { self::render_rating( $entry ); } ?></td>
						<td class="pf-col-message">
							<?php if ( $is_locked ) : ?>
								<span class="pf-locked-bars" aria-hidden="true"><span class="pf-locked-bar"></span><span class="pf-locked-bar pf-locked-bar--short"></span></span>
								<span class="screen-reader-text"><?php esc_html_e( 'Locked entry', 'pushfeedback' ); ?></span>
							<?php else : ?>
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
							<?php endif; ?>
						</td>
						<td class="pf-col-page">
							<span title="<?php echo esc_attr( $entry['url'] ); ?>"><?php echo esc_html( self::page_path( $entry['url'] ) ); ?></span>
						</td>
						<td class="pf-col-shot">
							<?php if ( ! $is_locked && '' !== $entry['screenshot_url'] ) : ?>
								<a class="pf-shot-chip" href="<?php echo esc_url( $entry['screenshot_url'] ); ?>" target="_blank" rel="noopener">
									<span class="dashicons dashicons-camera" aria-hidden="true"></span><?php esc_html_e( 'View', 'pushfeedback' ); ?>
								</a>
							<?php elseif ( ! $is_locked && $entry['has_screenshot'] ) : ?>
								<span class="pf-shot-chip pf-shot-chip--plain"><span class="dashicons dashicons-camera" aria-hidden="true"></span><?php esc_html_e( 'Screenshot', 'pushfeedback' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="pf-col-status">
							<?php if ( 'archived' === $entry['status'] ) : ?>
								<span class="pf-badge-archived"><?php esc_html_e( 'Archived', 'pushfeedback' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="pf-col-date"><?php echo esc_html( self::relative_time( $entry['created_at'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php self::render_tablenav( $data, $page, 'bottom' ); ?>
		<?php self::render_usage_line( $count, $locked_count ); ?>
		<?php
	}

	/**
	 * Notice above the list when the API reports locked entries (free plan,
	 * beyond the readable limit). This is the primary over-limit message; the
	 * bottom usage line only echoes the numbers.
	 *
	 * @param int $locked_count Locked entries reported by the API.
	 */
	private static function render_locked_notice( $locked_count ) {
		if ( $locked_count < 1 ) {
			return;
		}
		?>
		<div class="notice notice-info pushfeedback-locked-notice">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of locked entries, 2: free plan readable entry limit. */
						_n(
							'%1$s entry is locked. The free plan includes %2$s readable entries.',
							'%1$s entries are locked. The free plan includes %2$s readable entries.',
							$locked_count,
							'pushfeedback'
						),
						number_format_i18n( $locked_count ),
						number_format_i18n( self::FREE_PLAN_LIMIT )
					)
				);
				?>
				<a href="<?php echo esc_url( PushFeedback_Settings::upgrade_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See plans', 'pushfeedback' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Lock glyph shown in the rating column of a locked row (the API also
	 * redacts the rating on locked entries, so the lock takes that slot).
	 */
	private static function render_lock_icon() {
		echo '<span class="pf-lock-icon" title="' . esc_attr__( 'Locked entry', 'pushfeedback' ) . '"><span class="dashicons dashicons-lock" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Locked entry', 'pushfeedback' ) . '</span></span>';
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

		if ( null !== $total_pages && $total_pages <= 1 && ! $has_prev && ! $has_next ) {
			if ( 'bottom' === $which || null === $count ) {
				return;
			}
			// Single page: still show the item count on top.
		}

		$base = PushFeedback_Admin::feedback_url();
		?>
		<div class="tablenav <?php echo esc_attr( $which ); ?>">
			<div class="tablenav-pages">
				<?php if ( null !== $count ) : ?>
					<span class="displaying-num">
						<?php
						/* translators: %s: number of feedback entries. */
						echo esc_html( sprintf( _n( '%s item', '%s items', $count, 'pushfeedback' ), number_format_i18n( $count ) ) );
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
	 * Usage line at the bottom: entry count plus a "See plans" link.
	 *
	 * When entries are locked, the notice above the list carries the
	 * over-limit message, so this line only restates the split instead of
	 * repeating the "N of 25" framing.
	 *
	 * @param int|null $count        Total entries, when the API provided it.
	 * @param int      $locked_count Locked entries reported by the API.
	 */
	private static function render_usage_line( $count, $locked_count = 0 ) {
		if ( null === $count ) {
			return;
		}
		echo '<p class="description pushfeedback-usage-line">';
		if ( $locked_count > 0 ) {
			// The server locking entries is authoritative for the plan, even if
			// the locally cached plan slug is stale.
			echo esc_html(
				sprintf(
					/* translators: 1: free plan readable entry limit, 2: number of locked entries. */
					_n(
						'%1$s readable entries on the free plan · %2$s locked.',
						'%1$s readable entries on the free plan · %2$s locked.',
						$locked_count,
						'pushfeedback'
					),
					number_format_i18n( self::FREE_PLAN_LIMIT ),
					number_format_i18n( $locked_count )
				)
			);
		} elseif ( 'free' === PushFeedback_Settings::plan() ) {
			/* translators: 1: entries used, 2: free plan limit. */
			echo esc_html( sprintf( __( '%1$s of %2$s free plan entries used.', 'pushfeedback' ), number_format_i18n( $count ), number_format_i18n( self::FREE_PLAN_LIMIT ) ) );
		} else {
			/* translators: %s: number of feedback entries. */
			echo esc_html( sprintf( _n( '%s entry collected.', '%s entries collected.', $count, 'pushfeedback' ), number_format_i18n( $count ) ) );
		}
		echo ' <a href="' . esc_url( PushFeedback_Settings::upgrade_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'See plans', 'pushfeedback' ) . '</a>';
		echo '</p>';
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

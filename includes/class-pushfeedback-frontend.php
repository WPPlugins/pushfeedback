<?php
/**
 * Front-end asset loading and floating button output.
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the floating feedback button and enqueues the widget bundle.
 */
class PushFeedback_Frontend {

	/**
	 * Whether the generated CSS / JS have been attached to their handles.
	 *
	 * @var bool
	 */
	private static $inline_assets_added = false;

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render_floating_button' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'module_script_tag' ), 10, 3 );
	}

	/**
	 * Mark widget assets as needed and enqueue them (used by the floating
	 * button and by the shortcode, which may run mid-page).
	 */
	public static function ensure_assets() {
		if ( ! wp_script_is( 'pushfeedback-widget', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'pushfeedback-widget' );
		wp_enqueue_script( 'pushfeedback-widget' );
		self::add_inline_assets();
	}

	/**
	 * For logged-in viewers with the admin bar, print a tiny helper that
	 * mirrors each modal's position onto a data attribute.
	 *
	 * The widget appends its modal to <body> as a bare <feedback-modal> with
	 * the position held only as a JS property (Stencil prop, reflect: false),
	 * so CSS alone cannot tell a sidebar modal from a centered one. The
	 * data-pf-modal-position attribute lets admin_bar_css() scope its offset
	 * to sidebar modals only.
	 *
	 * Attached to its own inline-only handle (registered with no src, the
	 * documented way to enqueue inline JS) rather than to the widget handle,
	 * whose tag module_script_tag() rewrites.
	 */
	private static function enqueue_admin_bar_script() {
		$js = '(function(){' .
			'var tag=function(){document.querySelectorAll("feedback-modal").forEach(function(el){' .
				'var p=el.modalPosition;' .
				'if(typeof p==="string"&&p&&el.getAttribute("data-pf-modal-position")!==p){el.setAttribute("data-pf-modal-position",p);}' .
			'});};' .
			'if(window.customElements&&customElements.whenDefined){' .
				'customElements.whenDefined("feedback-modal").then(function(){' .
					'requestAnimationFrame(tag);setTimeout(tag,600);' .
					'new MutationObserver(tag).observe(document.body,{childList:true});' .
				'}).catch(function(){});' .
			'}' .
		'})();';
		wp_register_script( 'pushfeedback-admin-bar', false, array(), PUSHFEEDBACK_VERSION, true );
		wp_enqueue_script( 'pushfeedback-admin-bar' );
		wp_add_inline_script( 'pushfeedback-admin-bar', $js );
	}

	/**
	 * Register the vendored widget bundle.
	 */
	private static function register_assets() {
		$base = PUSHFEEDBACK_PLUGIN_URL . 'assets/vendor/pushfeedback/pushfeedback/';
		wp_register_style(
			'pushfeedback-widget',
			$base . 'pushfeedback.css',
			array(),
			PUSHFEEDBACK_VERSION
		);
		wp_register_script(
			'pushfeedback-widget',
			$base . 'pushfeedback.esm.js',
			array(),
			PUSHFEEDBACK_VERSION,
			true
		);
	}

	/**
	 * Enqueue on normal page loads when the floating button will render.
	 */
	public static function maybe_enqueue() {
		if ( self::should_render_floating_button() ) {
			self::ensure_assets();
		}
	}

	/**
	 * The widget bundle is an ES module; emit type="module" on its tag.
	 *
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @param string $src    Script source URL.
	 * @return string
	 */
	public static function module_script_tag( $tag, $handle, $src ) {
		if ( 'pushfeedback-widget' !== $handle ) {
			return $tag;
		}
		// Rewrite only the opening tag of the bundle's own <script> element
		// (WordPress always gives it id="{handle}-js"). $tag arrives with any
		// inline scripts attached to this handle already concatenated, so
		// rebuilding it from scratch would silently drop them.
		return preg_replace_callback(
			'#<script[^>]*\bid=[\'"]pushfeedback-widget-js[\'"][^>]*>#i',
			static function ( $matches ) {
				$open = preg_replace( '#\stype=([\'"]).*?\1#i', '', $matches[0] );
				return str_replace( '<script', '<script type="module"', $open );
			},
			$tag,
			1
		);
	}

	/**
	 * Whether the floating button should render on the current request.
	 *
	 * @return bool
	 */
	public static function should_render_floating_button() {
		if ( ! PushFeedback_Settings::is_connected() ) {
			return false;
		}
		$settings = PushFeedback_Settings::get_widget_settings();
		if ( '1' !== $settings['floating_enabled'] ) {
			return false;
		}
		return self::url_rules_pass( $settings );
	}

	/**
	 * Include / exclude URL substring rules (floating button only).
	 *
	 * @param array $settings Widget settings.
	 * @return bool
	 */
	private static function url_rules_pass( $settings ) {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$current_url = home_url( $request_uri );

		$include = self::parse_rules( $settings['include_urls'] );
		if ( $include ) {
			$matched = false;
			foreach ( $include as $needle ) {
				if ( false !== stripos( $current_url, $needle ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				return false;
			}
		}

		foreach ( self::parse_rules( $settings['exclude_urls'] ) as $needle ) {
			if ( false !== stripos( $current_url, $needle ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Split a textarea rules list into trimmed non-empty lines.
	 *
	 * @param string $raw Raw textarea value.
	 * @return string[]
	 */
	private static function parse_rules( $raw ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
		return array_values( array_filter( array_map( 'trim', (array) $lines ) ) );
	}

	/**
	 * Output the floating <feedback-button> in the footer.
	 */
	public static function render_floating_button() {
		if ( ! self::should_render_floating_button() ) {
			return;
		}
		self::ensure_assets();

		$settings = PushFeedback_Settings::get_widget_settings();
		$attrs    = PushFeedback_Settings::global_attributes();
		$attrs['project'] = PushFeedback_Settings::project_key();

		$label = '' !== $settings['button_text']
			? $settings['button_text']
			: __( 'Feedback', 'pushfeedback' );

		echo self::build_element( 'feedback-button', $attrs, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in build_element().
	}

	/**
	 * Build an escaped custom-element tag.
	 *
	 * @param string $tag   Element tag name (feedback-button | feedback-modal).
	 * @param array  $attrs Attribute map.
	 * @param string $label Slot text (button label), empty for none.
	 * @return string
	 */
	public static function build_element( $tag, $attrs, $label = '' ) {
		$tag = 'feedback-modal' === $tag ? 'feedback-modal' : 'feedback-button';
		if ( 'feedback-modal' === $tag && isset( $attrs['modal-position'] ) ) {
			// Mirror the position for the admin-bar CSS scoping (see
			// admin_bar_css()); the runtime helper covers modals the widget
			// creates itself, this covers server-rendered ones without JS.
			$attrs['data-pf-modal-position'] = $attrs['modal-position'];
		}
		$html = '<' . $tag;
		foreach ( $attrs as $name => $value ) {
			if ( ! preg_match( '/^[a-z0-9-]+$/', $name ) ) {
				continue;
			}
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		$html .= '>' . esc_html( $label ) . '</' . $tag . '>';
		return $html;
	}

	/**
	 * Attach the generated CSS (color / font custom properties and, for
	 * logged-in viewers, the admin-bar offsets) to the enqueued stylesheet,
	 * plus the admin-bar helper script.
	 *
	 * Done at enqueue time rather than printed on wp_footer: inline additions
	 * have to be attached before their handle is output, and the widget style
	 * prints in the head or, for a mid-page shortcode, in the footer.
	 */
	private static function add_inline_assets() {
		if ( self::$inline_assets_added ) {
			return;
		}
		self::$inline_assets_added = true;

		$css   = '';
		$props = PushFeedback_Settings::css_custom_properties();
		if ( $props ) {
			$decls = '';
			foreach ( $props as $prop => $value ) {
				// Property names and values are generated from a whitelist and
				// sanitized in css_custom_properties().
				$decls .= $prop . ':' . $value . ';';
			}
			$css .= 'feedback-button,feedback-modal{' . $decls . '}';
		}
		// Attribution is opt-in (Guideline 10): unless the site owner turns it
		// on, hide the widget's "Powered by" credit through its exported shadow
		// part so nothing appears on the front end by default.
		$settings = PushFeedback_Settings::get_widget_settings();
		if ( '1' !== $settings['show_branding'] ) {
			$css .= 'feedback-button::part(powered-by),feedback-modal::part(powered-by){display:none;}';
		}

		$admin_bar_css = self::admin_bar_css();
		$css          .= $admin_bar_css;
		if ( '' !== $css ) {
			wp_add_inline_style( 'pushfeedback-widget', $css );
		}
		if ( '' !== $admin_bar_css ) {
			self::enqueue_admin_bar_script();
		}
	}

	/**
	 * Keep the widget's modal clear of the WordPress admin bar (32px tall,
	 * 46px at <=782px). WP pushes the page down with a margin on <html>, but
	 * the modal is position: fixed, so it would render under the bar.
	 *
	 * Two mechanisms, verified against the vendored bundle:
	 * - top-right / top-left modal variants consume the
	 *   --feedback-modal-content-position-top custom property (default 10px);
	 *   bump it to bar height + the default 10px gap. The center and sidebar
	 *   variants do not read it, so they are unaffected by the bump.
	 * - sidebar-right / sidebar-left hardcode top:0/height:100vh in the shadow
	 *   CSS; override them from the light DOM via the exported "modal" shadow
	 *   part. Outer-tree ::part declarations win over the shadow rules without
	 *   !important (verified empirically), while the embedded variant's own
	 *   !important positioning still wins, hence the :not([embedded]) guard is
	 *   belt and braces. Scoped by data-pf-modal-position, which is mirrored
	 *   from the widget's JS-only position prop (see
	 *   maybe_add_admin_bar_script()) so centered modals are never touched.
	 *
	 * @return string CSS, '' when the admin bar is not showing.
	 */
	private static function admin_bar_css() {
		if ( ! is_admin_bar_showing() ) {
			return '';
		}
		// The attribute value is deliberately unquoted (a valid CSS ident):
		// this block is printed through esc_html(), which would turn quotes
		// into entities that are not decoded inside <style>.
		$sidebar = 'body.admin-bar feedback-modal[data-pf-modal-position^=sidebar-]:not([embedded])::part(modal)';
		// The top-left / top-right button variants hardcode top:10px on the
		// part(button) element in the shadow CSS; offset them below the bar
		// the same way the sidebar modal is offset.
		$top_btn = 'body.admin-bar feedback-button[button-position^=top-]::part(button)';
		return 'body.admin-bar feedback-button,body.admin-bar feedback-modal{--feedback-modal-content-position-top:42px;}'
			. $sidebar . '{top:32px;height:calc(100vh - 32px);}'
			. $top_btn . '{top:42px;}'
			. '@media screen and (max-width:782px){'
			. 'body.admin-bar feedback-button,body.admin-bar feedback-modal{--feedback-modal-content-position-top:56px;}'
			. $sidebar . '{top:46px;height:calc(100vh - 46px);}'
			. $top_btn . '{top:56px;}'
			. '}';
	}
}

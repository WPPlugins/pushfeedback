/**
 * PushFeedback admin: color pickers, manual-connect toggle, confirm dialogs,
 * and the live widget preview.
 *
 * Preview approach (mirrors the pushfeedback.com builder): the widget runs
 * inside an iframe built from the locally vendored bundle. Attributes that
 * only affect the button element are updated in place; anything the modal
 * consumes requires re-creating the <feedback-button> (the widget copies its
 * props to the modal once, on connect). If the modal was open, it is
 * re-opened after the re-render so text and color edits stay visible inside
 * it.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.pushfeedbackAdmin || {};

	// Attributes the button element consumes reactively; safe to update via
	// setAttribute without re-creating the widget. button-position is NOT
	// here: the widget computes an inline right-offset for center-right in
	// componentDidLoad, so position changes need a re-mount (and while in
	// center-right, anything that changes the button's width does too — the
	// stale offset would push the button off screen).
	var BUTTON_ONLY_ATTRS = {
		'button-style': true,
		'hide-icon': true,
		'hide-mobile': true,
		'custom-font': true
	};

	// Attributes that change the rendered width of the button.
	var WIDTH_ATTRS = {
		'button-style': true,
		'hide-icon': true,
		'custom-font': true
	};

	// Fixed desktop viewport for the preview document; the iframe is scaled
	// to fit its panel. Below 768px the widget switches to its mobile layout,
	// which would hide the position options being previewed.
	var FRAME_WIDTH = 1024;
	var FRAME_HEIGHT = 640;

	var frame = null;
	var frameReady = false;
	var lastAttrs = null;
	var modalWasOpen = false;
	var reopenPending = false;
	var suppressReopen = false;
	var debounceTimer = null;
	var lastLabel = null;

	function val( id ) {
		var el = document.getElementById( id );
		return el ? el.value.trim() : null;
	}

	function checked( id ) {
		var el = document.getElementById( id );
		return el ? el.checked : null;
	}

	/**
	 * Collect the desired widget attribute map from the form. Falls back to
	 * the plugin defaults when a field is absent (not-connected state).
	 */
	function collectAttrs() {
		var attrs = { 'fetch-data': 'false' };
		var v;

		attrs.project = cfg.connected && cfg.projectKey ? cfg.projectKey : '';

		v = val( 'pf-button-style' );
		attrs['button-style'] = null === v || '' === v ? 'dark' : v;

		v = val( 'pf-button-position' );
		attrs['button-position'] = null === v || '' === v ? 'center-right' : v;

		v = val( 'pf-modal-position' );
		attrs['modal-position'] = null === v || '' === v ? 'sidebar-right' : v;

		v = val( 'pf-rating-mode' );
		attrs['rating-mode'] = null === v || '' === v ? 'thumbs' : v;

		if ( false === checked( 'pf-screenshots-enabled' ) ) {
			attrs['hide-screenshot-button'] = 'true';
		}

		v = val( 'pf-email-mode' );
		if ( 'off' === v ) {
			attrs['hide-email'] = 'true';
		} else if ( 'required' === v ) {
			attrs['is-email-required'] = 'true';
		}

		// null = field absent (not-connected state): mirror the fresh-install
		// default, which is "use theme font" (no remote Inter font load).
		if ( false !== checked( 'pf-use-theme-font' ) ) {
			attrs['custom-font'] = 'true';
		}
		// Explicit both ways: removing a boolean attribute live sets the
		// Stencil prop to null, not back to the widget's default (on).
		attrs['screenshot-positioning'] =
			false === checked( 'pf-screenshot-positioning' ) ? 'false' : 'true';
		if ( true === checked( 'pf-hide-mobile' ) ) {
			attrs['hide-mobile'] = 'true';
		}
		if ( true === checked( 'pf-hide-icon' ) ) {
			attrs['hide-icon'] = 'true';
		}
		if ( true === checked( 'pf-hide-rating' ) ) {
			attrs['hide-rating'] = 'true';
		}
		if ( true === checked( 'pf-privacy-checkbox' ) ) {
			attrs['hide-privacy-policy'] = 'false'; // Widget default is hidden.
		}
		if ( false === checked( 'pf-click-outside-close' ) ) {
			attrs['click-outside-close'] = 'false';
		}
		// Always off in the preview, whatever the saved setting: the widget
		// closes via history.back() when it pushed an entry, which would
		// navigate the preview iframe back to a blank document and wipe it.
		attrs['history-close'] = 'false';

		$( '.pushfeedback-text-field' ).each( function () {
			var value = this.value.trim();
			var attr = this.getAttribute( 'data-pf-attr' );
			if ( attr && '' !== value ) {
				attrs[ attr ] = value;
			}
		} );

		// Unlike the front end (which omits widget-default values), the
		// preview always sets the enum attributes explicitly: removing an
		// attribute live sets the Stencil prop to null, not back to its
		// default, which breaks the button's style/icon logic. Rendering is
		// identical either way.
		return attrs;
	}

	function buttonLabel() {
		var v = val( 'pf-button-text' );
		return null === v || '' === v ? cfg.defaultButtonText || 'Feedback' : v;
	}

	/**
	 * CSS custom properties from the color pickers / radius field. All values
	 * are emitted for the preview (the front end only prints non-defaults;
	 * output there is identical because defaults resolve to the same colors).
	 */
	function collectCssVars() {
		var vars = {};
		var map = {
			'pf-primary-color': '--feedback-primary-color',
			'pf-secondary-color': '--feedback-secondary-color',
			'pf-text-color': '--feedback-text-color',
			'pf-highlight-color': '--feedback-highlight-color'
		};
		Object.keys( map ).forEach( function ( id ) {
			var v = val( id );
			if ( v && /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test( v ) ) {
				vars[ map[ id ] ] = v;
			}
		} );
		var radius = val( 'pf-border-radius' );
		if ( radius && ! isNaN( parseInt( radius, 10 ) ) ) {
			vars['--feedback-button-border-radius'] = parseInt( radius, 10 ) + 'px';
		}
		if ( false !== checked( 'pf-use-theme-font' ) ) {
			vars['--feedback-font-family'] = 'inherit';
		}
		return vars;
	}

	function frameDoc() {
		return frame && frame.contentDocument ? frame.contentDocument : null;
	}

	function buildFrame() {
		var doc = frameDoc();
		if ( ! doc ) {
			return;
		}
		var esc = function ( s ) {
			return String( s ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ).replace( /"/g, '&quot;' );
		};
		doc.open();
		doc.write(
			'<html><head>' +
				'<link rel="stylesheet" href="' + esc( cfg.widgetCssUrl ) + '">' +
				'<style id="pf-vars"></style>' +
				'<style id="pf-branding"></style>' +
				'<style>' +
					'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;margin:0;padding:2.5rem 3rem;line-height:1.6;color:#374151;background:#fff;}' +
					'h1{font-weight:600;color:#111827;margin:0 0 0.75rem;font-size:1.6rem;}' +
					'p{color:#6b7280;max-width:42rem;}' +
					'.pf-sample-block{height:8px;border-radius:4px;background:#e5e7eb;margin:12px 0;max-width:38rem;}' +
					'[data-theme="dark"] body,html[data-theme="dark"]{background:#1f2937;}' +
					'[data-theme="dark"] h1{color:#f9fafb;}' +
					'[data-theme="dark"] p{color:#d1d5db;}' +
					'[data-theme="dark"] .pf-sample-block{background:#374151;}' +
				'</style>' +
			'</head><body>' +
				'<h1>' + esc( cfg.previewHeading || 'Your page' ) + '</h1>' +
				'<p>' + esc( cfg.previewBody || '' ) + '</p>' +
				'<div class="pf-sample-block"></div><div class="pf-sample-block" style="max-width:30rem"></div><div class="pf-sample-block" style="max-width:34rem"></div>' +
				'<div id="pf-root"></div>' +
				'<script type="module" src="' + esc( cfg.widgetJsUrl ) + '"><\/script>' +
			'</body></html>'
		);
		doc.close();
		// Track modal opens triggered by clicking the preview button.
		doc.addEventListener(
			'click',
			function ( e ) {
				if ( e.target && e.target.closest && e.target.closest( 'feedback-button' ) ) {
					modalWasOpen = true;
				}
			},
			true
		);
		frameReady = true;
	}

	function previewModal() {
		var doc = frameDoc();
		if ( ! doc ) {
			return null;
		}
		var modals = doc.querySelectorAll( 'feedback-modal' );
		return modals.length ? modals[ modals.length - 1 ] : null;
	}

	function isModalOpen() {
		var modal = previewModal();
		return !! (
			modal &&
			modal.shadowRoot &&
			modal.shadowRoot.querySelector( '.feedback-modal-content--open, .feedback-overlay--visible' )
		);
	}

	function openPreviewModal() {
		var doc = frameDoc();
		if ( ! doc || reopenPending ) {
			return;
		}
		reopenPending = true;
		var win = doc.defaultView;
		var done = function () {
			reopenPending = false;
		};
		win.customElements
			.whenDefined( 'feedback-modal' )
			.then( function () {
				var modal = previewModal();
				if ( ! modal ) {
					done();
					return;
				}
				var open = function () {
					if ( 'function' === typeof modal.openModal ) {
						modal.openModal();
					}
					win.requestAnimationFrame( done );
				};
				if ( 'function' === typeof modal.componentOnReady ) {
					modal.componentOnReady().then( open );
				} else {
					win.requestAnimationFrame( open );
				}
			} )
			.catch( done );
	}

	function attrsChanged( prev, next, filter ) {
		var keys = {};
		var changed = false;
		Object.keys( prev || {} ).forEach( function ( k ) {
			keys[ k ] = true;
		} );
		Object.keys( next ).forEach( function ( k ) {
			keys[ k ] = true;
		} );
		Object.keys( keys ).forEach( function ( k ) {
			if ( ( prev || {} )[ k ] !== next[ k ] && filter( k ) ) {
				changed = true;
			}
		} );
		return changed;
	}

	function attrString( attrs ) {
		return Object.keys( attrs )
			.map( function ( k ) {
				return k + '="' + String( attrs[ k ] ).replace( /"/g, '&quot;' ) + '"';
			} )
			.join( ' ' );
	}

	function escHtml( s ) {
		return String( s ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
	}

	function updatePreview() {
		if ( ! frame ) {
			return;
		}
		if ( ! frameReady ) {
			buildFrame();
		}
		var doc = frameDoc();
		if ( ! doc ) {
			return;
		}
		var root = doc.getElementById( 'pf-root' );
		var varsStyle = doc.getElementById( 'pf-vars' );
		if ( ! root || ! varsStyle ) {
			return;
		}

		var vars = collectCssVars();
		varsStyle.textContent =
			':root{' +
			Object.keys( vars )
				.map( function ( k ) {
					return k + ':' + vars[ k ] + ';';
				} )
				.join( '' ) +
			'}';

		// Mirror the front end: the "Powered by" credit is opt-in, so hide the
		// widget's exported part in the preview unless "Show branding" is on.
		var brandStyle = doc.getElementById( 'pf-branding' );
		if ( brandStyle ) {
			var showBranding = $( 'input[name$="[show_branding]"]' ).is( ':checked' );
			brandStyle.textContent = showBranding
				? ''
				: 'feedback-button::part(powered-by),feedback-modal::part(powered-by){display:none;}';
		}

		var attrs = collectAttrs();
		var label = buttonLabel();
		var keepOpen = $( '#pf-preview-open-modal' ).is( ':checked' );

		if ( suppressReopen ) {
			modalWasOpen = false;
		} else if ( ! reopenPending ) {
			modalWasOpen = isModalOpen();
		}

		// Position changes always re-mount. While the button is (or was) the
		// center-right tab, width-affecting changes re-mount too, so the
		// widget recomputes its edge offset.
		var posChanged = ( lastAttrs || {} )['button-position'] !== attrs['button-position'];
		var centerRight =
			'center-right' === attrs['button-position'] ||
			'center-right' === ( lastAttrs || {} )['button-position'];
		var widthChanged =
			( null !== lastLabel && label !== lastLabel ) ||
			attrsChanged( lastAttrs, attrs, function ( k ) {
				return WIDTH_ATTRS[ k ];
			} );

		var needsRebuild =
			null === lastAttrs ||
			! root.querySelector( 'feedback-button' ) ||
			posChanged ||
			( centerRight && widthChanged ) ||
			attrsChanged( lastAttrs, attrs, function ( k ) {
				return ! BUTTON_ONLY_ATTRS[ k ];
			} );

		if ( needsRebuild ) {
			root.innerHTML = '<feedback-button ' + attrString( attrs ) + '>' + escHtml( label ) + '</feedback-button>';
			if ( keepOpen || modalWasOpen ) {
				openPreviewModal();
			}
		} else {
			var btn = root.querySelector( 'feedback-button' );
			// Remove attributes we set earlier that fell back to a widget
			// default. Never touch attributes the component manages itself
			// (e.g. Stencil's class="hydrated").
			Array.prototype.slice.call( btn.attributes ).forEach( function ( a ) {
				if ( ! ( a.name in attrs ) && lastAttrs && a.name in lastAttrs ) {
					btn.removeAttribute( a.name );
				}
			} );
			Object.keys( attrs ).forEach( function ( k ) {
				if ( btn.getAttribute( k ) !== String( attrs[ k ] ) ) {
					btn.setAttribute( k, attrs[ k ] );
				}
			} );
			if ( btn.textContent !== label ) {
				btn.textContent = label;
			}
			if ( keepOpen && ! isModalOpen() ) {
				openPreviewModal();
			}
		}

		lastAttrs = attrs;
		lastLabel = label;
	}

	function scheduleUpdate( immediate ) {
		clearTimeout( debounceTimer );
		if ( immediate ) {
			updatePreview();
		} else {
			debounceTimer = setTimeout( updatePreview, 200 );
		}
	}

	function scaleFrame() {
		var panel = document.getElementById( 'pf-preview-panel' );
		if ( ! frame || ! panel ) {
			return;
		}
		var holder = frame.parentElement;
		var width = holder.clientWidth;
		if ( ! width ) {
			return;
		}
		var scale = Math.min( 1, width / FRAME_WIDTH );
		frame.style.width = FRAME_WIDTH + 'px';
		frame.style.height = FRAME_HEIGHT + 'px';
		frame.style.transform = 'scale(' + scale + ')';
		holder.style.height = Math.round( FRAME_HEIGHT * scale ) + 'px';
	}

	function initPreview() {
		frame = document.getElementById( 'pf-preview-frame' );
		if ( ! frame ) {
			return;
		}

		// Wrap the iframe so scaling doesn't affect panel flow.
		var holder = document.createElement( 'div' );
		holder.className = 'pushfeedback-preview-frame-holder';
		frame.parentNode.insertBefore( holder, frame );
		holder.appendChild( frame );

		scaleFrame();
		window.addEventListener( 'resize', function () {
			scaleFrame();
		} );

		buildFrame();
		updatePreview();

		// Field listeners. Selects and checkboxes update immediately; typed
		// fields are debounced.
		$( document ).on( 'change', '.pushfeedback-settings-form select, .pushfeedback-settings-form input[type="checkbox"]', function () {
			scheduleUpdate( true );
		} );
		$( document ).on( 'input', '.pushfeedback-settings-form input[type="text"], .pushfeedback-settings-form input[type="number"]', function () {
			scheduleUpdate( false );
		} );

		// Preview controls.
		$( '#pf-preview-open-modal' ).on( 'change', function () {
			if ( this.checked ) {
				openPreviewModal();
			} else {
				// The widget has no close method; re-create the button, which
				// replaces the modal in its closed state.
				modalWasOpen = false;
				lastAttrs = null;
				suppressReopen = true;
				updatePreview();
				suppressReopen = false;
			}
		} );
		$( '#pf-preview-dark' ).on( 'change', function () {
			var doc = frameDoc();
			if ( doc ) {
				doc.documentElement.setAttribute( 'data-theme', this.checked ? 'dark' : '' );
			}
		} );
	}

	$( function () {
		// Color pickers (change/clear callbacks feed the preview).
		$( '.pushfeedback-color' ).wpColorPicker( {
			change: function () {
				scheduleUpdate( false );
			},
			clear: function () {
				scheduleUpdate( true );
			}
		} );

		// "I already have a project ID" expander.
		$( '#pushfeedback-manual-toggle' ).on( 'click', function ( e ) {
			e.preventDefault();
			var panel = $( '#pushfeedback-manual-connect' );
			panel.toggle();
			$( this ).attr( 'aria-expanded', panel.is( ':visible' ) ? 'true' : 'false' );
			if ( panel.is( ':visible' ) ) {
				$( '#pushfeedback_project_id' ).trigger( 'focus' );
			}
		} );

		// Disconnect confirm.
		$( '#pushfeedback-disconnect-form' ).on( 'submit', function ( e ) {
			if ( ! window.confirm( cfg.disconnectConfirm ) ) {
				e.preventDefault();
			}
		} );

		// Reconnect confirm (replaces the current project).
		$( '.pushfeedback-reconnect-form' ).on( 'submit', function ( e ) {
			if ( ! window.confirm( cfg.reconnectConfirm ) ) {
				e.preventDefault();
			}
		} );


		// Notifications live in their own card with the fields always visible,
		// so there is no view/edit toggle to wire up. Recipients are validated
		// server-side (and again by the API), so there is nothing to check here.

		// Site URL row: view <-> edit toggle plus client-side URL validation
		// (the server re-validates before calling the API).
		$( '#pf-siteurl-edit' ).on( 'click', function () {
			$( '#pf-siteurl-display, #pf-siteurl-edit' ).hide();
			$( '#pf-siteurl-form' ).css( 'display', 'inline-flex' );
			$( '.pf-siteurl-help' ).show();
			$( '#pf-siteurl-input' ).trigger( 'focus' );
		} );
		$( '#pf-siteurl-cancel' ).on( 'click', function () {
			$( '#pf-siteurl-form' ).hide();
			$( '.pf-siteurl-help, .pf-siteurl-error' ).hide();
			$( '#pf-siteurl-display, #pf-siteurl-edit' ).show();
		} );
		$( '#pf-siteurl-form' ).on( 'submit', function ( e ) {
			var value = $( '#pf-siteurl-input' ).val().trim();
			var valid = false;
			try {
				var parsed = new URL( value );
				valid = 'http:' === parsed.protocol || 'https:' === parsed.protocol;
			} catch ( err ) {
				valid = false;
			}
			if ( ! valid ) {
				e.preventDefault();
				$( this )
					.find( '.pf-siteurl-error' )
					.text( cfg.siteUrlInvalid || 'Enter a full URL, like https://example.com.' )
					.show();
			}
		} );

		initPreview();
	} );
} )( jQuery );

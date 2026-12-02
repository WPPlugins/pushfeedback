<?php
/**
 * [pushfeedback] shortcode.
 *
 * @package PushFeedback
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inline placement and per-instance configuration via shortcode.
 *
 * Any documented widget attribute can be passed with underscores instead of
 * dashes (modal_position => modal-position). Precedence per attribute:
 * shortcode > saved global settings > widget default. Unknown attributes are
 * silently dropped.
 */
class PushFeedback_Shortcode {

	/**
	 * Register the shortcode.
	 */
	public static function init() {
		add_shortcode( 'pushfeedback', array( __CLASS__, 'render' ) );
	}

	/**
	 * Documented widget attributes accepted from the shortcode (dashed form).
	 *
	 * @return string[]
	 */
	private static function allowed_attributes() {
		$attrs = array(
			'project',
			'button-position',
			'button-style',
			'modal-position',
			'rating-mode',
			'hide-icon',
			'hide-mobile',
			'hide-rating',
			'hide-email',
			'is-email-required',
			'hide-screenshot-button',
			'screenshot-positioning',
			'hide-privacy-policy',
			'click-outside-close',
			'history-close',
			'custom-font',
		);
		foreach ( PushFeedback_Settings::text_fields() as $field ) {
			$attrs[] = $field[0];
		}
		return $attrs;
	}

	/**
	 * Render callback.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		$atts = is_array( $atts ) ? $atts : array();

		// Normalize underscore-named shortcode attributes to dashed widget
		// attribute names. Shortcode attribute names arrive lowercased.
		$normalized = array();
		foreach ( $atts as $name => $value ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			$normalized[ str_replace( '_', '-', strtolower( $name ) ) ] = (string) $value;
		}

		$project = isset( $normalized['project'] ) && PushFeedback_API::is_valid_key_format( $normalized['project'] )
			? $normalized['project']
			: PushFeedback_Settings::project_key();
		if ( '' === $project ) {
			return '';
		}

		$embedded    = isset( $normalized['embedded'] ) && self::is_truthy( $normalized['embedded'] );
		$button_text = isset( $normalized['button-text'] ) ? $normalized['button-text'] : '';

		// Start from global settings, then apply per-attribute overrides.
		$attrs = PushFeedback_Settings::global_attributes();
		// The shortcode is an inline placement: never inherit the floating
		// button's fixed position (the global default is the right-edge tab).
		// An explicit button_position attribute still wins below.
		unset( $attrs['button-position'] );
		$allowed = self::allowed_attributes();
		foreach ( $normalized as $name => $value ) {
			if ( in_array( $name, $allowed, true ) ) {
				$attrs[ $name ] = $value;
			}
		}
		$attrs['project'] = $project;

		PushFeedback_Frontend::ensure_assets();

		if ( $embedded ) {
			// Embedded mode renders the inline form via <feedback-modal>.
			$attrs['embedded'] = 'true';
			unset( $attrs['button-position'], $attrs['button-style'], $attrs['hide-icon'] );
			return PushFeedback_Frontend::build_element( 'feedback-modal', $attrs );
		}

		if ( '' === $button_text ) {
			$settings    = PushFeedback_Settings::get_widget_settings();
			$button_text = '' !== $settings['button_text']
				? $settings['button_text']
				: __( 'Feedback', 'pushfeedback' );
		}

		return PushFeedback_Frontend::build_element( 'feedback-button', $attrs, $button_text );
	}

	/**
	 * Loose boolean check for shortcode values.
	 *
	 * @param string $value Raw value.
	 * @return bool
	 */
	private static function is_truthy( $value ) {
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}
}

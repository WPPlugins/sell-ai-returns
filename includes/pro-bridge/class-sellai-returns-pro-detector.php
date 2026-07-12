<?php
/**
 * Detects whether the Pro add-on is installed, active, and licensed.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Pro_Detector
 *
 * Single source of truth for "is Pro running with a valid license?".
 * Used by MonthlyLimit, FeatureGate, and admin UI.
 */
class SellAI_Returns_Pro_Detector {

	/**
	 * Whether the Pro plugin is installed (even if unlicensed).
	 *
	 * @return bool
	 */
	public static function is_installed(): bool {
		return class_exists( 'SellAI_Returns_Pro_Plugin' );
	}

	/**
	 * Whether the Pro plugin is installed AND has a valid license.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		if ( ! self::is_installed() ) {
			return false;
		}

		if ( ! class_exists( 'SellAI_Returns_License' ) ) {
			return false;
		}

		return SellAI_Returns_License::is_valid();
	}

	/**
	 * Current Pro license plan slug, or empty string if unlicensed.
	 *
	 * @return string 'pro' | 'locked' | ''
	 */
	public static function plan(): string {
		if ( ! self::is_installed() || ! class_exists( 'SellAI_Returns_License' ) ) {
			return '';
		}

		return SellAI_Returns_License::plan_slug();
	}
}

<?php
/**
 * Registers all public extension hooks exposed to the Pro add-on and third parties.
 *
 * Convention: all hooks are prefixed with 'sellai_returns_'.
 * Actions:  do_action( 'sellai_returns_{event}', ...$args )
 * Filters:  apply_filters( 'sellai_returns_{value}', $value, ...$args )
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Hook_Extension_Points
 *
 * Initialises placeholder hooks so Pro and third-party plugins can safely
 * add_action / add_filter even before the actual implementations exist.
 *
 * This class is the single reference for every public hook this plugin exposes.
 */
class SellAI_Returns_Hook_Extension_Points {

	/**
	 * Wire up all extension points.
	 *
	 * Called from the main bootstrap on plugins_loaded.
	 */
	public static function init(): void {
		/*
		 * Filters exposed by this plugin — Pro and third parties hook in here.
		 * No placeholder callbacks needed: apply_filters() passes through the
		 * default value unchanged when no callback is registered.
		 *
		 * sellai_returns_request_list_columns array Admin table columns
		 * sellai_returns_request_row_actions  array Admin table row actions
		 * sellai_returns_ai_analysis_result   array AI analysis payload (Pro)
		 * sellai_returns_admin_settings_tabs  array Extra settings tabs (Pro)
		 * sellai_license_panel_products       array Products shown in license dashboard
		 * sellai_returns_feature_{slug}       bool  Per-feature gate (Pro)
		 * sellai_returns_refund_plan          array Default refund plan ( $plan, Request, WC_Order )
		 * sellai_returns_refund_via_gateway   bool  Send refund to the payment gateway (Pro, default false)
		 * sellai_returns_status_change_is_external_sync bool Status change comes from Base. sync
		 *
		 * Actions:
		 * sellai_returns_before_request_created ( array $data )
		 * sellai_returns_after_request_created  ( int $id, Request $request )
		 * sellai_returns_request_status_changed ( int $id, string $old, string $new, Request $request )
		 * sellai_returns_before_customer_email  ( Request $request )
		 * sellai_returns_before_merchant_email  ( Request $request )
		 * sellai_returns_ai_analysis_complete   ( int $id, array $result )
		 * sellai_returns_refund_created         ( int $id, int $refund_id, Request $request, array $context )
		 */
	}
}

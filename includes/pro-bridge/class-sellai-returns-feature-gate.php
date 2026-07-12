<?php
/**
 * Feature gate — decides whether a Pro feature is available.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Feature_Gate
 *
 * Thin wrapper around ProDetector that also allows filters to override
 * feature availability (useful for testing or custom integrations).
 *
 * Usage:
 *   if ( SellAI_Returns_Feature_Gate::can( 'ai_analysis' ) ) { ... }
 */
class SellAI_Returns_Feature_Gate {

	/**
	 * Known Pro features and their default availability.
	 *
	 * All default to false — Pro plugin sets them to true via filters
	 * when a valid license is detected.
	 *
	 * @var array<string, bool>
	 */
	private const FEATURES = [
		'ai_analysis'          => false,
		'advanced_statistics'  => false,
		'multi_user'           => false,
	];

	/**
	 * Whether the given feature is available for the current site.
	 *
	 * @param  string $feature Feature slug (see FEATURES constant).
	 * @return bool
	 */
	public static function can( string $feature ): bool {
		$default = self::FEATURES[ $feature ] ?? false;

		/**
		 * Filter feature gate for a specific Pro feature.
		 *
		 * Hook: sellai_returns_feature_{$feature}
		 * Example: add_filter( 'sellai_returns_feature_ai_analysis', '__return_true' );
		 *
		 * @param bool $available Whether the feature is currently available.
		 */
		return (bool) apply_filters( 'sellai_returns_feature_' . $feature, $default );
	}

	/**
	 * Convenience: is the current user on a Pro-enabled site?
	 *
	 * @return bool
	 */
	public static function is_pro(): bool {
		return SellAI_Returns_Pro_Detector::is_active();
	}

	/**
	 * Render a Pro upgrade / license-activation prompt for use in admin templates.
	 *
	 * Shows "Aktywuj licencję" when Pro is installed but unlicensed,
	 * or "Kup Pro" when Pro is not installed at all.
	 *
	 * @param string $feature     Feature display name (translated).
	 * @param string $description Short description of what the feature does.
	 */
	public static function upgrade_banner( string $feature, string $description ): void {
		$pro_installed = SellAI_Returns_Pro_Detector::is_installed();

		if ( $pro_installed ) {
			$cta_url  = (string) apply_filters(
				'sellai_returns_license_page_url',
				admin_url( 'admin.php?page=sellai-returns-license' )
			);
			$cta_text = __( 'Aktywuj licencję →', 'sell-ai-returns' );
			$cta_attr = '';
		} else {
			$cta_url  = 'https://trysellai.com/zwroty-reklamacje-woocommerce';
			$cta_text = __( 'Kup Pro →', 'sell-ai-returns' );
			$cta_attr = ' target="_blank" rel="noopener noreferrer"';
		}
		?>
		<div class="sellai-upgrade-banner">
			<span class="sellai-upgrade-icon">⚡</span>
			<div class="sellai-upgrade-body">
				<strong><?php echo esc_html( $feature ); ?></strong>
				— <?php echo esc_html( $description ); ?>
				<a href="<?php echo esc_url( $cta_url ); ?>"<?php echo $cta_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<?php echo esc_html( $cta_text ); ?>
				</a>
			</div>
		</div>
		<?php
	}
}

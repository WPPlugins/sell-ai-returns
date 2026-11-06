<?php
/**
 * Plugin Name:       Sell.AI Returns - Zwroty i Reklamacje
 * Plugin URI:        https://trysellai.com/zwroty-reklamacje-woocommerce
 * Description:       System zwrotów i reklamacji dla WooCommerce: obsługa odstąpienia od umowy, rękojmi i reklamacji z pilnowaniem ustawowych terminów.
 * Version:           1.8.0
 * Requires at least: 6.4
 * Tested up to:      7.1
 * Requires PHP:      8.1
 * Author:            creatywniwsieci.pl
 * Author URI:        https://creatywniwsieci.pl
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sell-ai-returns
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   10.8
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SELLAI_RETURNS_VERSION',     '1.8.0' );
define( 'SELLAI_RETURNS_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'SELLAI_RETURNS_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'SELLAI_RETURNS_PLUGIN_FILE', __FILE__ );
define( 'SELLAI_RETURNS_PLUGIN_BASE', plugin_basename( __FILE__ ) );

add_action( 'before_woocommerce_init', static function (): void {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', static function (): void {

	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', static function (): void {
			echo '<div class="notice notice-error"><p><strong>Sell.AI Returns</strong> ' . esc_html__( 'wymaga zainstalowanego i aktywnego WooCommerce.', 'sell-ai-returns' ) . '</p></div>';
		} );
		return;
	}

	if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
		add_action( 'admin_notices', static function (): void {
			/* translators: %s: current PHP version */
			echo '<div class="notice notice-error"><p><strong>Sell.AI Returns</strong> ' . sprintf( esc_html__( 'wymaga PHP 8.1 lub nowszego. Twój serwer używa PHP %s.', 'sell-ai-returns' ), PHP_VERSION ) . '</p></div>';
		} );
		return;
	}

	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/models/class-sellai-returns-request.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/database/class-sellai-returns-db-schema.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/database/class-sellai-returns-repository.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-attachments.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-withdrawal.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-privacy.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/frontend/class-sellai-returns-form-validator.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/frontend/class-sellai-returns-form.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/email/class-sellai-returns-mailer.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/woocommerce/class-sellai-returns-wc-integration.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/woocommerce/class-sellai-returns-refunds.php';

	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/admin/class-sellai-returns-settings.php';

	if ( is_admin() ) {
		require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/admin/class-sellai-returns-requests-table.php';
		require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/admin/class-sellai-returns-request-detail.php';
	}

	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-plugin.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/pro-bridge/class-sellai-returns-pro-detector.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/pro-bridge/class-sellai-returns-feature-gate.php';
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/pro-bridge/class-sellai-returns-hook-extension-points.php';

	SellAI_Returns_Plugin::init();
	SellAI_Returns_Hook_Extension_Points::init();

}, 10 );

add_action( 'plugins_loaded', static function (): void {
	if ( get_option( 'sellai_returns_version' ) !== SELLAI_RETURNS_VERSION ) {
		update_option( 'sellai_returns_version', SELLAI_RETURNS_VERSION, false );
		// Flag a one-time rewrite rules flush so the My Account endpoint is picked up on upgrade.
		update_option( 'sellai_returns_flush_rewrite', '1', false );
		// Activation does not run on updates — swap the legacy cron for the cleanup event here too.
		require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-activator.php';
		SellAI_Returns_Activator::schedule_cron();
		// Move attachments uploaded by older versions out of the public uploads folder.
		if ( class_exists( 'SellAI_Returns_Attachments' ) ) {
			SellAI_Returns_Attachments::migrate_legacy();
		}
	}
	if ( class_exists( 'SellAI_Returns_DB_Schema' ) ) {
		SellAI_Returns_DB_Schema::maybe_upgrade();
	}
}, 20 );

register_activation_hook( __FILE__, static function (): void {
	if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		/* translators: %s: aktualna wersja PHP */
		wp_die( sprintf( esc_html__( 'Sell.AI Returns wymaga PHP 8.1 lub nowszego. Twój serwer używa PHP %s.', 'sell-ai-returns' ), PHP_VERSION ), esc_html__( 'Błąd aktywacji wtyczki', 'sell-ai-returns' ), [ 'back_link' => true ] );
	}
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-activator.php';
	SellAI_Returns_Activator::activate();
} );

register_deactivation_hook( __FILE__, static function (): void {
	require_once SELLAI_RETURNS_PLUGIN_DIR . 'includes/core/class-sellai-returns-deactivator.php';
	SellAI_Returns_Deactivator::deactivate();
} );

/* -- SMTP admin notice -- */

add_action( 'admin_init', static function (): void {
	if ( isset( $_GET['sellai_dismiss_smtp'] ) && check_admin_referer( 'sellai_dismiss_smtp' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		update_user_meta( get_current_user_id(), 'sellai_returns_smtp_dismissed', '1' );
		wp_safe_redirect( remove_query_arg( [ 'sellai_dismiss_smtp', '_wpnonce' ] ) );
		exit;
	}
} );

add_action( 'admin_notices', static function (): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// Keep this notice scoped to the plugin's own admin screens (Guideline 11 —
	// no dashboard-wide notices).
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || strpos( (string) $screen->id, 'sellai-returns' ) === false ) {
		return;
	}
	if ( get_user_meta( get_current_user_id(), 'sellai_returns_smtp_dismissed', true ) ) {
		return;
	}
	$smtp_plugins = [
		'wp-mail-smtp/wp_mail_smtp.php',
		'fluent-smtp/fluent-smtp.php',
		'post-smtp/postman-smtp.php',
		'postman-smtp/postman-smtp.php',
		'easy-wp-smtp/easy-wp-smtp.php',
		'smtp-mailer/main.smtp-mailer.php',
		'mailgun/mailgun.php',
		'sendgrid-email-delivery-simplified/wpsendgrid.php',
		'brevo-for-woocommerce/brevo-for-woocommerce.php',
		'woocommerce-sendinblue-newsletter-subscription/woocommerce-sendinblue-newsletter-subscription.php',
	];
	foreach ( $smtp_plugins as $plugin ) {
		if ( is_plugin_active( $plugin ) ) {
			return;
		}
	}
	$dismiss_url = wp_nonce_url( add_query_arg( 'sellai_dismiss_smtp', '1' ), 'sellai_dismiss_smtp' );
	?>
	<div class="notice notice-warning" style="border-left-color:#f59e0b;">
		<p>
			<strong><?php esc_html_e( 'Sell.AI Returns — wymagana konfiguracja SMTP', 'sell-ai-returns' ); ?></strong><br>
			<?php
			printf(
				/* translators: 1: link WP Mail SMTP, 2: link Brevo */
				esc_html__( 'Brak pluginu SMTP — kody weryfikacyjne i potwierdzenia zgłoszeń mogą nie docierać do klientów korzystających z Gmaila i Outlooka. Zainstaluj %1$s i połącz z darmowym kontem %2$s (300 e-maili/dzień).', 'sell-ai-returns' ),
				'<a href="https://wordpress.org/plugins/wp-mail-smtp/" target="_blank" rel="noopener noreferrer">WP Mail SMTP</a>',
				'<a href="https://www.brevo.com/" target="_blank" rel="noopener noreferrer">Brevo</a>'
			);
			?>
			&nbsp;&nbsp;<a href="<?php echo esc_url( $dismiss_url ); ?>" style="color:#888;font-size:12px;"><?php esc_html_e( 'Ukryj powiadomienie', 'sell-ai-returns' ); ?></a>
		</p>
	</div>
	<?php
} );


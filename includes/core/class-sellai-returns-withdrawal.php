<?php
/**
 * Withdrawal from a distance contract (odstąpienie od umowy): settings and the
 * rules deciding whether, and for which items, a customer can still withdraw.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Withdrawal
 *
 * WooCommerce does not record the delivery date, so the withdrawal window is
 * approximated: open from checkout while the order is being fulfilled, and for
 * a configurable number of days after it is marked completed. The default is
 * deliberately longer than the statutory 14 days from delivery — offering the
 * function for longer is harmless, cutting it short is not.
 */
class SellAI_Returns_Withdrawal {

	const DEFAULT_WINDOW_DAYS = 30;
	const MIN_WINDOW_DAYS     = 14;
	const MAX_WINDOW_DAYS     = 365;

	/** Item exemption reasons (art. 38 ustawy o prawach konsumenta). */
	const EXEMPT_VIRTUAL      = 'virtual';
	const EXEMPT_PERSONALIZED = 'personalized';

	/** Customer emails that carry the withdrawal link. */
	const EMAIL_IDS = [ 'customer_processing_order', 'customer_on_hold_order', 'customer_completed_order' ];

	/** Set once the admin has dismissed the "new withdrawal function" notice. */
	const NOTICE_OPTION = 'sellai_returns_withdrawal_notice_dismissed';

	public static function init(): void {
		add_action( 'woocommerce_thankyou', [ __CLASS__, 'render_thankyou' ], 20 );
		add_action( 'woocommerce_email_after_order_table', [ __CLASS__, 'render_email_block' ], 20, 4 );
		add_shortcode( 'sellai_withdrawal_link', [ __CLASS__, 'shortcode_link' ] );

		if ( is_admin() ) {
			add_action( 'admin_notices', [ __CLASS__, 'render_admin_notice' ] );
			add_action( 'admin_post_sellai_returns_dismiss_withdrawal_notice', [ __CLASS__, 'dismiss_admin_notice' ] );
		}
	}

	/**
	 * One-time notice: the function is on by default, so shops upgrading from an
	 * earlier version learn that buttons and email links are now shown.
	 */
	public static function render_admin_notice(): void {
		if ( ! self::is_enabled() || get_option( self::NOTICE_OPTION ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=' . SellAI_Returns_Settings::PAGE_SLUG . '&tab=prawne' );
		$dismiss_url  = wp_nonce_url( admin_url( 'admin-post.php?action=sellai_returns_dismiss_withdrawal_notice' ), 'sellai_returns_dismiss_withdrawal_notice' );
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'Sell.AI Returns: odstąpienie od umowy online', 'sell-ai-returns' ); ?></strong><br>
				<?php esc_html_e( 'Klienci mogą teraz odstąpić od umowy bez podawania przyczyny. Przycisk w Moim koncie oraz link w e-mailach zamówień i na stronie podziękowania są włączone. Sprawdź ustawienia i uzupełnij instrukcję odesłania towaru.', 'sell-ai-returns' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Przejdź do ustawień', 'sell-ai-returns' ); ?></a>
				<a class="button" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Ukryj', 'sell-ai-returns' ); ?></a>
			</p>
		</div>
		<?php
	}

	public static function dismiss_admin_notice(): void {
		check_admin_referer( 'sellai_returns_dismiss_withdrawal_notice' );
		if ( current_user_can( 'manage_woocommerce' ) ) {
			update_option( self::NOTICE_OPTION, '1', false );
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	// ── Settings ──────────────────────────────────────────────────────────────

	public static function is_enabled(): bool {
		return SellAI_Returns_Settings::get( 'withdrawal_enabled', '1' ) === '1';
	}

	/** Days after the order is completed during which withdrawal stays available. */
	public static function window_days(): int {
		$days = (int) SellAI_Returns_Settings::get( 'withdrawal_window_days', (string) self::DEFAULT_WINDOW_DAYS );
		return max( self::MIN_WINDOW_DAYS, min( self::MAX_WINDOW_DAYS, $days ) );
	}

	public static function button_label(): string {
		$label = trim( SellAI_Returns_Settings::get( 'withdrawal_button_label', '' ) );
		return $label !== '' ? $label : self::default_button_label();
	}

	public static function default_button_label(): string {
		return __( 'Odstąp od umowy lub złóż reklamację', 'sell-ai-returns' );
	}

	public static function show_account_buttons(): bool {
		return SellAI_Returns_Settings::get( 'withdrawal_account_buttons', '1' ) === '1';
	}

	public static function show_email_link(): bool {
		return SellAI_Returns_Settings::get( 'withdrawal_email_link', '1' ) === '1';
	}

	/** Whether guests entering an order number + email must also confirm a code sent by email. */
	public static function guest_code_required(): bool {
		return SellAI_Returns_Settings::get( 'withdrawal_guest_code', '0' ) === '1';
	}

	/** Shop-provided instructions for sending the goods back (address, costs, deadline). */
	public static function return_instructions(): string {
		return SellAI_Returns_Settings::get( 'withdrawal_return_instructions', '' );
	}

	/** Label of links that lead straight to the withdrawal branch. */
	public static function link_label(): string {
		return __( 'Odstąp od umowy tutaj', 'sell-ai-returns' );
	}

	// ── Links ─────────────────────────────────────────────────────────────────

	/**
	 * URL of the request form, optionally for one order and a preselected branch.
	 *
	 * With $with_key the URL carries the WooCommerce order key, which lets the
	 * customer open the form without logging in or confirming an email code.
	 * Returns '' when no form page is configured.
	 *
	 * @param string $mode 'withdrawal', 'complaint' or '' (customer chooses).
	 */
	public static function form_url( ?WC_Order $order = null, string $mode = '', bool $with_key = false ): string {
		$page_id = (int) SellAI_Returns_Settings::get( 'returns_page_id' );
		$url     = $page_id > 0 ? (string) get_permalink( $page_id ) : '';
		if ( $url === '' ) {
			return '';
		}

		$args = [];
		if ( $order ) {
			$args['order_id'] = $order->get_id();
			if ( $with_key ) {
				$args['key'] = $order->get_order_key();
			}
		}
		if ( $mode !== '' ) {
			$args['mode'] = $mode;
		}

		return (string) add_query_arg( $args, $url );
	}

	/**
	 * Thank-you page after checkout: link to the withdrawal branch for this order.
	 */
	public static function render_thankyou( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! self::show_email_link() || ! self::is_open( $order ) ) {
			return;
		}

		$url = self::form_url( $order, 'withdrawal', true );
		if ( $url === '' ) {
			return;
		}
		?>
		<section class="woocommerce-sellai-withdrawal" style="margin:24px 0;">
			<h2><?php esc_html_e( 'Odstąpienie od umowy', 'sell-ai-returns' ); ?></h2>
			<p><?php esc_html_e( 'Możesz odstąpić od umowy w ciągu 14 dni od otrzymania towaru, bez podawania przyczyny.', 'sell-ai-returns' ); ?></p>
			<p><a class="button" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( self::link_label() ); ?></a></p>
		</section>
		<?php
	}

	/**
	 * Withdrawal link in WooCommerce customer order emails (HTML and plain text).
	 *
	 * @param WC_Order $order
	 * @param bool     $sent_to_admin
	 * @param bool     $plain_text
	 * @param WC_Email $email
	 */
	public static function render_email_block( $order, $sent_to_admin, $plain_text, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order || ! self::show_email_link() ) {
			return;
		}
		if ( ! is_object( $email ) || ! in_array( (string) ( $email->id ?? '' ), self::EMAIL_IDS, true ) ) {
			return;
		}
		if ( ! self::is_open( $order ) ) {
			return;
		}

		$url = self::form_url( $order, 'withdrawal', true );
		if ( $url === '' ) {
			return;
		}

		$heading = __( 'Odstąpienie od umowy', 'sell-ai-returns' );
		$text    = __( 'Możesz odstąpić od umowy w ciągu 14 dni od otrzymania towaru, bez podawania przyczyny.', 'sell-ai-returns' );

		if ( $plain_text ) {
			echo "\n" . esc_html( $heading ) . "\n" . esc_html( $text ) . "\n" . esc_html( self::link_label() ) . ': ' . esc_url_raw( $url ) . "\n\n";
			return;
		}
		?>
		<div style="margin:0 0 24px;">
			<h2><?php echo esc_html( $heading ); ?></h2>
			<p><?php echo esc_html( $text ); ?></p>
			<p><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( self::link_label() ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * [sellai_withdrawal_link label="…" class="…"] — link to the withdrawal branch
	 * for footers, menus or the terms page. Logged-in customers see their orders,
	 * guests enter an order number and email.
	 *
	 * @param array<string, string>|string $atts
	 */
	public static function shortcode_link( $atts ): string {
		$atts = shortcode_atts( [ 'label' => '', 'class' => '' ], (array) $atts, 'sellai_withdrawal_link' );

		$url = self::is_enabled() ? self::form_url( null, 'withdrawal' ) : '';
		if ( $url === '' ) {
			return '';
		}

		$label   = trim( (string) $atts['label'] ) !== '' ? (string) $atts['label'] : self::link_label();
		$classes = trim( 'sellai-withdrawal-link ' . sanitize_html_class( (string) $atts['class'] ) );

		return sprintf( '<a class="%s" href="%s">%s</a>', esc_attr( $classes ), esc_url( $url ), esc_html( $label ) );
	}

	// ── Rules ─────────────────────────────────────────────────────────────────

	/**
	 * Whether the withdrawal function should be offered for this order at all.
	 */
	public static function is_open( WC_Order $order ): bool {
		if ( ! self::is_enabled() || ! self::in_window( $order ) ) {
			return false;
		}

		return self::withdrawable_items( $order ) !== [];
	}

	/**
	 * Whether the order is within the (approximated) withdrawal period.
	 */
	public static function in_window( WC_Order $order ): bool {
		/**
		 * Order statuses in which the goods may still be withdrawn from.
		 *
		 * @param string[] $statuses Without the "wc-" prefix.
		 */
		$statuses = (array) apply_filters(
			'sellai_returns_withdrawal_order_statuses',
			[ 'processing', 'on-hold', 'completed' ]
		);

		if ( ! in_array( $order->get_status(), $statuses, true ) ) {
			return false;
		}

		if ( $order->get_status() !== 'completed' ) {
			return true;
		}

		$completed = $order->get_date_completed() ?: $order->get_date_modified();
		if ( ! $completed ) {
			return true;
		}

		return time() <= $completed->getTimestamp() + self::window_days() * DAY_IN_SECONDS;
	}

	/**
	 * Line items the customer can still withdraw from, with the quantity left.
	 *
	 * Excludes items exempt under art. 38, quantities already refunded in
	 * WooCommerce and quantities covered by an earlier (not rejected) withdrawal
	 * for the same order.
	 *
	 * @return array<int, int> item_id => quantity still withdrawable
	 */
	public static function withdrawable_items( WC_Order $order ): array {
		$already = self::withdrawn_quantities( $order->get_id() );
		$result  = [];

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product || self::item_exemption( $item ) !== '' ) {
				continue;
			}

			$refunded = abs( (int) $order->get_qty_refunded_for_item( (int) $item_id ) );
			$left     = (int) $item->get_quantity() - $refunded - ( $already[ (int) $item_id ] ?? 0 );
			if ( $left > 0 ) {
				$result[ (int) $item_id ] = $left;
			}
		}

		return $result;
	}

	/**
	 * Why an item is exempt from the right of withdrawal, or '' if it is not.
	 */
	public static function item_exemption( WC_Order_Item_Product $item ): string {
		$product = $item->get_product();
		if ( ! $product ) {
			return '';
		}

		if ( SellAI_Returns_Settings::get( 'withdrawal_detect_virtual', '1' ) === '1'
			&& ( $product->is_virtual() || $product->is_downloadable() ) ) {
			return self::EXEMPT_VIRTUAL;
		}

		$s           = (array) get_option( SellAI_Returns_Settings::OPTION_KEY, [] );
		$exempt_cats = array_map( 'intval', (array) ( $s['withdrawal_exempt_categories'] ?? [] ) );
		$exempt_tags = array_map( 'intval', (array) ( $s['withdrawal_exempt_tags'] ?? [] ) );

		// Categories and tags live on the parent product for variations.
		$product_id = $product->get_parent_id() ?: $product->get_id();

		foreach ( [ 'product_cat' => $exempt_cats, 'product_tag' => $exempt_tags ] as $taxonomy => $exempt ) {
			if ( $exempt === [] ) {
				continue;
			}
			$term_ids = wp_get_post_terms( $product_id, $taxonomy, [ 'fields' => 'ids' ] );
			if ( is_array( $term_ids ) && array_intersect( array_map( 'intval', $term_ids ), $exempt ) ) {
				return self::EXEMPT_PERSONALIZED;
			}
		}

		return '';
	}

	/**
	 * Withdrawal requests already filed for an order (not trashed).
	 *
	 * @return SellAI_Returns_Request[]
	 */
	public static function get_withdrawals( int $order_id ): array {
		return array_values( array_filter(
			SellAI_Returns_Repository::get_by_order( $order_id ),
			static fn( SellAI_Returns_Request $r ) => $r->legal_basis === SellAI_Returns_Request::BASIS_WITHDRAWAL
		) );
	}

	/**
	 * Quantities per line item already withdrawn from in requests that were not
	 * rejected — withdrawal statements and, from older versions, "mind_change"
	 * items of mixed requests.
	 *
	 * @return array<int, int> item_id => quantity
	 */
	private static function withdrawn_quantities( int $order_id ): array {
		$qty = [];

		foreach ( SellAI_Returns_Repository::get_by_order( $order_id ) as $request ) {
			if ( $request->status === SellAI_Returns_Request::STATUS_REJECTED ) {
				continue;
			}
			$whole = $request->legal_basis === SellAI_Returns_Request::BASIS_WITHDRAWAL;
			foreach ( $request->get_products() as $product ) {
				$item_id = (int) ( $product['item_id'] ?? 0 );
				if ( $item_id > 0 && ( $whole || ( $product['reason'] ?? '' ) === 'mind_change' ) ) {
					$qty[ $item_id ] = ( $qty[ $item_id ] ?? 0 ) + (int) ( $product['qty_selected'] ?? 0 );
				}
			}
		}

		return $qty;
	}
}

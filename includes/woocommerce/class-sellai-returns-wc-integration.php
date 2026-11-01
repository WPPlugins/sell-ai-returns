<?php
/**
 * WooCommerce "My Account" integration — return/complaint button on order pages
 * and a dedicated "Zwroty i reklamacje" section in the My Account menu.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_WC_Integration
 */
class SellAI_Returns_WC_Integration {

	const ENDPOINT = 'zwroty-reklamacje';

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_endpoint' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_styles' ] );

		add_filter( 'woocommerce_account_menu_items',                       [ __CLASS__, 'add_menu_item' ] );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint',  [ __CLASS__, 'render_page' ] );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title',    [ __CLASS__, 'endpoint_title' ] );

		add_filter( 'woocommerce_my_account_my_orders_actions', [ __CLASS__, 'add_orders_list_action' ], 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', [ __CLASS__, 'add_order_detail_button' ] );
	}

	public static function enqueue_styles(): void {
		if ( ! is_account_page() ) {
			return;
		}
		// WooCommerce always loads woocommerce-general on account pages.
		// We piggyback on it so our rules are emitted in the <head>.
		wp_add_inline_style( 'woocommerce-general', '
			.sellai-returns-myaccount .sellai-returns-description {
				text-align: left !important;
				white-space: pre-wrap;
				word-break: break-word;
			}

			/* ── Mobile: list table ── */
			@media (max-width: 600px) {
				.sellai-returns-myaccount .woocommerce-orders-table {
					display: block;
					border: none !important;
				}
				.sellai-returns-myaccount .woocommerce-orders-table thead {
					display: none;
				}
				.sellai-returns-myaccount .woocommerce-orders-table tbody,
				.sellai-returns-myaccount .woocommerce-orders-table tr {
					display: block;
				}
				.sellai-returns-myaccount .woocommerce-orders-table tr {
					border: 1px solid #e5e5e5 !important;
					border-radius: 6px;
					margin-bottom: 12px;
					overflow: hidden;
				}
				.sellai-returns-myaccount .woocommerce-orders-table td {
					display: flex !important;
					align-items: center;
					justify-content: space-between;
					padding: 9px 14px !important;
					border: none !important;
					border-bottom: 1px solid #f0f0f0 !important;
					font-size: .85em;
					text-align: right !important;
				}
				.sellai-returns-myaccount .woocommerce-orders-table td:last-child {
					border-bottom: none !important;
					justify-content: flex-end;
				}
				.sellai-returns-myaccount .woocommerce-orders-table td::before {
					content: attr(data-title);
					font-weight: 600;
					font-size: .78em;
					color: #888;
					text-transform: uppercase;
					letter-spacing: .04em;
					flex-shrink: 0;
					text-align: left !important;
					margin-right: 12px;
				}
			}
		' );
	}

	// ── Endpoint ──────────────────────────────────────────────────────────────

	public static function register_endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );

		if ( get_option( 'sellai_returns_flush_rewrite' ) === '1' ) {
			delete_option( 'sellai_returns_flush_rewrite' );
			flush_rewrite_rules( false );
		}
	}

	// ── My Account menu ───────────────────────────────────────────────────────

	/**
	 * @param  array<string, string> $items
	 * @return array<string, string>
	 */
	public static function add_menu_item( array $items ): array {
		$new = [];
		foreach ( $items as $key => $label ) {
			$new[ $key ] = $label;
			if ( $key === 'orders' ) {
				$new[ self::ENDPOINT ] = __( 'Zwroty i reklamacje', 'sell-ai-returns' );
			}
		}
		return $new;
	}

	public static function endpoint_title( string $title ): string {
		// phpcs:ignore WordPress.Security.NonceVerification
		$value = get_query_var( self::ENDPOINT );
		if ( absint( $value ) > 0 ) {
			// Only reveal the request number to its owner.
			$request = SellAI_Returns_Repository::get_for_customer( absint( $value ), get_current_user_id() );
			if ( $request ) {
				return $request->get_formatted_number();
			}
		}
		return __( 'Zwroty i reklamacje', 'sell-ai-returns' );
	}

	// ── My Account page router ────────────────────────────────────────────────

	public static function render_page( string $value = '' ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$request_id = absint( $value );
		if ( $request_id > 0 ) {
			self::render_detail( $request_id );
		} else {
			self::render_list();
		}
	}

	// ── List view ─────────────────────────────────────────────────────────────

	private static function render_list(): void {
		$user     = wp_get_current_user();
		$per_page = 10;
		// phpcs:ignore WordPress.Security.NonceVerification
		$paged    = max( 1, absint( $_GET['rpage'] ?? 1 ) );

		$requests = SellAI_Returns_Repository::get_by_customer(
			(int) $user->ID,
			$per_page,
			$paged
		);
		$total    = SellAI_Returns_Repository::count_by_customer( (int) $user->ID );

		$page_id = (int) SellAI_Returns_Settings::get( 'returns_page_id' );
		?>
		<div class="sellai-returns-myaccount">

			<?php if ( $page_id > 0 ) : ?>
			<p style="margin-bottom:1em;">
				<a href="<?php echo esc_url( get_permalink( $page_id ) ); ?>" class="button">
					+ <?php esc_html_e( 'Nowe zgłoszenie', 'sell-ai-returns' ); ?>
				</a>
			</p>
			<?php endif; ?>

			<?php if ( empty( $requests ) ) : ?>

			<div class="woocommerce-message woocommerce-message--info">
				<p><?php esc_html_e( 'Nie masz jeszcze żadnych zgłoszeń zwrotu ani reklamacji.', 'sell-ai-returns' ); ?></p>
			</div>

			<?php else : ?>

			<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders">
				<thead>
					<tr>
						<th class="woocommerce-orders-table__header"><?php esc_html_e( 'Numer', 'sell-ai-returns' ); ?></th>
						<th class="woocommerce-orders-table__header"><?php esc_html_e( 'Zamówienie', 'sell-ai-returns' ); ?></th>
						<th class="woocommerce-orders-table__header"><?php esc_html_e( 'Typ', 'sell-ai-returns' ); ?></th>
						<th class="woocommerce-orders-table__header"><?php esc_html_e( 'Status', 'sell-ai-returns' ); ?></th>
						<th class="woocommerce-orders-table__header"><?php esc_html_e( 'Data złożenia', 'sell-ai-returns' ); ?></th>
						<th class="woocommerce-orders-table__header"><?php esc_html_e( 'Akcje', 'sell-ai-returns' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $requests as $request ) : ?>
					<tr class="woocommerce-orders-table__row">
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Numer', 'sell-ai-returns' ); ?>">
							<a href="<?php echo esc_url( self::detail_url( $request->id ) ); ?>">
								<strong><?php echo esc_html( $request->get_formatted_number() ); ?></strong>
							</a>
						</td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Zamówienie', 'sell-ai-returns' ); ?>">
							<?php
							$wc_order = wc_get_order( $request->order_id );
							if ( $wc_order ) {
								echo '<a href="' . esc_url( $wc_order->get_view_order_url() ) . '">#' . absint( $request->order_id ) . '</a>';
							} else {
								echo '#' . absint( $request->order_id );
							}
							?>
						</td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Typ', 'sell-ai-returns' ); ?>">
							<?php echo wp_kses_post( self::type_badge( $request ) ); ?>
						</td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Status', 'sell-ai-returns' ); ?>">
							<?php echo wp_kses_post( self::status_badge( $request ) ); ?>
						</td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Data złożenia', 'sell-ai-returns' ); ?>">
							<?php
							echo esc_html(
								$request->created_at->setTimezone( wp_timezone() )
									->format( (string) get_option( 'date_format', 'd.m.Y' ) )
							);
							?>
						</td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Akcje', 'sell-ai-returns' ); ?>">
							<a href="<?php echo esc_url( self::detail_url( $request->id ) ); ?>" class="button woocommerce-button button-small">
								<?php esc_html_e( 'Szczegóły', 'sell-ai-returns' ); ?>
							</a>
						</td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			$total_pages = (int) ceil( $total / $per_page );
			if ( $total_pages > 1 ) :
				$base = wc_get_account_endpoint_url( self::ENDPOINT );
				?>
			<div style="margin-top:1em;display:flex;gap:8px;">
				<?php if ( $paged > 1 ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'rpage', $paged - 1, $base ) ); ?>" class="button">
						&larr; <?php esc_html_e( 'Poprzednia', 'sell-ai-returns' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( $paged < $total_pages ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'rpage', $paged + 1, $base ) ); ?>" class="button">
						<?php esc_html_e( 'Następna', 'sell-ai-returns' ); ?> &rarr;
					</a>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<?php endif; ?>

		</div>
		<?php
	}

	// ── Detail view ───────────────────────────────────────────────────────────

	private static function render_detail( int $request_id ): void {
		// Owned by this account and not trashed — same scope as the list view.
		$request = SellAI_Returns_Repository::get_for_customer( $request_id, get_current_user_id() );

		if ( ! $request ) {
			echo '<div class="woocommerce-message woocommerce-message--info"><p>'
				. esc_html__( 'Zgłoszenie nie zostało znalezione.', 'sell-ai-returns' )
				. '</p></div>';
			return;
		}

		$attachments = SellAI_Returns_Repository::get_attachments( $request_id );
		$status_log  = SellAI_Returns_Repository::get_status_log( $request_id );
		$shop_notes  = array_filter(
			SellAI_Returns_Repository::get_notes( $request_id ),
			static fn( array $note ) => ! empty( $note['is_customer_visible'] )
		);
		$products    = $request->get_products();
		$list_url    = wc_get_account_endpoint_url( self::ENDPOINT );
		$wc_order    = wc_get_order( $request->order_id );
		$date_fmt    = (string) get_option( 'date_format', 'd.m.Y' );
		$tz          = wp_timezone();
		?>
		<div class="sellai-returns-myaccount sellai-returns-detail">

			<p style="margin-bottom:1.5em;">
				<a href="<?php echo esc_url( $list_url ); ?>" class="button woocommerce-button button-small">
					&larr; <?php esc_html_e( 'Moje zwroty i reklamacje', 'sell-ai-returns' ); ?>
				</a>
			</p>

			<?php /* ── Header ── */ ?>
			<div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-bottom:1.5em;">
				<h2 style="margin:0;font-size:1.2em;">
					<?php echo esc_html( $request->get_formatted_number() ); ?>
				</h2>
				<?php echo wp_kses_post( self::type_badge( $request ) ); ?>
				<?php echo wp_kses_post( self::status_badge( $request ) ); ?>
				<?php $is_withdrawal = $request->legal_basis === SellAI_Returns_Request::BASIS_WITHDRAWAL; ?>
				<?php if ( $request->is_overdue() ) : ?>
					<span style="color:#c0392b;font-weight:600;font-size:.85em;">
						&#9888; <?php echo $is_withdrawal ? esc_html__( 'Termin zwrotu płatności minął', 'sell-ai-returns' ) : esc_html__( 'Termin minął', 'sell-ai-returns' ); ?>
					</span>
				<?php endif; ?>
			</div>

			<?php /* ── Info card ── */ ?>
			<table class="shop_table" style="margin-bottom:1.5em;">
				<tbody>
					<tr>
						<th style="white-space:nowrap;padding:10px 14px 10px 0;width:160px;color:#777;font-weight:600;font-size:.85em;">
							<?php esc_html_e( 'Data złożenia', 'sell-ai-returns' ); ?>
						</th>
						<td style="padding:10px 0;">
							<?php echo esc_html( $request->created_at->setTimezone( $tz )->format( $date_fmt . ' H:i' ) ); ?>
						</td>
					</tr>
					<tr>
						<th style="white-space:nowrap;padding:10px 14px 10px 0;color:#777;font-weight:600;font-size:.85em;">
							<?php esc_html_e( 'Zamówienie', 'sell-ai-returns' ); ?>
						</th>
						<td style="padding:10px 0;">
							<?php if ( $wc_order ) : ?>
								<a href="<?php echo esc_url( $wc_order->get_view_order_url() ); ?>">
									#<?php echo absint( $request->order_id ); ?>
								</a>
								&mdash; <?php echo esc_html( $wc_order->get_date_created() ? $wc_order->get_date_created()->date_i18n( $date_fmt ) : '' ); ?>
							<?php else : ?>
								#<?php echo absint( $request->order_id ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $request->deadline_at ) : ?>
					<tr>
						<th style="white-space:nowrap;padding:10px 14px 10px 0;color:#777;font-weight:600;font-size:.85em;">
							<?php echo $is_withdrawal ? esc_html__( 'Zwrot płatności do', 'sell-ai-returns' ) : esc_html__( 'Termin odpowiedzi', 'sell-ai-returns' ); ?>
						</th>
						<td style="padding:10px 0;">
							<?php
							$dl_str = $request->deadline_at->setTimezone( $tz )->format( $date_fmt );
							if ( $request->is_overdue() ) {
								echo '<span style="color:#c0392b;font-weight:600;">' . esc_html( $dl_str ) . ' &#9888;</span>';
							} else {
								echo esc_html( $dl_str );
							}
							?>
						</td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<?php /* ── Description ── */ ?>
			<?php if ( $request->description ) : ?>
			<div style="margin-bottom:1.5em;">
				<h3 style="font-size:1em;margin-bottom:.5em;"><?php echo $is_withdrawal ? esc_html__( 'Treść oświadczenia', 'sell-ai-returns' ) : esc_html__( 'Opis zgłoszenia', 'sell-ai-returns' ); ?></h3>
				<div class="sellai-returns-description" style="background:#f9f9f9;border:1px solid #e0e0e0;border-radius:4px;padding:14px 16px;font-size:.9em;line-height:1.7;">
					<?php echo esc_html( $request->description ); ?>
				</div>
			</div>
			<?php endif; ?>

			<?php /* ── Products ── */ ?>
			<?php if ( ! empty( $products ) ) :
				$has_reason = (bool) array_filter( $products, static fn( $p ) => ! empty( $p['reason'] ) );
			?>
			<div style="margin-bottom:1.5em;">
				<h3 style="font-size:1em;margin-bottom:.5em;"><?php esc_html_e( 'Produkty objęte zgłoszeniem', 'sell-ai-returns' ); ?></h3>
				<table class="shop_table" style="width:100%;border-collapse:collapse;">
					<thead>
						<tr>
							<th style="text-align:left;padding:8px 16px 8px 0;font-size:.8em;"><?php esc_html_e( 'Produkt', 'sell-ai-returns' ); ?></th>
							<th style="text-align:center;padding:8px 16px;width:90px;white-space:nowrap;font-size:.8em;"><?php esc_html_e( 'Ilość', 'sell-ai-returns' ); ?></th>
							<?php if ( $has_reason ) : ?>
							<th style="text-align:left;padding:8px 0 8px 16px;font-size:.8em;"><?php esc_html_e( 'Powód', 'sell-ai-returns' ); ?></th>
							<?php endif; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $products as $p ) : ?>
						<tr>
							<td style="vertical-align:middle;padding:10px 16px 10px 0;" data-title="<?php esc_attr_e( 'Produkt', 'sell-ai-returns' ); ?>">
								<div style="display:flex;align-items:center;gap:10px;">
									<?php if ( ! empty( $p['image'] ) ) : ?>
										<img src="<?php echo esc_url( $p['image'] ); ?>" alt=""
											style="width:44px;height:44px;object-fit:cover;border-radius:3px;flex-shrink:0;">
									<?php endif; ?>
									<div>
										<div style="font-size:.9em;font-weight:600;"><?php echo esc_html( $p['name'] ?? '' ); ?></div>
										<?php if ( ! empty( $p['sku'] ) ) : ?>
											<div style="font-size:.8em;color:#999;"><?php echo esc_html( $p['sku'] ); ?></div>
										<?php endif; ?>
									</div>
								</div>
							</td>
							<td style="text-align:center;vertical-align:middle;padding:10px 16px;white-space:nowrap;" data-title="<?php esc_attr_e( 'Ilość', 'sell-ai-returns' ); ?>">
								<?php echo absint( $p['qty_selected'] ?? $p['qty'] ?? 1 ); ?> / <?php echo absint( $p['qty_ordered'] ?? $p['qty'] ?? 1 ); ?>
							</td>
							<?php if ( $has_reason ) : ?>
							<td style="vertical-align:middle;padding:10px 0 10px 16px;font-size:.88em;color:#555;" data-title="<?php esc_attr_e( 'Powód', 'sell-ai-returns' ); ?>">
								<?php echo esc_html( self::reason_label( $p['reason'] ?? '' ) ); ?>
							</td>
							<?php endif; ?>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>

			<?php /* ── Attachments ── */ ?>
			<?php if ( ! empty( $attachments ) ) : ?>
			<div style="margin-bottom:1.5em;">
				<h3 style="font-size:1em;margin-bottom:.75em;"><?php esc_html_e( 'Załączniki', 'sell-ai-returns' ); ?></h3>
				<div style="display:flex;flex-wrap:wrap;gap:10px;">
					<?php foreach ( $attachments as $att ) : ?>
					<?php
					$is_img = str_starts_with( $att['file_type'] ?? '', 'image/' );
					$url    = SellAI_Returns_Attachments::url( (int) $att['id'] );
					$name   = $att['file_name'] ?? '';
					?>
					<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"
						style="display:inline-block;border:1px solid #e0e0e0;border-radius:6px;overflow:hidden;text-decoration:none;">
						<?php if ( $is_img ) : ?>
							<img src="<?php echo esc_url( $url ); ?>" alt="<?php echo esc_attr( $name ); ?>"
								style="width:80px;height:80px;object-fit:cover;display:block;">
						<?php else : ?>
							<span style="display:flex;align-items:center;justify-content:center;width:80px;height:80px;font-size:28px;background:#f5f5f5;">📄</span>
						<?php endif; ?>
						<span style="display:block;padding:4px 6px;font-size:.68em;color:#555;max-width:80px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:center;">
							<?php echo esc_html( $name ); ?>
						</span>
					</a>
					<?php endforeach; ?>
				</div>
			</div>
			<?php endif; ?>

			<?php /* ── Notes the shop marked "Widoczna dla klienta" ── */ ?>
			<?php if ( ! empty( $shop_notes ) ) : ?>
			<div style="margin-bottom:1.5em;">
				<h3 style="font-size:1em;margin-bottom:.75em;"><?php esc_html_e( 'Wiadomości od sklepu', 'sell-ai-returns' ); ?></h3>
				<?php foreach ( $shop_notes as $note ) : ?>
				<?php
				$note_dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $note['created_at'], new DateTimeZone( 'UTC' ) );
				?>
				<div style="margin-bottom:10px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:4px;padding:10px 14px;">
					<div style="font-size:.8em;color:#999;margin-bottom:3px;"><?php echo esc_html( $note_dt ? $note_dt->setTimezone( $tz )->format( $date_fmt . ' H:i' ) : '' ); ?></div>
					<div class="sellai-returns-description" style="font-size:.88em;color:#555;"><?php echo esc_html( $note['content'] ); ?></div>
				</div>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>

			<?php /* ── Status history ── */ ?>
			<?php if ( ! empty( $status_log ) ) : ?>
			<div style="margin-bottom:1.5em;">
				<h3 style="font-size:1em;margin-bottom:.75em;"><?php esc_html_e( 'Historia zgłoszenia', 'sell-ai-returns' ); ?></h3>
				<div style="position:relative;padding-left:20px;border-left:2px solid #e0e0e0;">
					<?php foreach ( $status_log as $entry ) : ?>
					<?php
					$changed_dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $entry['changed_at'], new DateTimeZone( 'UTC' ) );
					$changed_str = $changed_dt ? $changed_dt->setTimezone( $tz )->format( $date_fmt . ' H:i' ) : '';
					$fake_req = new SellAI_Returns_Request();
					$fake_req->status = $entry['new_status'];
					?>
					<div style="position:relative;margin-bottom:18px;">
						<span style="position:absolute;left:-26px;top:3px;width:10px;height:10px;border-radius:50%;background:#e0e0e0;border:2px solid #fff;box-shadow:0 0 0 2px #e0e0e0;"></span>
						<div style="font-size:.8em;color:#999;margin-bottom:3px;"><?php echo esc_html( $changed_str ); ?></div>
						<div style="font-size:.88em;">
							<?php if ( $entry['old_status'] ) : ?>
								<span style="color:#999;"><?php echo esc_html( $fake_req->get_status_label() ); // reuse for old? no — show transition ?></span>
							<?php endif; ?>
							<?php echo wp_kses_post( self::status_badge( $fake_req ) ); ?>
						</div>
						<?php /* status_log.note is an internal staff note — never shown to the customer. */ ?>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
			<?php endif; ?>

			<p>
				<a href="<?php echo esc_url( $list_url ); ?>" class="button woocommerce-button">
					&larr; <?php esc_html_e( 'Wróć do listy zgłoszeń', 'sell-ai-returns' ); ?>
				</a>
			</p>

		</div>
		<?php
	}

	// ── Orders list action ────────────────────────────────────────────────────

	/**
	 * @param array<string, array{url: string, name: string}> $actions
	 * @param WC_Order $order
	 * @return array<string, array{url: string, name: string}>
	 */
	public static function add_orders_list_action( array $actions, WC_Order $order ): array {
		$button = self::account_button( $order );
		if ( $button ) {
			$actions['sellai_return'] = $button;
		}

		return $actions;
	}

	/**
	 * Renders the button (and any filed withdrawal) below the order table on the
	 * single-order view. The checkout thank-you page has its own withdrawal box.
	 */
	public static function add_order_detail_button( WC_Order $order ): void {
		if ( is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		$filed  = SellAI_Returns_Withdrawal::is_enabled() ? SellAI_Returns_Withdrawal::get_withdrawals( $order->get_id() ) : [];
		$button = self::account_button( $order );
		if ( $button && ! SellAI_Returns_Withdrawal::is_enabled() ) {
			$button['name'] = __( 'Złóż zwrot lub reklamację', 'sell-ai-returns' );
		}

		if ( ! $filed && ! $button ) {
			return;
		}
		?>
		<div style="margin-top:20px;">
			<?php foreach ( $filed as $request ) : ?>
				<p>
					<?php
					printf(
						/* translators: 1: date and time, 2: request number, 3: request status */
						esc_html__( 'Oświadczenie o odstąpieniu od umowy złożone %1$s (zgłoszenie %2$s, status: %3$s).', 'sell-ai-returns' ),
						esc_html( $request->created_at->setTimezone( wp_timezone() )->format( 'd.m.Y H:i' ) ),
						esc_html( $request->get_formatted_number() ),
						esc_html( $request->get_status_label() )
					);
					?>
				</p>
			<?php endforeach; ?>
			<?php if ( $button ) : ?>
				<a href="<?php echo esc_url( $button['url'] ); ?>" class="button wc-forward"><?php echo esc_html( $button['name'] ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * The My Account button for an order, or null when none applies.
	 *
	 * With the withdrawal module on: while withdrawal is possible the button opens
	 * the form's choice screen; afterwards completed orders get a complaint-only
	 * button. Otherwise the original "Zwrot / Reklamacja" button on completed orders.
	 *
	 * @return array{url: string, name: string}|null
	 */
	private static function account_button( WC_Order $order ): ?array {
		if ( SellAI_Returns_Withdrawal::is_enabled() && SellAI_Returns_Withdrawal::show_account_buttons() ) {
			if ( SellAI_Returns_Withdrawal::is_open( $order ) ) {
				$url  = SellAI_Returns_Withdrawal::form_url( $order );
				$name = SellAI_Returns_Withdrawal::button_label();
			} elseif ( $order->get_status() === 'completed' ) {
				$url  = SellAI_Returns_Withdrawal::form_url( $order, 'complaint' );
				$name = __( 'Złóż reklamację', 'sell-ai-returns' );
			} else {
				return null;
			}
		} elseif ( $order->get_status() === 'completed' ) {
			$url  = SellAI_Returns_Withdrawal::form_url( $order, SellAI_Returns_Withdrawal::is_enabled() ? 'complaint' : '' );
			$name = __( 'Zwrot / Reklamacja', 'sell-ai-returns' );
		} else {
			return null;
		}

		return $url !== '' ? [ 'url' => $url, 'name' => $name ] : null;
	}

	private static function detail_url( int $request_id ): string {
		return wc_get_account_endpoint_url( self::ENDPOINT ) . $request_id;
	}

	private static function reason_label( string $reason ): string {
		return match ( $reason ) {
			'defect'          => __( 'Wada / uszkodzenie towaru', 'sell-ai-returns' ),
			'damage'          => __( 'Uszkodzenie w transporcie', 'sell-ai-returns' ),
			'wrong_item'      => __( 'Pomyłka — zły towar', 'sell-ai-returns' ),
			'missing_item'    => __( 'Brakujące elementy / akcesoria', 'sell-ai-returns' ),
			'not_as_described'=> __( 'Niezgodność z opisem', 'sell-ai-returns' ),
			'mind_change'     => __( 'Zmiana decyzji (odstąpienie)', 'sell-ai-returns' ),
			'other'           => __( 'Inne', 'sell-ai-returns' ),
			default           => $reason,
		};
	}

	private static function type_badge( SellAI_Returns_Request $request ): string {
		$colors = [
			SellAI_Returns_Request::BASIS_WITHDRAWAL       => '#2563eb',
			SellAI_Returns_Request::BASIS_WARRANTY         => '#d97706',
			SellAI_Returns_Request::BASIS_TRANSPORT_DAMAGE => '#7c3aed',
			SellAI_Returns_Request::BASIS_OTHER            => '#6b7280',
			SellAI_Returns_Request::BASIS_GUARANTEE        => '#059669',
			SellAI_Returns_Request::BASIS_MIXED            => '#0891b2',
		];

		$color = $colors[ $request->legal_basis ] ?? '#6b7280';

		return sprintf(
			'<span style="display:inline-block;background:%s;color:#fff;font-size:11px;font-weight:600;padding:2px 8px;border-radius:3px;">%s</span>',
			esc_attr( $color ),
			esc_html( $request->get_type_label() )
		);
	}

	private static function status_badge( SellAI_Returns_Request $request ): string {
		$colors = [
			SellAI_Returns_Request::STATUS_PENDING   => '#f39c12',
			SellAI_Returns_Request::STATUS_IN_REVIEW => '#3498db',
			SellAI_Returns_Request::STATUS_ACCEPTED  => '#27ae60',
			SellAI_Returns_Request::STATUS_REJECTED  => '#e74c3c',
			SellAI_Returns_Request::STATUS_CLOSED    => '#95a5a6',
		];

		$color = $colors[ $request->status ] ?? '#95a5a6';

		return sprintf(
			'<span style="display:inline-block;max-width:100%%;box-sizing:border-box;background:%s;color:#fff;font-size:11px;font-weight:600;padding:2px 8px;border-radius:3px;vertical-align:middle;">%s</span>',
			esc_attr( $color ),
			esc_html( $request->get_status_label() )
		);
	}
}

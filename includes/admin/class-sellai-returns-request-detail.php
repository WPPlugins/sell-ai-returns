<?php
/**
 * Admin detail view for a single return/complaint request.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Request_Detail
 *
 * Renders the full detail page and handles admin_post_* form submissions
 * for status updates, note addition, and note deletion.
 */
class SellAI_Returns_Request_Detail {

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function init(): void {
		add_action( 'admin_post_sellai_returns_update_status', [ __CLASS__, 'handle_status_update' ] );
		add_action( 'admin_post_sellai_returns_add_note',      [ __CLASS__, 'handle_add_note' ] );
		add_action( 'admin_post_sellai_returns_delete_note',   [ __CLASS__, 'handle_delete_note' ] );
	}

	// ── Main render ───────────────────────────────────────────────────────────

	public static function render( int $id ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Nie masz uprawnień do tej strony.', 'sell-ai-returns' ) );
		}

		$request = SellAI_Returns_Repository::get( $id );

		if ( ! $request ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>'
				. esc_html__( 'Nie znaleziono zgłoszenia.', 'sell-ai-returns' )
				. '</p></div></div>';
			return;
		}

		$status_log  = SellAI_Returns_Repository::get_status_log( $id );
		$notes       = SellAI_Returns_Repository::get_notes( $id );
		$attachments = SellAI_Returns_Repository::get_attachments( $id );
		$order       = wc_get_order( $request->order_id );

		$back_url    = admin_url( 'admin.php?page=sellai-returns' );
		$updated     = ! empty( $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification

		self::render_page( $request, $order, $status_log, $notes, $attachments, $back_url, $updated );
	}

	// ── admin_post handlers ───────────────────────────────────────────────────

	public static function handle_status_update(): void {
		$id = (int) ( $_POST['request_id'] ?? 0 ); // phpcs:ignore

		check_admin_referer( 'sellai_returns_update_status_' . $id );

		if ( ! current_user_can( 'manage_woocommerce' ) || $id <= 0 ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ) );
		}

		$request = SellAI_Returns_Repository::get( $id );
		if ( ! $request ) {
			wp_die( esc_html__( 'Nie znaleziono zgłoszenia.', 'sell-ai-returns' ) );
		}

		$new_status = sanitize_key( wp_unslash( $_POST['new_status'] ?? '' ) ); // phpcs:ignore
		$note       = sanitize_textarea_field( wp_unslash( $_POST['status_note'] ?? '' ) ); // phpcs:ignore

		if ( ! in_array( $new_status, SellAI_Returns_Request::get_all_statuses(), true ) ) {
			wp_safe_redirect( self::detail_url( $id, 'invalid_status' ) );
			exit;
		}

		if ( $new_status !== $request->status ) {
			$data = [ 'status' => $new_status ];
			if ( in_array( $new_status, SellAI_Returns_Request::get_terminal_statuses(), true ) ) {
				$data['resolved_at'] = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' );
			}

			SellAI_Returns_Repository::update( $id, $data );
			SellAI_Returns_Repository::log_status_change( $id, $request->status, $new_status, get_current_user_id(), $note );

			$updated_request = SellAI_Returns_Repository::get( $id );
			do_action( 'sellai_returns_request_status_changed', $id, $request->status, $new_status, $updated_request );
		}

		wp_safe_redirect( self::detail_url( $id, 'updated' ) );
		exit;
	}

	public static function handle_add_note(): void {
		$id = (int) ( $_POST['request_id'] ?? 0 ); // phpcs:ignore

		check_admin_referer( 'sellai_returns_add_note_' . $id );

		if ( ! current_user_can( 'manage_woocommerce' ) || $id <= 0 ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ) );
		}

		$content             = sanitize_textarea_field( wp_unslash( $_POST['note_content'] ?? '' ) ); // phpcs:ignore
		$is_customer_visible = ! empty( $_POST['is_customer_visible'] ) ? 1 : 0; // phpcs:ignore

		if ( ! empty( trim( $content ) ) ) {
			SellAI_Returns_Repository::insert_note( $id, [
				'content'             => $content,
				'is_customer_visible' => $is_customer_visible,
				'author_id'           => get_current_user_id(),
			] );
		}

		wp_safe_redirect( self::detail_url( $id, 'updated' ) );
		exit;
	}

	public static function handle_delete_note(): void {
		$note_id    = (int) ( $_POST['note_id'] ?? 0 ); // phpcs:ignore
		$request_id = (int) ( $_POST['request_id'] ?? 0 ); // phpcs:ignore

		check_admin_referer( 'sellai_returns_delete_note_' . $note_id );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ) );
		}

		SellAI_Returns_Repository::delete_note( $note_id );

		wp_safe_redirect( self::detail_url( $request_id, 'updated' ) );
		exit;
	}

	// ── Refund panel ──────────────────────────────────────────────────────────

	/**
	 * Per-product reason labels (slug => label).
	 *
	 * @return array<string,string>
	 */
	public static function reason_labels(): array {
		return [
			'defect'           => __( 'Wada / uszkodzenie towaru', 'sell-ai-returns' ),
			'damage'           => __( 'Uszkodzenie w transporcie', 'sell-ai-returns' ),
			'wrong_item'       => __( 'Pomyłka — zły towar', 'sell-ai-returns' ),
			'missing_item'     => __( 'Brakujące elementy / akcesoria', 'sell-ai-returns' ),
			'not_as_described' => __( 'Niezgodność z opisem', 'sell-ai-returns' ),
			'mind_change'      => __( 'Zmiana decyzji (odstąpienie)', 'sell-ai-returns' ),
			'other'            => __( 'Inne', 'sell-ai-returns' ),
		];
	}

	private static function render_refund_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		$ok  = ! empty( $_GET['refund_ok'] );
		$err = ! empty( $_GET['refund_error'] );
		// phpcs:enable
		if ( ! $ok && ! $err ) {
			return;
		}
		$key = 'sellai_returns_refund_msg_' . get_current_user_id();
		$msg = (string) get_transient( $key );
		delete_transient( $key );

		if ( $ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Zwrot został utworzony w zamówieniu WooCommerce.', 'sell-ai-returns' ) . '</p></div>';
		} else {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $msg !== '' ? $msg : __( 'Nie udało się utworzyć zwrotu.', 'sell-ai-returns' ) ) . '</p></div>';
		}
	}

	/**
	 * Card: refund + restock for this request (and the history of refunds made).
	 *
	 * @param mixed $order WC_Order|false
	 */
	private static function render_refund_panel( SellAI_Returns_Request $request, $order ): void {
		$settings = SellAI_Returns_Refunds::settings();
		$done     = SellAI_Returns_Refunds::refunded_by_request( $request );

		if ( $settings['mode'] === SellAI_Returns_Refunds::MODE_OFF && empty( $done['refunds'] ) ) {
			return;
		}

		$currency = $order instanceof WC_Order ? $order->get_currency() : '';
		?>
		<div class="sa-card" id="sellai-returns-refund">
			<h2><?php esc_html_e( 'Zwrot środków i stan magazynowy', 'sell-ai-returns' ); ?></h2>

			<?php if ( ! empty( $done['refunds'] ) ) : ?>
				<table class="widefat striped" style="margin-bottom:16px;">
					<thead><tr>
						<th><?php esc_html_e( 'Zwrot', 'sell-ai-returns' ); ?></th>
						<th><?php esc_html_e( 'Data', 'sell-ai-returns' ); ?></th>
						<th><?php esc_html_e( 'Kwota', 'sell-ai-returns' ); ?></th>
						<th><?php esc_html_e( 'Pozycje', 'sell-ai-returns' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $done['refunds'] as $refund ) : ?>
						<tr>
							<td>
								<?php if ( $order instanceof WC_Order ) : ?>
									<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo absint( $refund->get_id() ); ?></a>
								<?php else : ?>
									#<?php echo absint( $refund->get_id() ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $refund->get_date_created() ? $refund->get_date_created()->date_i18n( (string) get_option( 'date_format', 'd.m.Y' ) . ' H:i' ) : '—' ); ?></td>
							<td><?php echo wp_kses_post( wc_price( (float) $refund->get_amount(), [ 'currency' => $refund->get_currency() ] ) ); ?></td>
							<td>
								<?php
								$parts = [];
								foreach ( $refund->get_items() as $ritem ) {
									$parts[] = $ritem->get_name() . ' ×' . abs( (int) $ritem->get_quantity() );
								}
								echo esc_html( implode( ', ', $parts ) ?: '—' );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php
			if ( $settings['mode'] === SellAI_Returns_Refunds::MODE_OFF ) {
				echo '</div>';
				return;
			}

			if ( $request->status === SellAI_Returns_Request::STATUS_REJECTED ) {
				echo '<p style="color:#777;">' . esc_html__( 'Zgłoszenie odrzucone — zwrot środków jest niedostępny.', 'sell-ai-returns' ) . '</p>';
				if ( ! empty( $done['refunds'] ) ) {
					echo '<p style="color:#b45309;">&#9888; ' . esc_html__( 'Dla tego zgłoszenia wykonano już zwrot. Odrzucenie zgłoszenia go nie cofa — w razie potrzeby usuń zwrot ręcznie w zamówieniu WooCommerce.', 'sell-ai-returns' ) . '</p>';
				}
				echo '</div>';
				return;
			}

			if ( ! $order instanceof WC_Order ) {
				echo '<p style="color:#777;">' . esc_html__( 'Zamówienie powiązane ze zgłoszeniem nie istnieje — zwrot jest niemożliwy.', 'sell-ai-returns' ) . '</p></div>';
				return;
			}

			$plan       = SellAI_Returns_Refunds::build_plan( $request, $order );
			$is_return  = $request->request_type === SellAI_Returns_Request::TYPE_RETURN;
			$resolution = $request->requested_resolution;
			$has_lines  = ! empty( array_filter( $plan['lines'], static fn( $l ) => $l['qty_max'] > 0 || $l['amount_max'] > 0 ) );
			$reasons    = self::reason_labels();
			$decimals   = wc_get_price_decimals();
			$money_on   = $settings['amount'];
			$restock_on = $settings['restock'];

			foreach ( $plan['warnings'] as $warning ) {
				echo '<p style="color:#b45309;margin:0 0 8px;">&#9888; ' . esc_html( $warning ) . '</p>';
			}
			foreach ( (array) ( $plan['notes'] ?? [] ) as $plan_note ) {
				echo '<p style="color:#1a5276;margin:0 0 8px;">&#9432; ' . esc_html( (string) $plan_note ) . '</p>';
			}

			if ( ! $has_lines && empty( $plan['shipping'] ) ) {
				echo '<p style="color:#777;">' . esc_html__( 'Wszystkie pozycje zgłoszenia zostały już zwrócone.', 'sell-ai-returns' ) . '</p></div>';
				return;
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sellai-returns-refund-form"
				data-decimals="<?php echo (int) $decimals; ?>"
				data-is-return="<?php echo $is_return ? '1' : '0'; ?>">
				<input type="hidden" name="action" value="sellai_returns_create_refund">
				<input type="hidden" name="request_id" value="<?php echo absint( $request->id ); ?>">
				<?php wp_nonce_field( 'sellai_returns_create_refund_' . $request->id ); ?>

				<?php if ( ! $is_return ) : ?>
					<p>
						<label for="sr-refund-resolution" style="font-weight:600;margin-right:8px;"><?php esc_html_e( 'Sposób rozpatrzenia reklamacji', 'sell-ai-returns' ); ?></label>
						<select id="sr-refund-resolution" name="resolution" class="sellai-returns-refund-resolution">
							<option value=""><?php esc_html_e( '— wybierz —', 'sell-ai-returns' ); ?></option>
							<option value="<?php echo esc_attr( SellAI_Returns_Request::RESOLUTION_REFUND ); ?>" <?php selected( $resolution, SellAI_Returns_Request::RESOLUTION_REFUND ); ?>><?php esc_html_e( 'Zwrot pieniędzy (odstąpienie od umowy)', 'sell-ai-returns' ); ?></option>
							<option value="<?php echo esc_attr( SellAI_Returns_Request::RESOLUTION_PRICE_REDUCTION ); ?>" <?php selected( $resolution, SellAI_Returns_Request::RESOLUTION_PRICE_REDUCTION ); ?>><?php esc_html_e( 'Obniżenie ceny (bez zwrotu towaru)', 'sell-ai-returns' ); ?></option>
							<option value="<?php echo esc_attr( SellAI_Returns_Request::RESOLUTION_REPAIR ); ?>" <?php selected( $resolution, SellAI_Returns_Request::RESOLUTION_REPAIR ); ?>><?php esc_html_e( 'Naprawa', 'sell-ai-returns' ); ?></option>
							<option value="<?php echo esc_attr( SellAI_Returns_Request::RESOLUTION_REPLACEMENT ); ?>" <?php selected( $resolution, SellAI_Returns_Request::RESOLUTION_REPLACEMENT ); ?>><?php esc_html_e( 'Wymiana towaru', 'sell-ai-returns' ); ?></option>
						</select>
					</p>
					<p class="description sellai-returns-refund-norefund" style="display:none;color:#777;"><?php esc_html_e( 'Przy naprawie i wymianie nie ma zwrotu środków ani przywrócenia stanu.', 'sell-ai-returns' ); ?></p>
				<?php endif; ?>

				<table class="widefat sellai-returns-refund-table" style="margin-bottom:12px;">
					<thead><tr>
						<th><?php esc_html_e( 'Produkt', 'sell-ai-returns' ); ?></th>
						<th style="width:90px;"><?php esc_html_e( 'Ilość', 'sell-ai-returns' ); ?></th>
						<th style="width:130px;"><?php esc_html_e( 'Kwota brutto', 'sell-ai-returns' ); ?></th>
						<th style="width:110px;"><?php esc_html_e( 'Na stan', 'sell-ai-returns' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $plan['lines'] as $item_id => $line ) :
						$disabled = $line['qty_max'] <= 0 && $line['amount_max'] <= 0;
					?>
						<tr class="sellai-returns-refund-line" data-unit="<?php echo esc_attr( (string) $line['unit_gross'] ); ?>" data-max="<?php echo esc_attr( (string) $line['amount_max'] ); ?>">
							<td>
								<?php echo esc_html( $line['name'] ); ?>
								<?php if ( isset( $reasons[ $line['reason'] ] ) ) : ?>
									<br><span style="font-size:11px;color:#1a5276;"><?php echo esc_html( $reasons[ $line['reason'] ] ); ?></span>
								<?php endif; ?>
								<?php if ( $disabled ) : ?>
									<br><span style="font-size:11px;color:#777;"><?php esc_html_e( 'Już zwrócono', 'sell-ai-returns' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<input type="number" class="small-text sellai-returns-refund-qty" name="refund_items[<?php echo absint( $item_id ); ?>][qty]"
									min="0" max="<?php echo (int) $line['qty_max']; ?>" value="<?php echo (int) $line['qty']; ?>" <?php disabled( $line['qty_max'] <= 0 ); ?>>
								<span style="font-size:11px;color:#777;">/ <?php echo (int) $line['qty_max']; ?></span>
							</td>
							<td>
								<input type="text" inputmode="decimal" class="small-text sellai-returns-refund-amount" style="width:90px;"
									name="refund_items[<?php echo absint( $item_id ); ?>][amount]"
									value="<?php echo esc_attr( wc_format_decimal( $line['amount'], $decimals ) ); ?>" <?php disabled( ! $money_on || $line['amount_max'] <= 0 ); ?>>
							</td>
							<td>
								<?php if ( $line['manages_stock'] ) : ?>
									<label><input type="checkbox" class="sellai-returns-refund-restock" name="refund_items[<?php echo absint( $item_id ); ?>][restock]" value="1"
										<?php checked( $line['restock'] ); ?> <?php disabled( ! $restock_on || $line['qty_max'] <= 0 ); ?>> <?php esc_html_e( 'Przywróć', 'sell-ai-returns' ); ?></label>
								<?php else : ?>
									<span style="font-size:11px;color:#777;"><?php esc_html_e( 'Bez zarządzania stanem', 'sell-ai-returns' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<?php foreach ( $plan['shipping'] as $ship_id => $ship ) : ?>
						<tr class="sellai-returns-refund-shipping">
							<td colspan="2">
								<label><input type="checkbox" class="sellai-returns-refund-ship-include" name="refund_shipping[<?php echo absint( $ship_id ); ?>][include]" value="1" <?php checked( $ship['include'] ); ?> <?php disabled( ! $money_on ); ?>>
								<?php
								/* translators: %s: shipping method name */
								printf( esc_html__( 'Zwróć koszt dostawy: %s', 'sell-ai-returns' ), esc_html( $ship['name'] ) );
								?></label>
								<?php if ( $plan['whole_order_withdrawal'] ) : ?>
									<br><span style="font-size:11px;color:#777;"><?php esc_html_e( 'Odstąpienie od całego zamówienia — sprzedawca zwraca koszt najtańszej oferowanej dostawy (art. 32 UPK).', 'sell-ai-returns' ); ?></span>
								<?php endif; ?>
							</td>
							<td colspan="2">
								<input type="text" inputmode="decimal" class="small-text sellai-returns-refund-ship-amount" style="width:90px;"
									name="refund_shipping[<?php echo absint( $ship_id ); ?>][amount]"
									value="<?php echo esc_attr( wc_format_decimal( $ship['amount'], $decimals ) ); ?>" <?php disabled( ! $money_on ); ?>>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
					<tfoot><tr>
						<th colspan="2" style="text-align:right;"><?php esc_html_e( 'Razem do zwrotu', 'sell-ai-returns' ); ?></th>
						<th colspan="2"><strong class="sellai-returns-refund-total" data-currency="<?php echo esc_attr( $currency ); ?>">—</strong></th>
					</tr></tfoot>
				</table>

				<p style="font-size:12px;color:#777;">
					<?php if ( ! $money_on ) : ?>
						<?php esc_html_e( 'Zwrot kwoty jest wyłączony w ustawieniach — zostanie utworzony refund na 0 zł z ilościami (tylko przywrócenie stanu).', 'sell-ai-returns' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'Zwrot zostanie zarejestrowany w WooCommerce jako ręczny — środki przelej klientowi samodzielnie.', 'sell-ai-returns' ); ?>
						<span class="sa-pill" style="background:#fef3c7;color:#92400e;"><?php esc_html_e( 'Zwrot przez bramkę płatności — wkrótce w Pro', 'sell-ai-returns' ); ?></span>
					<?php endif; ?>
				</p>

				<button type="submit" class="button button-primary sellai-returns-delete-link"
					data-confirm="<?php esc_attr_e( 'Utworzyć zwrot w zamówieniu WooCommerce? Tej operacji nie można cofnąć z poziomu wtyczki.', 'sell-ai-returns' ); ?>">
					<?php esc_html_e( 'Zwróć środki i przywróć stan', 'sell-ai-returns' ); ?>
				</button>
			</form>
		</div>
		<?php
	}

	// ── Page render ───────────────────────────────────────────────────────────

	private static function render_page(
		SellAI_Returns_Request $request,
		mixed $order,
		array $status_log,
		array $notes,
		array $attachments,
		string $back_url,
		bool $updated
	): void {
		$status_colors = [
			SellAI_Returns_Request::STATUS_PENDING   => '#f39c12',
			SellAI_Returns_Request::STATUS_IN_REVIEW => '#3498db',
			SellAI_Returns_Request::STATUS_ACCEPTED  => '#27ae60',
			SellAI_Returns_Request::STATUS_REJECTED  => '#e74c3c',
			SellAI_Returns_Request::STATUS_CLOSED    => '#95a5a6',
		];
		$status_color = $status_colors[ $request->status ] ?? '#95a5a6';
		?>
		<div class="wrap sellai-returns-admin-wrap">

			<?php /* ── Topbar ── */ ?>
			<div class="sa-topbar">
				<div class="sa-topbar-left">
					<a href="<?php echo esc_url( $back_url ); ?>" class="sa-topbar-back">
						&larr; <?php esc_html_e( 'Wszystkie zgłoszenia', 'sell-ai-returns' ); ?>
					</a>
					<h1>
						<?php echo esc_html( $request->get_formatted_number() ); ?>
						<span style="display:inline-block;background:<?php echo esc_attr( $status_color ); ?>;color:#fff;font-size:12px;font-weight:600;padding:3px 10px;border-radius:4px;vertical-align:middle;margin-left:8px;">
							<?php echo esc_html( $request->get_status_label() ); ?>
						</span>
						<?php if ( $request->is_overdue() ) : ?>
							<span style="color:#c0392b;font-size:13px;margin-left:6px;">&#9888; <?php esc_html_e( 'Po terminie', 'sell-ai-returns' ); ?></span>
						<?php endif; ?>
					</h1>
				</div>
			</div>
			<hr class="wp-header-end">

			<?php if ( $updated ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Zgłoszenie zaktualizowane.', 'sell-ai-returns' ); ?></p>
				</div>
			<?php endif; ?>

			<?php self::render_refund_notices(); ?>

			<?php /* ── Two-column layout ── */ ?>
			<div class="sellai-returns-detail-layout">

				<?php /* ═══ MAIN COLUMN ═══ */ ?>
				<div class="sellai-returns-detail-main">

					<?php /* ── Request info ── */ ?>
					<?php $is_withdrawal = $request->legal_basis === SellAI_Returns_Request::BASIS_WITHDRAWAL; ?>
					<div class="sa-card">
						<h2><?php echo $is_withdrawal ? esc_html__( 'Oświadczenie o odstąpieniu od umowy', 'sell-ai-returns' ) : esc_html__( 'Szczegóły zgłoszenia', 'sell-ai-returns' ); ?></h2>
						<?php if ( $is_withdrawal ) : ?>
							<div class="notice notice-info inline" style="margin:0 0 12px;"><p>
								<?php esc_html_e( 'Odstąpienie jest skuteczne z chwilą złożenia oświadczenia i nie wymaga akceptacji. Zwróć płatność w terminie poniżej — możesz wstrzymać się ze zwrotem do otrzymania towaru lub dowodu jego odesłania.', 'sell-ai-returns' ); ?>
							</p></div>
						<?php endif; ?>
						<table class="sellai-returns-info-table">
							<?php if ( $is_withdrawal ) : ?>
								<?php self::info_row( __( 'Rodzaj', 'sell-ai-returns' ), __( 'Odstąpienie od umowy', 'sell-ai-returns' ) ); ?>
								<?php self::info_row( __( 'Podstawa prawna', 'sell-ai-returns' ), __( 'art. 27 ustawy o prawach konsumenta', 'sell-ai-returns' ) ); ?>
							<?php else : ?>
								<?php self::info_row( __( 'Rodzaj', 'sell-ai-returns' ),        $request->get_type_label() ); ?>
								<?php self::info_row( __( 'Podstawa prawna', 'sell-ai-returns' ), $request->get_basis_label() ); ?>
							<?php endif; ?>
							<?php self::info_row( $is_withdrawal ? __( 'Data i godzina złożenia', 'sell-ai-returns' ) : __( 'Data zgłoszenia', 'sell-ai-returns' ),
								$request->created_at->setTimezone( wp_timezone() )
									->format( (string) get_option( 'date_format', 'd.m.Y' ) . ' H:i' )
							); ?>
							<?php if ( $request->deadline_at ) : ?>
								<?php
								$dl_str = $request->deadline_at->setTimezone( wp_timezone() )
									->format( (string) get_option( 'date_format', 'd.m.Y' ) );
								self::info_row(
									$is_withdrawal ? __( 'Zwrot płatności do', 'sell-ai-returns' ) : __( 'Termin odpowiedzi', 'sell-ai-returns' ),
									$request->is_overdue()
										? '<span style="color:#c0392b;font-weight:600;">' . esc_html( $dl_str ) . ' &#9888;</span>'
										: esc_html( $dl_str ),
									true
								);
								?>
							<?php endif; ?>
							<?php if ( $request->resolved_at ) : ?>
								<?php self::info_row( __( 'Rozpatrzono', 'sell-ai-returns' ),
									$request->resolved_at->setTimezone( wp_timezone() )
										->format( (string) get_option( 'date_format', 'd.m.Y' ) . ' H:i' )
								); ?>
							<?php endif; ?>
						</table>

						<?php if ( ! empty( $request->subject ) ) : ?>
							<p style="margin:12px 0 4px;font-weight:600;"><?php esc_html_e( 'Temat', 'sell-ai-returns' ); ?></p>
							<p style="margin:0;"><?php echo esc_html( $request->subject ); ?></p>
						<?php endif; ?>

						<p style="margin:12px 0 4px;font-weight:600;"><?php echo $is_withdrawal ? esc_html__( 'Treść oświadczenia', 'sell-ai-returns' ) : esc_html__( 'Opis', 'sell-ai-returns' ); ?></p>
						<div class="sellai-returns-description"><?php echo nl2br( esc_html( $request->description ) ); ?></div>
					</div>

					<?php /* ── Products ── */ ?>
					<?php $products = $request->get_products(); ?>
					<?php if ( ! empty( $products ) ) : ?>
					<div class="sa-card">
						<h2><?php esc_html_e( 'Produkty objęte zgłoszeniem', 'sell-ai-returns' ); ?></h2>
						<div class="sellai-returns-products-grid">
							<?php foreach ( $products as $prod ) :
								$image        = ! empty( $prod['image'] ) ? $prod['image'] : '';
								$name         = $prod['name'] ?? '';
								$sku          = $prod['sku'] ?? '';
								$qty_selected = (int) ( $prod['qty_selected'] ?? 1 );
								$qty_ordered  = (int) ( $prod['qty_ordered'] ?? 1 );
								$price        = isset( $prod['price'] ) ? wc_price( (float) $prod['price'] ) : '';
							?>
								<div class="sellai-returns-product-card">
									<div class="sellai-returns-product-thumb">
										<?php if ( $image ) : ?>
											<img src="<?php echo esc_url( $image ); ?>" alt="<?php echo esc_attr( $name ); ?>">
										<?php else : ?>
											<span class="dashicons dashicons-cart"></span>
										<?php endif; ?>
									</div>
									<div class="sellai-returns-product-info">
										<div class="sellai-returns-product-name"><?php echo esc_html( $name ); ?></div>
										<?php if ( $sku ) : ?>
											<div class="sellai-returns-product-meta">SKU: <?php echo esc_html( $sku ); ?></div>
										<?php endif; ?>
										<div class="sellai-returns-product-meta">
											<?php
											printf(
												/* translators: 1: qty selected, 2: qty ordered */
												esc_html__( 'Ilość: %1$d z %2$d', 'sell-ai-returns' ),
												(int) $qty_selected,
												(int) $qty_ordered
											);
											?>
										</div>
										<?php if ( $price ) : ?>
											<div class="sellai-returns-product-price"><?php echo wp_kses_post( $price ); ?></div>
										<?php endif; ?>
										<?php
										$reason_key    = $prod['reason'] ?? '';
										$reason_labels = self::reason_labels();
										if ( ! empty( $reason_key ) && isset( $reason_labels[ $reason_key ] ) ) :
										?>
											<div class="sellai-returns-product-meta" style="margin-top:5px;">
												<span style="display:inline-block;background:#e8f4fc;color:#1a5276;font-size:10px;font-weight:600;padding:2px 6px;border-radius:3px;">
													<?php echo esc_html( $reason_labels[ $reason_key ] ); ?>
												</span>
											</div>
										<?php endif; ?>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
					<?php endif; ?>

					<?php /* ── Order & customer info ── */ ?>
					<div class="sa-card">
						<h2><?php esc_html_e( 'Zamówienie i klient', 'sell-ai-returns' ); ?></h2>
						<table class="sellai-returns-info-table">
							<?php self::info_row(
								__( 'Klient', 'sell-ai-returns' ),
								esc_html( $request->customer_name )
								. ( $request->customer_email ? ' &mdash; <a href="mailto:' . esc_attr( $request->customer_email ) . '">' . esc_html( $request->customer_email ) . '</a>' : '' ),
								true
							); ?>
							<?php if ( $order ) : ?>
								<?php self::info_row(
									__( 'Zamówienie', 'sell-ai-returns' ),
									'<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . absint( $request->order_id ) . '</a>',
									true
								); ?>
								<?php self::info_row( __( 'Status zamówienia', 'sell-ai-returns' ),   wc_get_order_status_name( $order->get_status() ) ); ?>
								<?php self::info_row( __( 'Wartość zamówienia', 'sell-ai-returns' ),    $order->get_formatted_order_total(), true ); ?>
								<?php self::info_row( __( 'Data zamówienia', 'sell-ai-returns' ),
									$order->get_date_created()
										? $order->get_date_created()->date_i18n( (string) get_option( 'date_format', 'd.m.Y' ) )
										: '—'
								); ?>
							<?php else : ?>
								<?php self::info_row( __( 'Zamówienie', 'sell-ai-returns' ), '#' . absint( $request->order_id ) . ' ' . esc_html__( '(nie znaleziono)', 'sell-ai-returns' ) ); ?>
							<?php endif; ?>
							<?php
							/**
							 * Render extra info rows in the request detail meta table.
							 *
							 * Pro hooks this to add the Base. return link. Callbacks may
							 * use SellAI_Returns_Request_Detail::info_row() to match the markup.
							 *
							 * @param SellAI_Returns_Request $request
							 */
							do_action( 'sellai_returns_request_detail_meta_rows', $request );
							?>
						</table>
					</div>

					<?php /* ── Status change ── */ ?>
					<?php if ( ! in_array( $request->status, SellAI_Returns_Request::get_terminal_statuses(), true ) ) : ?>
					<div class="sa-card">
						<h2><?php esc_html_e( 'Zmień status', 'sell-ai-returns' ); ?></h2>
						<?php if ( $is_withdrawal ) : ?>
							<p class="description" style="margin:0 0 8px;"><?php esc_html_e( 'Typowy przebieg: „W trakcie” po otrzymaniu towaru, „Zamknięte” po zwrocie płatności. „Odrzucone” tylko gdy oświadczenie złożono po terminie albo dotyczy produktu wyłączonego z odstąpienia.', 'sell-ai-returns' ); ?></p>
						<?php endif; ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action"     value="sellai_returns_update_status">
							<input type="hidden" name="request_id" value="<?php echo absint( $request->id ); ?>">
							<?php wp_nonce_field( 'sellai_returns_update_status_' . $request->id ); ?>

							<table class="form-table" style="margin:0;">
								<tr>
									<th style="width:140px;padding:8px 0;">
										<label for="sr-new-status"><?php esc_html_e( 'Nowy status', 'sell-ai-returns' ); ?></label>
									</th>
									<td style="padding:8px 0;">
										<select id="sr-new-status" name="new_status" style="min-width:200px;">
											<?php
											$label_map = [
												SellAI_Returns_Request::STATUS_PENDING   => __( 'Oczekujące', 'sell-ai-returns' ),
												SellAI_Returns_Request::STATUS_IN_REVIEW => __( 'W trakcie rozpatrywania', 'sell-ai-returns' ),
												SellAI_Returns_Request::STATUS_ACCEPTED  => __( 'Zaakceptowane', 'sell-ai-returns' ),
												SellAI_Returns_Request::STATUS_REJECTED  => __( 'Odrzucone', 'sell-ai-returns' ),
												SellAI_Returns_Request::STATUS_CLOSED    => __( 'Zamknięte', 'sell-ai-returns' ),
											];
											foreach ( $label_map as $val => $label ) :
											?>
												<option value="<?php echo esc_attr( $val ); ?>"<?php selected( $request->status, $val ); ?>>
													<?php echo esc_html( $label ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
								<tr>
									<th style="padding:8px 0;">
										<label for="sr-status-note"><?php esc_html_e( 'Notatka (opcjonalnie)', 'sell-ai-returns' ); ?></label>
									</th>
									<td style="padding:8px 0;">
										<textarea id="sr-status-note" name="status_note" rows="2"
											style="width:100%;max-width:480px;"
											placeholder="<?php esc_attr_e( 'Wewnętrzna notatka o tej zmianie statusu…', 'sell-ai-returns' ); ?>"
										></textarea>
									</td>
								</tr>
							</table>
							<?php submit_button( __( 'Zaktualizuj status', 'sell-ai-returns' ), 'primary', 'submit', false ); ?>
						</form>
					</div>
					<?php endif; ?>

					<?php self::render_refund_panel( $request, $order ); ?>

				<?php do_action( 'sellai_returns_pro_detail_main_bottom', $request ); ?>

				</div><?php /* end .sellai-returns-detail-main */ ?>

				<?php /* ═══ SIDEBAR ═══ */ ?>
				<div class="sellai-returns-detail-sidebar">

				<?php do_action( 'sellai_returns_pro_detail_sidebar_top', $request ); ?>

					<?php /* ── Notes ── */ ?>
					<div class="sa-card">
						<h2><?php esc_html_e( 'Notatki wewnętrzne', 'sell-ai-returns' ); ?></h2>

						<?php if ( empty( $notes ) ) : ?>
							<p style="color:#777;font-style:italic;"><?php esc_html_e( 'Brak notatek.', 'sell-ai-returns' ); ?></p>
						<?php else : ?>
							<div class="sellai-returns-notes">
								<?php foreach ( $notes as $note ) : ?>
									<div class="sellai-returns-note">
										<div class="sellai-returns-note-meta">
											<?php
											$author = get_userdata( (int) $note['author_id'] );
											echo esc_html( $author ? $author->display_name : __( 'System', 'sell-ai-returns' ) ); // "System" remains the same
											echo ' &mdash; ';
											$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $note['created_at'], new DateTimeZone( 'UTC' ) );
											if ( $dt ) {
												echo esc_html( $dt->setTimezone( wp_timezone() )->format( (string) get_option( 'date_format', 'd.m.Y' ) . ' H:i' ) );
											}
											if ( ! empty( $note['is_customer_visible'] ) ) {
												echo ' <span class="sellai-returns-note-badge">' . esc_html__( 'Widoczna dla klienta', 'sell-ai-returns' ) . '</span>';
											}
											?>
										</div>
										<div class="sellai-returns-note-content">
											<?php echo nl2br( esc_html( $note['content'] ) ); ?>
										</div>
										<div class="sellai-returns-note-actions">
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
												<input type="hidden" name="action"     value="sellai_returns_delete_note">
												<input type="hidden" name="note_id"    value="<?php echo absint( $note['id'] ); ?>">
												<input type="hidden" name="request_id" value="<?php echo absint( $request->id ); ?>">
												<?php wp_nonce_field( 'sellai_returns_delete_note_' . $note['id'] ); ?>
												<button type="submit"
													class="button-link sellai-returns-delete-link"
													data-confirm="<?php esc_attr_e( 'Usunąć tę notatkę?', 'sell-ai-returns' ); ?>">
													<?php esc_html_e( 'Usuń notatkę', 'sell-ai-returns' ); ?>
												</button>
											</form>
										</div>
									</div>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
							<input type="hidden" name="action"     value="sellai_returns_add_note">
							<input type="hidden" name="request_id" value="<?php echo absint( $request->id ); ?>">
							<?php wp_nonce_field( 'sellai_returns_add_note_' . $request->id ); ?>

							<textarea name="note_content" rows="3"
								style="width:100%;box-sizing:border-box;margin-bottom:8px;"
								placeholder="<?php esc_attr_e( 'Dodaj notatkę wewnętrzną…', 'sell-ai-returns' ); ?>"
								required
							></textarea>

							<label style="display:block;margin-bottom:8px;">
								<input type="checkbox" name="is_customer_visible" value="1">
								<?php esc_html_e( 'Widoczna dla klienta', 'sell-ai-returns' ); ?>
							</label>

							<?php submit_button( __( 'Dodaj notatkę', 'sell-ai-returns' ), 'secondary', 'submit', false ); ?>
						</form>
					</div>

					<?php /* ── Status history ── */ ?>
					<div class="sa-card">
						<h2><?php esc_html_e( 'Historia statusów', 'sell-ai-returns' ); ?></h2>

						<?php if ( empty( $status_log ) ) : ?>
							<p style="color:#777;font-style:italic;"><?php esc_html_e( 'Brak historii.', 'sell-ai-returns' ); ?></p>
						<?php else : ?>
							<ul class="sellai-returns-timeline">
								<?php foreach ( $status_log as $entry ) : ?>
									<li class="sellai-returns-timeline-item">
										<div class="sellai-returns-timeline-dot"></div>
										<div class="sellai-returns-timeline-content">
											<div class="sellai-returns-timeline-title">
												<?php if ( ! empty( $entry['old_status'] ) ) : ?>
													<?php echo esc_html( self::status_label( $entry['old_status'] ) ); ?>
													&rarr;
												<?php endif; ?>
												<strong><?php echo esc_html( self::status_label( $entry['new_status'] ) ); ?></strong>
											</div>
											<div class="sellai-returns-timeline-meta">
												<?php
												$changer = get_userdata( (int) $entry['changed_by'] );
												echo esc_html( $changer ? $changer->display_name : __( 'System', 'sell-ai-returns' ) ); // "System" remains the same
												echo ' &mdash; ';
												$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $entry['changed_at'], new DateTimeZone( 'UTC' ) );
												if ( $dt ) {
													echo esc_html( $dt->setTimezone( wp_timezone() )->format( (string) get_option( 'date_format', 'd.m.Y' ) . ' H:i' ) );
												}
												?>
											</div>
											<?php if ( ! empty( $entry['note'] ) ) : ?>
												<div class="sellai-returns-timeline-note"><?php echo esc_html( $entry['note'] ); ?></div>
											<?php endif; ?>
										</div>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>

					<?php /* ── Attachments ── */ ?>
					<?php if ( ! empty( $attachments ) ) : ?>
					<div class="sa-card">
						<h2><?php esc_html_e( 'Załączniki', 'sell-ai-returns' ); ?></h2>
						<div class="sellai-returns-attachments-grid">
							<?php foreach ( $attachments as $att ) :
								$is_image = strpos( (string) $att['file_type'], 'image/' ) === 0;
								$att_url  = SellAI_Returns_Attachments::url( (int) $att['id'] );
							?>
								<div class="sellai-returns-attachment-item">
									<a href="<?php echo esc_url( $att_url ); ?>" target="_blank"
										class="sellai-returns-attachment-preview <?php echo $is_image ? 'sellai-returns-attachment-preview--image' : 'sellai-returns-attachment-preview--doc'; ?>">
										<?php if ( $is_image ) : ?>
											<img src="<?php echo esc_url( $att_url ); ?>"
												alt="<?php echo esc_attr( $att['file_name'] ); ?>">
										<?php else : ?>
											<span class="dashicons dashicons-media-document"></span>
										<?php endif; ?>
									</a>
									<div class="sellai-returns-attachment-info">
										<a href="<?php echo esc_url( $att_url ); ?>" target="_blank">
											<?php echo esc_html( $att['file_name'] ); ?>
										</a>
										<small><?php echo esc_html( size_format( (int) $att['file_size'] ) ); ?></small>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
					<?php endif; ?>

				</div><?php /* end .sellai-returns-detail-sidebar */ ?>

			</div><?php /* end .sellai-returns-detail-layout */ ?>

		</div><?php /* end .wrap */ ?>
		<?php
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	public static function info_row( string $label, string $value, bool $raw = false ): void {
		?>
		<tr>
			<th style="padding:6px 16px 6px 0;font-weight:600;white-space:nowrap;width:160px;vertical-align:top;">
				<?php echo esc_html( $label ); ?>
			</th>
			<td style="padding:6px 0;vertical-align:top;">
				<?php echo $raw ? wp_kses_post( $value ) : esc_html( $value ); ?>
			</td>
		</tr>
		<?php
	}

	private static function status_label( string $status ): string {
		$map = [
			SellAI_Returns_Request::STATUS_PENDING   => __( 'Oczekujące', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_IN_REVIEW => __( 'W trakcie rozpatrywania', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_ACCEPTED  => __( 'Zaakceptowane', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_REJECTED  => __( 'Odrzucone', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_CLOSED    => __( 'Zamknięte', 'sell-ai-returns' ),
		];
		return $map[ $status ] ?? $status;
	}

	private static function detail_url( int $id, string $notice = '' ): string {
		$url = admin_url( 'admin.php?page=sellai-returns&action=view&id=' . $id );
		if ( $notice ) {
			$url = add_query_arg( $notice, '1', $url );
		}
		return $url;
	}
}

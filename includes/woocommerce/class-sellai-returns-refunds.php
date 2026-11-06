<?php
/**
 * WooCommerce refunds + restock for accepted return/complaint requests.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Refunds
 *
 * Turns an accepted request into a WooCommerce refund (wc_create_refund) with
 * per-line quantities, amounts and stock restoration.
 *
 * Modes (setting `refund_mode`):
 *   off    – feature disabled (default),
 *   manual – merchant uses the panel in the request detail screen,
 *   auto   – runs when the request reaches the configured status; the manual
 *            panel stays available as a fallback (e.g. complaints without a
 *            chosen resolution, which auto mode skips).
 *
 * Idempotency: refund IDs are stored on the request (`wc_refund_ids`) and every
 * plan is computed from what is still refundable — both what this request has
 * already refunded and what WooCommerce has refunded on the order item from
 * any source — so status flapping or a double click never refunds twice.
 */
class SellAI_Returns_Refunds {

	const MODE_OFF    = 'off';
	const MODE_MANUAL = 'manual';
	const MODE_AUTO   = 'auto';

	const SOURCE_MANUAL = 'manual';
	const SOURCE_AUTO   = 'auto';
	const SOURCE_BASE   = 'base';

	/** Reasons whose returned goods go back to stock by default. */
	const DEFAULT_RESTOCK_REASONS = [ 'mind_change', 'wrong_item', 'not_as_described', 'other' ];

	/** Refund meta linking a WC refund back to the request. */
	const REFUND_META_KEY = '_sellai_returns_request_id';

	const LOCK_TTL = 120;

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function init(): void {
		// Priority 20: after Pro's Base. push (10), so a failed refund never
		// blocks the status sync.
		add_action( 'sellai_returns_request_status_changed', [ __CLASS__, 'on_status_changed' ], 20, 4 );
		add_action( 'admin_post_sellai_returns_create_refund', [ __CLASS__, 'handle_manual_refund' ] );
	}

	// ── Settings ──────────────────────────────────────────────────────────────

	/**
	 * Effective feature settings with defaults applied.
	 *
	 * @return array{mode:string,auto_status:string,restock:bool,amount:bool,restock_reasons:string[],auto_from_base:bool}
	 */
	public static function settings(): array {
		$s = (array) get_option( SellAI_Returns_Settings::OPTION_KEY, [] );

		$mode = (string) ( $s['refund_mode'] ?? self::MODE_OFF );
		if ( ! in_array( $mode, [ self::MODE_OFF, self::MODE_MANUAL, self::MODE_AUTO ], true ) ) {
			$mode = self::MODE_OFF;
		}

		$auto_status = (string) ( $s['refund_auto_status'] ?? SellAI_Returns_Request::STATUS_ACCEPTED );
		if ( ! in_array( $auto_status, self::auto_statuses(), true ) ) {
			$auto_status = SellAI_Returns_Request::STATUS_ACCEPTED;
		}

		$reasons = isset( $s['refund_restock_reasons'] ) && is_array( $s['refund_restock_reasons'] )
			? array_values( array_intersect( $s['refund_restock_reasons'], SellAI_Returns_Form_Validator::VALID_REASONS ) )
			: self::DEFAULT_RESTOCK_REASONS;

		return [
			'mode'            => $mode,
			'auto_status'     => $auto_status,
			'restock'         => ( $s['refund_restock'] ?? '1' ) === '1',
			'amount'          => ( $s['refund_amount'] ?? '1' ) === '1',
			'restock_reasons' => $reasons,
			'auto_from_base'  => ( $s['refund_auto_from_base'] ?? '0' ) === '1',
		];
	}

	/** @return string[] Statuses that may trigger auto mode. */
	public static function auto_statuses(): array {
		return [ SellAI_Returns_Request::STATUS_ACCEPTED, SellAI_Returns_Request::STATUS_CLOSED ];
	}

	/**
	 * Whether refunds go through the payment gateway (refund_payment).
	 * Off in Free — Sell.AI Returns Pro will enable it via this filter.
	 */
	public static function via_gateway( SellAI_Returns_Request $request ): bool {
		/**
		 * Filter whether the WooCommerce refund is also sent to the payment gateway.
		 *
		 * @param bool                   $via_gateway Default false.
		 * @param SellAI_Returns_Request $request
		 */
		return (bool) apply_filters( 'sellai_returns_refund_via_gateway', false, $request );
	}

	// ── Policy ────────────────────────────────────────────────────────────────

	/**
	 * What a request may do given its type and resolution.
	 *
	 * @return array{allowed:bool,amount:bool,restock:bool,qty:bool,message:string}
	 */
	public static function policy( SellAI_Returns_Request $request, string $resolution ): array {
		if ( $request->request_type === SellAI_Returns_Request::TYPE_RETURN ) {
			return [ 'allowed' => true, 'amount' => true, 'restock' => true, 'qty' => true, 'message' => '' ];
		}

		switch ( $resolution ) {
			case SellAI_Returns_Request::RESOLUTION_REFUND:
				return [ 'allowed' => true, 'amount' => true, 'restock' => true, 'qty' => true, 'message' => '' ];

			case SellAI_Returns_Request::RESOLUTION_PRICE_REDUCTION:
				// Money back only — goods stay with the customer.
				return [ 'allowed' => true, 'amount' => true, 'restock' => false, 'qty' => false, 'message' => '' ];

			case SellAI_Returns_Request::RESOLUTION_REPAIR:
			case SellAI_Returns_Request::RESOLUTION_REPLACEMENT:
				return [
					'allowed' => false, 'amount' => false, 'restock' => false, 'qty' => false,
					'message' => __( 'Reklamacja rozpatrzona naprawą lub wymianą — bez zwrotu środków.', 'sell-ai-returns' ),
				];

			default:
				return [
					'allowed' => false, 'amount' => false, 'restock' => false, 'qty' => false,
					'message' => __( 'Reklamacja wymaga wyboru sposobu rozpatrzenia przed zwrotem środków.', 'sell-ai-returns' ),
				];
		}
	}

	// ── Plan ──────────────────────────────────────────────────────────────────

	/**
	 * Build the default refund plan: what is still refundable for this request.
	 *
	 * Lines are keyed by order item ID. Amounts are gross (incl. tax); the tax
	 * share per rate is derived when the refund is created.
	 *
	 * @return array{
	 *   lines: array<int, array<string,mixed>>,
	 *   shipping: array<int, array<string,mixed>>,
	 *   warnings: string[],
	 *   whole_order_withdrawal: bool
	 * }
	 */
	public static function build_plan( SellAI_Returns_Request $request, WC_Order $order ): array {
		$settings  = self::settings();
		$by_req    = self::refunded_by_request( $request );
		$plan      = [ 'lines' => [], 'shipping' => [], 'warnings' => [], 'notes' => [], 'whole_order_withdrawal' => false ];
		$decimals  = wc_get_price_decimals();

		$covered_qty = [];
		$all_withdrawal = true;

		foreach ( $request->get_products() as $prod ) {
			$item_id = (int) ( $prod['item_id'] ?? 0 );
			$item    = $item_id ? $order->get_item( $item_id ) : false;

			if ( ! $item instanceof WC_Order_Item_Product || (int) $item->get_order_id() !== (int) $order->get_id() ) {
				$plan['warnings'][] = sprintf(
					/* translators: %s: product name */
					__( 'Pozycja „%s” nie istnieje już w zamówieniu — pominięto.', 'sell-ai-returns' ),
					(string) ( $prod['name'] ?? '#' . $item_id )
				);
				continue;
			}

			$reason        = (string) ( $prod['reason'] ?? '' );
			$ordered       = max( 0, (int) $item->get_quantity() );
			$selected      = max( 0, (int) ( $prod['qty_selected'] ?? $ordered ) );
			$wc_refunded   = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
			$req_refunded  = (int) ( $by_req['qty'][ $item_id ] ?? 0 );
			$remaining_qty = max( 0, min( $selected - $req_refunded, $ordered - $wc_refunded ) );

			if ( $reason !== 'mind_change' ) {
				$all_withdrawal = false;
			}
			$covered_qty[ $item_id ] = ( $covered_qty[ $item_id ] ?? 0 ) + $selected;

			$line_gross      = (float) $item->get_total() + (float) $item->get_total_tax();
			$refunded_money  = (float) $order->get_total_refunded_for_item( $item_id ) + self::tax_refunded_for_item( $order, $item, 'line_item' );
			$remaining_money = max( 0.0, $line_gross - $refunded_money );
			$unit_gross      = $ordered > 0 ? $line_gross / $ordered : 0.0;
			$amount          = round( min( $unit_gross * $remaining_qty, $remaining_money ), $decimals );

			$plan['lines'][ $item_id ] = [
				'item_id'         => $item_id,
				'name'            => $item->get_name(),
				'reason'          => $reason,
				'qty_selected'    => $selected,
				'qty'             => $remaining_qty,
				'qty_max'         => $remaining_qty,
				'unit_gross'      => round( $unit_gross, 6 ),
				'amount'          => $amount,
				'amount_max'      => round( $remaining_money, $decimals ),
				'restock'         => $settings['restock'] && in_array( $reason, $settings['restock_reasons'], true ),
				'manages_stock'   => ( $item->get_product() && $item->get_product()->managing_stock() ),
			];

			if ( $remaining_qty === 0 && $req_refunded < $selected ) {
				$plan['warnings'][] = sprintf(
					/* translators: %s: product name */
					__( 'Pozycja „%s” została już zwrócona w WooCommerce (poza zgłoszeniem).', 'sell-ai-returns' ),
					$item->get_name()
				);
			}
		}

		// Whole order returned under withdrawal → the cheapest delivery must be refunded too (art. 32 UPK).
		$whole = $all_withdrawal && ! empty( $covered_qty );
		foreach ( $order->get_items() as $oid => $oitem ) {
			if ( (int) ( $covered_qty[ (int) $oid ] ?? 0 ) < (int) $oitem->get_quantity() ) {
				$whole = false;
				break;
			}
		}
		$plan['whole_order_withdrawal'] = $whole;

		foreach ( $order->get_items( 'shipping' ) as $ship_id => $ship ) {
			$gross     = (float) $ship->get_total() + (float) $ship->get_total_tax();
			$refunded  = (float) $order->get_total_refunded_for_item( $ship_id, 'shipping' ) + self::tax_refunded_for_item( $order, $ship, 'shipping' );
			$remaining = round( max( 0.0, $gross - $refunded ), $decimals );
			if ( $remaining <= 0 || ! empty( $by_req['shipping'][ (int) $ship_id ] ) ) {
				continue;
			}
			$plan['shipping'][ (int) $ship_id ] = [
				'item_id'    => (int) $ship_id,
				'name'       => $ship->get_name(),
				'amount'     => $remaining,
				'amount_max' => $remaining,
				'include'    => $whole,
			];
		}

		/**
		 * Filter the default refund plan before it is shown or executed.
		 *
		 * @param array                  $plan
		 * @param SellAI_Returns_Request $request
		 * @param WC_Order               $order
		 */
		return (array) apply_filters( 'sellai_returns_refund_plan', $plan, $request, $order );
	}

	/**
	 * Quantities / shipping already refunded by this request's own refunds.
	 * Refunds deleted in WooCommerce no longer count.
	 *
	 * @return array{qty: array<int,int>, shipping: array<int,bool>, refunds: WC_Order_Refund[]}
	 */
	public static function refunded_by_request( SellAI_Returns_Request $request ): array {
		$out = [ 'qty' => [], 'shipping' => [], 'refunds' => [] ];

		foreach ( $request->get_refund_ids() as $refund_id ) {
			$refund = wc_get_order( $refund_id );
			if ( ! $refund instanceof WC_Order_Refund ) {
				continue;
			}
			$out['refunds'][] = $refund;

			foreach ( $refund->get_items() as $ritem ) {
				$orig = (int) $ritem->get_meta( '_refunded_item_id' );
				if ( $orig ) {
					$out['qty'][ $orig ] = ( $out['qty'][ $orig ] ?? 0 ) + abs( (int) $ritem->get_quantity() );
				}
			}
			foreach ( $refund->get_items( 'shipping' ) as $ritem ) {
				$orig = (int) $ritem->get_meta( '_refunded_item_id' );
				if ( $orig ) {
					$out['shipping'][ $orig ] = true;
				}
			}
		}

		return $out;
	}

	// ── Execution ─────────────────────────────────────────────────────────────

	/**
	 * Create the refund for a request.
	 *
	 * @param array<int, array{qty:int,amount:float,restock:bool}> $lines     item_id => selection.
	 * @param array<int, float>                                    $shipping  shipping item_id => gross amount.
	 * @param string                                               $resolution Resolution (complaints).
	 * @param string                                               $source    manual|auto|base.
	 * @return WC_Order_Refund|WP_Error
	 */
	public static function execute( int $request_id, array $lines, array $shipping, string $resolution, string $source ) {
		if ( ! function_exists( 'wc_create_refund' ) ) {
			return new WP_Error( 'sellai_no_wc', __( 'WooCommerce nie jest aktywny.', 'sell-ai-returns' ) );
		}

		if ( ! self::acquire_lock( $request_id ) ) {
			return new WP_Error( 'sellai_locked', __( 'Zwrot dla tego zgłoszenia jest właśnie przetwarzany. Odśwież stronę za chwilę.', 'sell-ai-returns' ) );
		}

		try {
			// Re-read inside the lock — the plan must reflect refunds made a moment ago.
			$request = SellAI_Returns_Repository::get( $request_id );
			if ( ! $request ) {
				return new WP_Error( 'sellai_no_request', __( 'Nie znaleziono zgłoszenia.', 'sell-ai-returns' ) );
			}

			$order = wc_get_order( $request->order_id );
			if ( ! $order instanceof WC_Order ) {
				return new WP_Error( 'sellai_no_order', __( 'Zamówienie powiązane ze zgłoszeniem nie istnieje.', 'sell-ai-returns' ) );
			}

			$policy = self::policy( $request, $resolution );
			if ( ! $policy['allowed'] ) {
				return new WP_Error( 'sellai_not_allowed', $policy['message'] );
			}

			$settings = self::settings();
			$plan     = self::build_plan( $request, $order );
			$decimals = wc_get_price_decimals();

			$line_items    = [];
			$restock_lines = [];
			$total         = 0.0;
			$summary       = [];

			foreach ( $lines as $item_id => $sel ) {
				$item_id = (int) $item_id;
				if ( ! isset( $plan['lines'][ $item_id ] ) ) {
					continue;
				}
				$p    = $plan['lines'][ $item_id ];
				$item = $order->get_item( $item_id );

				$qty    = $policy['qty'] ? max( 0, min( (int) ( $sel['qty'] ?? 0 ), (int) $p['qty_max'] ) ) : 0;
				$amount = $policy['amount'] && $settings['amount']
					? round( max( 0.0, min( (float) ( $sel['amount'] ?? 0 ), (float) $p['amount_max'] ) ), $decimals )
					: 0.0;
				$restock = $policy['restock'] && $settings['restock'] && ! empty( $sel['restock'] ) && $qty > 0;

				if ( $qty === 0 && $amount <= 0 ) {
					continue;
				}

				[ $net, $taxes ] = self::split_gross( $item, $amount );

				$line_items[ $item_id ] = [
					'qty'          => $qty,
					'refund_total' => $net,
					'refund_tax'   => $taxes,
				];
				$total += $amount;

				if ( $restock ) {
					$restock_lines[ $item_id ] = [ 'qty' => $qty ];
				}

				$summary[] = [
					'item_id'    => $item_id,
					'product_id' => (int) $item->get_product_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'name'       => $item->get_name(),
					'qty'        => $qty,
					'amount'     => $amount,
					'restocked'  => $restock,
				];
			}

			foreach ( $shipping as $ship_id => $ship_amount ) {
				$ship_id = (int) $ship_id;
				if ( ! isset( $plan['shipping'][ $ship_id ] ) || ! $policy['amount'] || ! $settings['amount'] ) {
					continue;
				}
				$amount = round( max( 0.0, min( (float) $ship_amount, (float) $plan['shipping'][ $ship_id ]['amount_max'] ) ), $decimals );
				if ( $amount <= 0 ) {
					continue;
				}
				[ $net, $taxes ] = self::split_gross( $order->get_item( $ship_id ), $amount );
				$line_items[ $ship_id ] = [ 'qty' => 0, 'refund_total' => $net, 'refund_tax' => $taxes ];
				$total += $amount;
			}

			if ( empty( $line_items ) ) {
				return new WP_Error( 'sellai_nothing', __( 'Brak pozycji do zwrotu — wszystko zostało już zwrócone lub wybrano zerowe ilości i kwoty.', 'sell-ai-returns' ) );
			}

			$total     = round( $total, $decimals );
			$remaining = (float) $order->get_remaining_refund_amount();
			if ( $total > $remaining + 0.001 ) {
				return new WP_Error(
					'sellai_too_much',
					sprintf(
						/* translators: 1: requested amount, 2: remaining amount */
						__( 'Kwota zwrotu (%1$s) przekracza kwotę możliwą do zwrotu w zamówieniu (%2$s).', 'sell-ai-returns' ),
						wp_strip_all_tags( wc_price( $total, [ 'currency' => $order->get_currency() ] ) ),
						wp_strip_all_tags( wc_price( $remaining, [ 'currency' => $order->get_currency() ] ) )
					)
				);
			}

			$all_restock = ! empty( $restock_lines )
				&& count( $restock_lines ) === count( array_filter( $line_items, static fn( $l ) => $l['qty'] > 0 ) );

			$refund = wc_create_refund( [
				'amount'         => $total,
				'reason'         => sprintf(
					/* translators: %s: request number */
					__( 'Zwrot do zgłoszenia %s', 'sell-ai-returns' ),
					$request->get_formatted_number()
				),
				'order_id'       => $order->get_id(),
				'line_items'     => $line_items,
				'refund_payment' => self::via_gateway( $request ),
				'restock_items'  => $all_restock,
			] );

			if ( is_wp_error( $refund ) ) {
				SellAI_Returns_Repository::insert_note( $request->id, [
					'content'   => sprintf(
						/* translators: %s: error message */
						__( 'Nie udało się utworzyć zwrotu w WooCommerce: %s', 'sell-ai-returns' ),
						$refund->get_error_message()
					),
					'author_id' => self::author_id( $source ),
				] );
				return $refund;
			}

			// Partial restock: only the selected lines go back to stock.
			if ( ! $all_restock && ! empty( $restock_lines ) && function_exists( 'wc_restock_refunded_items' ) ) {
				wc_restock_refunded_items( $order, $restock_lines );
			}

			$refund->update_meta_data( self::REFUND_META_KEY, $request->id );
			$refund->save();

			$ids   = $request->get_refund_ids();
			$ids[] = (int) $refund->get_id();
			$data  = [
				'wc_refund_ids' => implode( ',', array_unique( $ids ) ),
				'refunded_at'   => current_time( 'mysql', true ),
			];
			if ( $request->request_type === SellAI_Returns_Request::TYPE_COMPLAINT && $resolution !== '' ) {
				$data['requested_resolution'] = $resolution;
			}
			SellAI_Returns_Repository::update( $request->id, $data );

			$restocked_n = array_sum( array_map( static fn( $l ) => (int) $l['qty'], $restock_lines ) );
			$amount_str  = wp_strip_all_tags( wc_price( $total, [ 'currency' => $order->get_currency() ] ) );

			$order->add_order_note( sprintf(
				/* translators: 1: request number, 2: amount, 3: restocked units */
				__( 'Sell.AI Returns: zwrot do zgłoszenia %1$s — kwota %2$s, przywrócono na stan: %3$d szt.', 'sell-ai-returns' ),
				$request->get_formatted_number(),
				$amount_str,
				$restocked_n
			) );

			SellAI_Returns_Repository::insert_note( $request->id, [
				'content'   => sprintf(
					/* translators: 1: refund ID, 2: amount, 3: restocked units, 4: source label */
					__( 'Utworzono zwrot WooCommerce #%1$d — kwota %2$s, przywrócono na stan: %3$d szt. (%4$s)', 'sell-ai-returns' ),
					(int) $refund->get_id(),
					$amount_str,
					$restocked_n,
					self::source_label( $source )
				),
				'author_id' => self::author_id( $source ),
			] );

			$updated = SellAI_Returns_Repository::get( $request->id ) ?? $request;

			/**
			 * Fires after a WooCommerce refund was created for a request.
			 *
			 * @param int                    $request_id
			 * @param int                    $refund_id  WC_Order_Refund ID.
			 * @param SellAI_Returns_Request $request    Request (after update).
			 * @param array                  $context {
			 *     @type int    $order_id
			 *     @type float  $amount
			 *     @type array  $items      [ item_id, product_id, variation_id, name, qty, amount, restocked ]
			 *     @type bool   $restocked  Whether any line was restocked.
			 *     @type string $source     manual|auto|base
			 *     @type string $resolution
			 * }
			 */
			do_action( 'sellai_returns_refund_created', $request->id, (int) $refund->get_id(), $updated, [
				'order_id'   => $order->get_id(),
				'amount'     => $total,
				'items'      => $summary,
				'restocked'  => ! empty( $restock_lines ),
				'source'     => $source,
				'resolution' => $resolution,
			] );

			return $refund;
		} finally {
			self::release_lock( $request_id );
		}
	}

	// ── Auto mode ─────────────────────────────────────────────────────────────

	/**
	 * @param mixed $request Request after update (may be null from older callers).
	 */
	public static function on_status_changed( int $request_id, string $old_status, string $new_status, $request = null ): void {
		$settings = self::settings();
		if ( $settings['mode'] !== self::MODE_AUTO || $new_status !== $settings['auto_status'] ) {
			return;
		}

		$from_base = self::is_base_sync();
		if ( $from_base && ! $settings['auto_from_base'] ) {
			return;
		}

		$request = SellAI_Returns_Repository::get( $request_id );
		if ( ! $request || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$source = $from_base ? self::SOURCE_BASE : self::SOURCE_AUTO;

		// Never auto-refund twice (status flapping) — further refunds are manual.
		if ( ! empty( self::refunded_by_request( $request )['refunds'] ) ) {
			return;
		}

		$policy = self::policy( $request, $request->requested_resolution );
		if ( ! $policy['allowed'] ) {
			SellAI_Returns_Repository::insert_note( $request_id, [
				'content'   => sprintf(
					/* translators: %s: reason */
					__( 'Automatyczny zwrot pominięty: %s', 'sell-ai-returns' ),
					$policy['message']
				),
				'author_id' => 0,
			] );
			return;
		}

		$order = wc_get_order( $request->order_id );
		if ( ! $order instanceof WC_Order ) {
			SellAI_Returns_Repository::insert_note( $request_id, [
				'content'   => __( 'Automatyczny zwrot pominięty: zamówienie nie istnieje.', 'sell-ai-returns' ),
				'author_id' => 0,
			] );
			return;
		}

		$plan     = self::build_plan( $request, $order );
		$lines    = [];
		$shipping = [];
		foreach ( $plan['lines'] as $item_id => $p ) {
			$lines[ $item_id ] = [ 'qty' => $p['qty'], 'amount' => $p['amount'], 'restock' => $p['restock'] ];
		}
		foreach ( $plan['shipping'] as $ship_id => $s ) {
			if ( $s['include'] ) {
				$shipping[ $ship_id ] = $s['amount'];
			}
		}

		$result = self::execute( $request_id, $lines, $shipping, $request->requested_resolution, $source );

		// wc_create_refund failures are already noted inside execute().
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'sellai_nothing', 'sellai_too_much', 'sellai_no_order', 'sellai_not_allowed' ], true ) ) {
			SellAI_Returns_Repository::insert_note( $request_id, [
				'content'   => sprintf(
					/* translators: %s: reason */
					__( 'Automatyczny zwrot pominięty: %s', 'sell-ai-returns' ),
					$result->get_error_message()
				),
				'author_id' => 0,
			] );
		}
	}

	/** Whether the current status change comes from the Pro Base. sync. */
	private static function is_base_sync(): bool {
		$syncing = class_exists( 'SellAI_Returns_BaseLinker' )
			&& method_exists( 'SellAI_Returns_BaseLinker', 'is_syncing' )
			&& SellAI_Returns_BaseLinker::is_syncing();

		/**
		 * Filter whether the current status change originates from an external sync (Base.).
		 *
		 * @param bool $syncing
		 */
		return (bool) apply_filters( 'sellai_returns_status_change_is_external_sync', $syncing );
	}

	// ── Manual mode (admin_post) ──────────────────────────────────────────────

	public static function handle_manual_refund(): void {
		$id = absint( $_POST['request_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.

		check_admin_referer( 'sellai_returns_create_refund_' . $id );

		if ( ! current_user_can( 'manage_woocommerce' ) || $id <= 0 ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'sell-ai-returns' ) );
		}

		if ( self::settings()['mode'] === self::MODE_OFF ) {
			self::redirect( $id, 'refund_error', __( 'Zwroty środków są wyłączone w ustawieniach.', 'sell-ai-returns' ) );
		}

		$request = SellAI_Returns_Repository::get( $id );
		if ( ! $request || $request->status === SellAI_Returns_Request::STATUS_REJECTED ) {
			self::redirect( $id, 'refund_error', __( 'Nie można zwrócić środków dla tego zgłoszenia.', 'sell-ai-returns' ) );
		}

		$resolution = sanitize_key( wp_unslash( $_POST['resolution'] ?? '' ) );
		if ( ! in_array( $resolution, SellAI_Returns_Request::get_all_resolutions(), true ) ) {
			$resolution = '';
		}

		$lines = [];
		$raw   = isset( $_POST['refund_items'] ) && is_array( $_POST['refund_items'] ) ? wp_unslash( $_POST['refund_items'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field cast below.
		foreach ( $raw as $item_id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$lines[ absint( $item_id ) ] = [
				'qty'     => absint( $row['qty'] ?? 0 ),
				'amount'  => (float) wc_format_decimal( sanitize_text_field( (string) ( $row['amount'] ?? '0' ) ) ),
				'restock' => ! empty( $row['restock'] ),
			];
		}

		$shipping = [];
		$raw_ship = isset( $_POST['refund_shipping'] ) && is_array( $_POST['refund_shipping'] ) ? wp_unslash( $_POST['refund_shipping'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field cast below.
		foreach ( $raw_ship as $ship_id => $row ) {
			if ( is_array( $row ) && ! empty( $row['include'] ) ) {
				$shipping[ absint( $ship_id ) ] = (float) wc_format_decimal( sanitize_text_field( (string) ( $row['amount'] ?? '0' ) ) );
			}
		}

		$result = self::execute( $id, $lines, $shipping, $resolution, self::SOURCE_MANUAL );

		if ( is_wp_error( $result ) ) {
			self::redirect( $id, 'refund_error', $result->get_error_message() );
		}

		self::redirect( $id, 'refund_ok', '' );
	}

	/**
	 * @return never
	 */
	private static function redirect( int $id, string $flag, string $message ): void {
		if ( $message !== '' ) {
			set_transient( 'sellai_returns_refund_msg_' . get_current_user_id(), $message, 120 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=sellai-returns&action=view&id=' . $id . '&' . $flag . '=1' ) );
		exit;
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Split a gross amount into net + per-rate tax, proportionally to the item.
	 *
	 * @return array{0: string, 1: array<int|string, string>}
	 */
	private static function split_gross( $item, float $gross ): array {
		$decimals = wc_get_price_decimals();
		if ( ! $item instanceof WC_Order_Item || $gross <= 0 ) {
			return [ wc_format_decimal( 0, $decimals ), [] ];
		}

		$net_total = (float) $item->get_total();
		$taxes     = (array) ( $item->get_taxes()['total'] ?? [] );
		$tax_total = array_sum( array_map( 'floatval', $taxes ) );
		$line      = $net_total + $tax_total;

		if ( $line <= 0 ) {
			return [ wc_format_decimal( $gross, $decimals ), [] ];
		}

		$ratio     = $gross / $line;
		$tax_parts = [];
		$tax_sum   = 0.0;
		foreach ( $taxes as $rate_id => $tax ) {
			$part                  = round( (float) $tax * $ratio, $decimals );
			$tax_parts[ $rate_id ] = wc_format_decimal( $part, $decimals );
			$tax_sum              += $part;
		}

		// Net absorbs rounding so net + tax equals the gross amount exactly.
		return [ wc_format_decimal( round( $gross - $tax_sum, $decimals ), $decimals ), $tax_parts ];
	}

	private static function tax_refunded_for_item( WC_Order $order, WC_Order_Item $item, string $type ): float {
		$sum = 0.0;
		foreach ( array_keys( (array) ( $item->get_taxes()['total'] ?? [] ) ) as $rate_id ) {
			$sum += (float) $order->get_tax_refunded_for_item( $item->get_id(), (int) $rate_id, $type );
		}
		return $sum;
	}

	private static function author_id( string $source ): int {
		return $source === self::SOURCE_MANUAL ? get_current_user_id() : 0;
	}

	public static function source_label( string $source ): string {
		return match ( $source ) {
			self::SOURCE_AUTO => __( 'automatycznie po zmianie statusu', 'sell-ai-returns' ),
			self::SOURCE_BASE => __( 'automatycznie po synchronizacji z Base.', 'sell-ai-returns' ),
			default           => __( 'ręcznie', 'sell-ai-returns' ),
		};
	}

	private static function acquire_lock( int $request_id ): bool {
		$key = 'sellai_returns_refund_lock_' . $request_id;
		if ( add_option( $key, (string) time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( $key, 0 );
		if ( $since > 0 && time() - $since > self::LOCK_TTL ) {
			delete_option( $key );
			return (bool) add_option( $key, (string) time(), '', false );
		}
		return false;
	}

	private static function release_lock( int $request_id ): void {
		delete_option( 'sellai_returns_refund_lock_' . $request_id );
	}
}

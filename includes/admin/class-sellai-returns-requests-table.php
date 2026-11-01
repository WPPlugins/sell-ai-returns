<?php
/**
 * Admin list table for return/complaint requests.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Class SellAI_Returns_Requests_Table
 *
 * Displays a paginated, filterable list of return/complaint requests.
 */
class SellAI_Returns_Requests_Table extends WP_List_Table {

	/** Whether the current view is the trash (bin). */
	private bool $is_trash = false;

	public function __construct() {
		parent::__construct( [
			'singular' => 'request',
			'plural'   => 'requests',
			'ajax'     => false,
		] );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->is_trash = ( sanitize_key( wp_unslash( $_REQUEST['view'] ?? '' ) ) === 'trash' );
	}

	/**
	 * "Wszystkie | Kosz" view links above the table.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$base      = admin_url( 'admin.php?page=sellai-returns' );
		$all_count = SellAI_Returns_Repository::count( [] );
		$bin_count = SellAI_Returns_Repository::count( [ 'trashed' => true ] );

		return [
			'all'   => sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $base ),
				$this->is_trash ? '' : ' class="current"',
				esc_html__( 'Wszystkie', 'sell-ai-returns' ),
				$all_count
			),
			'trash' => sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'view', 'trash', $base ) ),
				$this->is_trash ? ' class="current"' : '',
				esc_html__( 'Kosz', 'sell-ai-returns' ),
				$bin_count
			),
		];
	}

	// ── Column definitions ────────────────────────────────────────────────────

	public function get_columns(): array {
		return [
			'cb'            => '<input type="checkbox">',
			'id'            => __( '#', 'sell-ai-returns' ),
			'customer_name' => __( 'Klient', 'sell-ai-returns' ),
			'order_id'      => __( 'Zamówienie', 'sell-ai-returns' ),
			'request_type'  => __( 'Typ zgłoszenia', 'sell-ai-returns' ),
			'status'        => __( 'Status', 'sell-ai-returns' ),
			'deadline_at'   => __( 'Termin', 'sell-ai-returns' ),
			'created_at'    => __( 'Data', 'sell-ai-returns' ),
		];
	}

	public function get_sortable_columns(): array {
		return [
			'id'            => [ 'id', false ],
			'order_id'      => [ 'order_id', false ],
			'customer_name' => [ 'customer_name', false ],
			'status'        => [ 'status', false ],
			'deadline_at'   => [ 'deadline_at', false ],
			'created_at'    => [ 'created_at', true ],
		];
	}

	public function get_bulk_actions(): array {
		if ( $this->is_trash ) {
			return [
				'restore' => __( 'Przywróć', 'sell-ai-returns' ),
				'delete'  => __( 'Usuń trwale', 'sell-ai-returns' ),
			];
		}
		return [ 'trash' => __( 'Przenieś do kosza', 'sell-ai-returns' ) ];
	}

	// ── Data ──────────────────────────────────────────────────────────────────

	public function prepare_items(): void {
		$per_page = 20;

		// phpcs:disable WordPress.Security.NonceVerification
		$type = sanitize_key( wp_unslash( $_REQUEST['request_type'] ?? '' ) );
		$args = [
			'status'       => sanitize_key( wp_unslash( $_REQUEST['status'] ?? '' ) ),
			// "withdrawal" filters by legal basis; the other options by request type.
			'request_type' => $type === SellAI_Returns_Request::BASIS_WITHDRAWAL ? '' : $type,
			'legal_basis'  => $type === SellAI_Returns_Request::BASIS_WITHDRAWAL ? $type : '',
			'search'       => sanitize_text_field( wp_unslash( $_REQUEST['s'] ?? '' ) ),
			'orderby'      => sanitize_key( wp_unslash( $_REQUEST['orderby'] ?? 'created_at' ) ),
			'order'        => strtoupper( sanitize_key( wp_unslash( $_REQUEST['order'] ?? 'DESC' ) ) ),
			'trashed'      => $this->is_trash,
			'per_page'     => $per_page,
			'page'         => $this->get_pagenum(),
		];
		// phpcs:enable

		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];

		$this->items = SellAI_Returns_Repository::get_list( $args );

		$this->set_pagination_args( [
			'total_items' => SellAI_Returns_Repository::count( $args ),
			'per_page'    => $per_page,
		] );
	}

	// ── Column renderers ──────────────────────────────────────────────────────

	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="request[]" value="' . absint( $item->id ) . '">';
	}

	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item->$column_name ?? '' ) );
	}

	protected function column_id( SellAI_Returns_Request $item ): string {
		$view_url = $this->detail_url( $item->id );

		if ( $this->is_trash ) {
			$actions = [
				'restore' => '<a href="' . esc_url( $this->restore_url( $item->id ) ) . '">' . __( 'Przywróć', 'sell-ai-returns' ) . '</a>',
				'delete'  => '<a href="' . esc_url( $this->delete_url( $item->id ) ) . '" '
					. 'class="sellai-returns-delete-link" '
					. 'data-confirm="' . esc_attr( __( 'Trwale usunąć to zgłoszenie? Tej operacji nie można cofnąć.', 'sell-ai-returns' ) ) . '">'
					. __( 'Usuń trwale', 'sell-ai-returns' )
					. '</a>',
			];
		} else {
			$actions = [
				'view'  => '<a href="' . esc_url( $view_url ) . '">' . __( 'Podgląd', 'sell-ai-returns' ) . '</a>',
				'trash' => '<a href="' . esc_url( $this->trash_url( $item->id ) ) . '">' . __( 'Przenieś do kosza', 'sell-ai-returns' ) . '</a>',
			];
		}

		return '<a href="' . esc_url( $view_url ) . '"><strong style="font-family:monospace;font-size:12px;">'
				. esc_html( $item->get_formatted_number() ) . '</strong></a>'
			. $this->row_actions( $actions );
	}

	protected function column_order_id( SellAI_Returns_Request $item ): string {
		$order = wc_get_order( $item->order_id );
		if ( $order ) {
			return '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . absint( $item->order_id ) . '</a>';
		}
		return '#' . absint( $item->order_id );
	}

	protected function column_customer_name( SellAI_Returns_Request $item ): string {
		$name = esc_html( $item->customer_name ?: __( '(nieznany)', 'sell-ai-returns' ) );
		if ( $item->customer_email ) {
			$name .= '<br><small><a href="mailto:' . esc_attr( $item->customer_email ) . '">'
				. esc_html( $item->customer_email ) . '</a></small>';
		}
		return $name;
	}

	protected function column_request_type( SellAI_Returns_Request $item ): string {
		$colors = [
			SellAI_Returns_Request::BASIS_WITHDRAWAL       => '#2563eb',
			SellAI_Returns_Request::BASIS_WARRANTY         => '#d97706',
			SellAI_Returns_Request::BASIS_TRANSPORT_DAMAGE => '#7c3aed',
			SellAI_Returns_Request::BASIS_OTHER            => '#6b7280',
			SellAI_Returns_Request::BASIS_GUARANTEE        => '#059669',
			SellAI_Returns_Request::BASIS_MIXED            => '#0891b2',
		];

		$basis = $item->legal_basis ?: $item->request_type;
		$color = $colors[ $item->legal_basis ] ?? '#6b7280';

		return sprintf(
			'<span style="display:inline-block;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;background:%s;color:#fff;font-size:11px;font-weight:600;padding:2px 8px;border-radius:3px;vertical-align:middle;" title="%s">%s</span>',
			esc_attr( $color ),
			esc_attr( $item->get_type_label() ),
			esc_html( $item->get_type_label() )
		);
	}

	protected function column_status( SellAI_Returns_Request $item ): string {
		$colors = [
			SellAI_Returns_Request::STATUS_PENDING   => '#f39c12',
			SellAI_Returns_Request::STATUS_IN_REVIEW => '#3498db',
			SellAI_Returns_Request::STATUS_ACCEPTED  => '#27ae60',
			SellAI_Returns_Request::STATUS_REJECTED  => '#e74c3c',
			SellAI_Returns_Request::STATUS_CLOSED    => '#95a5a6',
		];
		$color = $colors[ $item->status ] ?? '#95a5a6';

		return sprintf(
			'<span style="display:inline-block;max-width:100%%;box-sizing:border-box;background:%s;color:#fff;font-size:11px;font-weight:600;padding:2px 8px;border-radius:3px;vertical-align:middle;" title="%s">%s</span>',
			esc_attr( $color ),
			esc_attr( $item->get_status_label() ),
			esc_html( $item->get_status_label() )
		);
	}

	protected function column_deadline_at( SellAI_Returns_Request $item ): string {
		if ( ! $item->deadline_at ) {
			return '—';
		}

		$date = esc_html(
			$item->deadline_at->setTimezone( wp_timezone() )->format( (string) get_option( 'date_format', 'd.m.Y' ) )
		);

		if ( $item->is_overdue() ) {
			$date = '<span style="color:#c0392b;font-weight:600;">' . $date . ' &#9888;</span>';
		}

		if ( $item->legal_basis === SellAI_Returns_Request::BASIS_WITHDRAWAL ) {
			$date .= '<br><small style="color:#666;">' . esc_html__( 'zwrot płatności', 'sell-ai-returns' ) . '</small>';
		}

		return $date;
	}

	protected function column_created_at( SellAI_Returns_Request $item ): string {
		return esc_html(
			$item->created_at->setTimezone( wp_timezone() )
				->format( (string) get_option( 'date_format', 'd.m.Y' ) . ' H:i' )
		);
	}

	// ── Filter UI ─────────────────────────────────────────────────────────────

	protected function extra_tablenav( $which ): void {
		if ( $which !== 'top' ) {
			return;
		}

		// Preserve the trash view when filtering/searching.
		if ( $this->is_trash ) {
			echo '<input type="hidden" name="view" value="trash">';
		}

		// phpcs:disable WordPress.Security.NonceVerification
		$current_status = sanitize_key( wp_unslash( $_REQUEST['status'] ?? '' ) );
		$current_type   = sanitize_key( wp_unslash( $_REQUEST['request_type'] ?? '' ) );
		// phpcs:enable

		$status_labels = [
			''                                         => __( 'Wszystkie statusy', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_PENDING     => __( 'Oczekujące', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_IN_REVIEW   => __( 'W trakcie rozpatrywania', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_ACCEPTED    => __( 'Zaakceptowane', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_REJECTED    => __( 'Odrzucone', 'sell-ai-returns' ),
			SellAI_Returns_Request::STATUS_CLOSED      => __( 'Zamknięte', 'sell-ai-returns' ),
		];

		$type_labels = [
			''                                     => __( 'Wszystkie typy', 'sell-ai-returns' ),
			SellAI_Returns_Request::BASIS_WITHDRAWAL => __( 'Odstąpienia od umowy', 'sell-ai-returns' ),
			SellAI_Returns_Request::TYPE_RETURN    => __( 'Zwroty', 'sell-ai-returns' ),
			SellAI_Returns_Request::TYPE_COMPLAINT => __( 'Reklamacje', 'sell-ai-returns' ),
		];

		echo '<div class="alignleft actions">';

		echo '<select name="status">';
		foreach ( $status_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_status, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select> ';

		echo '<select name="request_type">';
		foreach ( $type_labels as $val => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $val ),
				selected( $current_type, $val, false ),
				esc_html( $label )
			);
		}
		echo '</select> ';

		submit_button( __( 'Filtruj', 'sell-ai-returns' ), 'button', 'filter_action', false );

		echo '</div>';
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	private function detail_url( int $id ): string {
		return admin_url( 'admin.php?page=sellai-returns&action=view&id=' . $id );
	}

	private function trash_url( int $id ): string {
		return wp_nonce_url(
			admin_url( 'admin.php?page=sellai-returns&action=trash&id=' . $id ),
			'sellai_returns_trash_' . $id
		);
	}

	private function restore_url( int $id ): string {
		return wp_nonce_url(
			admin_url( 'admin.php?page=sellai-returns&view=trash&action=restore&id=' . $id ),
			'sellai_returns_restore_' . $id
		);
	}

	private function delete_url( int $id ): string {
		return wp_nonce_url(
			admin_url( 'admin.php?page=sellai-returns&view=trash&action=delete&id=' . $id ),
			'sellai_returns_delete_' . $id
		);
	}
}

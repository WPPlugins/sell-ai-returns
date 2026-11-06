<?php
/**
 * Return/complaint request model.
 *
 * @package SellAiReturns
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SellAI_Returns_Request
 *
 * Plain data object mapping to wp_sellai_returns_requests.
 * Instantiate via from_row() (from DB) or new self() + property assignment (new request).
 */
class SellAI_Returns_Request {

	// ── Request types ────────────────────────────────────────────────────────
	const TYPE_RETURN    = 'return';
	const TYPE_COMPLAINT = 'complaint';

	// ── Legal basis / claim types ────────────────────────────────────────────
	/** Prawo do odstąpienia od umowy zawartej na odległość — 14 dni */
	const BASIS_WITHDRAWAL      = 'withdrawal';
	/** Rękojmia za wady — merchant must respond within 14 days */
	const BASIS_WARRANTY        = 'warranty';
	/** Gwarancja producenta/sprzedawcy */
	const BASIS_GUARANTEE       = 'guarantee';
	/** Uszkodzenie w transporcie */
	const BASIS_TRANSPORT_DAMAGE = 'transport_damage';
	/** Inne — pomyłka w wysyłce, brak produktu, inny problem */
	const BASIS_OTHER           = 'other';
	/** Zwrot mieszany — produkty zgłoszone z różnych podstaw prawnych */
	const BASIS_MIXED           = 'mixed';

	// ── Statuses ─────────────────────────────────────────────────────────────
	const STATUS_PENDING   = 'pending';
	const STATUS_IN_REVIEW = 'in_review';
	const STATUS_ACCEPTED  = 'accepted';
	const STATUS_REJECTED  = 'rejected';
	const STATUS_CLOSED    = 'closed';

	// ── Requested resolutions ────────────────────────────────────────────────
	const RESOLUTION_REFUND          = 'refund';
	const RESOLUTION_REPLACEMENT     = 'replacement';
	const RESOLUTION_REPAIR          = 'repair';
	const RESOLUTION_PRICE_REDUCTION = 'price_reduction';

	// ── Properties ───────────────────────────────────────────────────────────

	public int     $id                    = 0;
	public int     $order_id              = 0;
	public int     $customer_id           = 0;
	public string  $request_type          = self::TYPE_RETURN;
	public string  $legal_basis           = '';
	public string  $status                = self::STATUS_PENDING;
	public string  $customer_name         = '';
	public string  $customer_email        = '';
	public string  $subject               = '';
	public string  $description           = '';
	public string  $products_json         = '';
	public string  $requested_resolution  = '';
	/** Comma-separated WooCommerce refund IDs created for this request. */
	public string  $wc_refund_ids         = '';
	public ?DateTimeImmutable $refunded_at = null;

	public ?DateTimeImmutable $deadline_at = null;
	public ?DateTimeImmutable $resolved_at = null;
	public DateTimeImmutable  $created_at;
	public DateTimeImmutable  $updated_at;

	public function __construct() {
		$utc              = new DateTimeZone( 'UTC' );
		$now              = new DateTimeImmutable( 'now', $utc );
		$this->created_at = $now;
		$this->updated_at = $now;
	}

	// ── Factory ──────────────────────────────────────────────────────────────

	/**
	 * Build a Request from a raw database row (ARRAY_A from wpdb).
	 */
	public static function from_row( array $row ): self {
		$obj                        = new self();
		$obj->id                    = (int) $row['id'];
		$obj->order_id              = (int) $row['order_id'];
		$obj->customer_id           = (int) $row['customer_id'];
		$obj->request_type          = (string) $row['request_type'];
		$obj->legal_basis           = (string) $row['legal_basis'];
		$obj->status                = (string) $row['status'];
		$obj->customer_name         = (string) $row['customer_name'];
		$obj->customer_email        = (string) $row['customer_email'];
		$obj->subject               = (string) $row['subject'];
		$obj->description           = (string) $row['description'];
		$obj->products_json         = (string) ( $row['products_json'] ?? '' );
		$obj->requested_resolution  = (string) $row['requested_resolution'];
		$obj->wc_refund_ids         = (string) ( $row['wc_refund_ids'] ?? '' );
		$obj->refunded_at           = self::parse_datetime( $row['refunded_at'] ?? null );
		$obj->deadline_at           = self::parse_datetime( $row['deadline_at'] ?? null );
		$obj->resolved_at           = self::parse_datetime( $row['resolved_at'] ?? null );
		$obj->created_at            = self::parse_datetime( $row['created_at'] ?? null )
			?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$obj->updated_at            = self::parse_datetime( $row['updated_at'] ?? null )
			?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		return $obj;
	}

	// ── Serialization ────────────────────────────────────────────────────────

	/**
	 * Return all fields as a flat array suitable for wpdb INSERT/UPDATE.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'id'                   => $this->id,
			'order_id'             => $this->order_id,
			'customer_id'          => $this->customer_id,
			'request_type'         => $this->request_type,
			'legal_basis'          => $this->legal_basis,
			'status'               => $this->status,
			'customer_name'        => $this->customer_name,
			'customer_email'       => $this->customer_email,
			'subject'              => $this->subject,
			'description'          => $this->description,
			'products_json'        => $this->products_json,
			'requested_resolution' => $this->requested_resolution,
			'wc_refund_ids'        => $this->wc_refund_ids,
			'refunded_at'          => $this->refunded_at?->format( 'Y-m-d H:i:s' ),
			'deadline_at'          => $this->deadline_at?->format( 'Y-m-d H:i:s' ),
			'resolved_at'          => $this->resolved_at?->format( 'Y-m-d H:i:s' ),
			'created_at'           => $this->created_at->format( 'Y-m-d H:i:s' ),
			'updated_at'           => $this->updated_at->format( 'Y-m-d H:i:s' ),
		];
	}

	// ── Label helpers ────────────────────────────────────────────────────────

	/**
	 * Returns a human-readable label for this request.
	 * Prefers legal_basis (covers all 5 types) over request_type.
	 */
	public function get_type_label(): string {
		if ( ! empty( $this->legal_basis ) ) {
			return $this->get_basis_label();
		}

		return match ( $this->request_type ) {
			self::TYPE_RETURN    => __( 'Zwrot', 'sell-ai-returns' ),
			self::TYPE_COMPLAINT => __( 'Reklamacja', 'sell-ai-returns' ),
			default              => $this->request_type,
		};
	}

	public function get_basis_label(): string {
		return match ( $this->legal_basis ) {
			self::BASIS_WITHDRAWAL       => __( 'Odstąpienie od umowy (14 dni)', 'sell-ai-returns' ),
			self::BASIS_WARRANTY         => __( 'Reklamacja jakościowa (rękojmia)', 'sell-ai-returns' ),
			self::BASIS_GUARANTEE        => __( 'Gwarancja', 'sell-ai-returns' ),
			self::BASIS_TRANSPORT_DAMAGE => __( 'Uszkodzenie w transporcie', 'sell-ai-returns' ),
			self::BASIS_OTHER            => __( 'Inne', 'sell-ai-returns' ),
			self::BASIS_MIXED            => __( 'Różne podstawy prawne', 'sell-ai-returns' ),
			default                      => $this->legal_basis,
		};
	}

	public function get_status_label(): string {
		return match ( $this->status ) {
			self::STATUS_PENDING   => __( 'Oczekujące', 'sell-ai-returns' ),
			self::STATUS_IN_REVIEW => __( 'W trakcie rozpatrywania', 'sell-ai-returns' ),
			self::STATUS_ACCEPTED  => __( 'Zaakceptowane', 'sell-ai-returns' ),
			self::STATUS_REJECTED  => __( 'Odrzucone', 'sell-ai-returns' ),
			self::STATUS_CLOSED    => __( 'Zamknięte', 'sell-ai-returns' ),
			default                => $this->status,
		};
	}

	public function get_resolution_label(): string {
		return match ( $this->requested_resolution ) {
			self::RESOLUTION_REFUND          => __( 'Zwrot pieniędzy', 'sell-ai-returns' ),
			self::RESOLUTION_REPLACEMENT     => __( 'Wymiana towaru', 'sell-ai-returns' ),
			self::RESOLUTION_REPAIR          => __( 'Naprawa', 'sell-ai-returns' ),
			self::RESOLUTION_PRICE_REDUCTION => __( 'Obniżenie ceny', 'sell-ai-returns' ),
			default                          => $this->requested_resolution,
		};
	}

	/**
	 * Formatted request number shown to humans. Format is configurable via plugin settings.
	 * Default: ZWR-YYYY-XXXXXX
	 */
	public function get_formatted_number(): string {
		$s       = (array) get_option( 'sellai_returns_settings', [] );
		$prefix  = preg_replace( '/[^A-Z0-9\-_]/i', '', $s['number_prefix'] ?? 'ZWR' ) ?: 'ZWR';
		$sep     = substr( $s['number_separator'] ?? '-', 0, 3 ) ?: '-';
		$padding = max( 1, min( 10, (int) ( $s['number_padding'] ?? 6 ) ) );
		$with_yr = ( $s['number_include_year'] ?? '1' ) !== '0';

		if ( $with_yr ) {
			return sprintf( '%s%s%s%s%0' . $padding . 'd', $prefix, $sep, $this->created_at->format( 'Y' ), $sep, $this->id );
		}

		return sprintf( '%s%s%0' . $padding . 'd', $prefix, $sep, $this->id );
	}

	/**
	 * Decode and return products_json as an array.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_products(): array {
		if ( empty( $this->products_json ) ) {
			return [];
		}
		$decoded = json_decode( $this->products_json, true );
		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * WooCommerce refund IDs created for this request by the plugin.
	 *
	 * @return int[]
	 */
	public function get_refund_ids(): array {
		if ( $this->wc_refund_ids === '' ) {
			return [];
		}
		return array_values( array_filter( array_map( 'absint', explode( ',', $this->wc_refund_ids ) ) ) );
	}

	/**
	 * All resolution slugs the merchant can pick for a complaint.
	 *
	 * @return string[]
	 */
	public static function get_all_resolutions(): array {
		return [
			self::RESOLUTION_REFUND,
			self::RESOLUTION_REPLACEMENT,
			self::RESOLUTION_REPAIR,
			self::RESOLUTION_PRICE_REDUCTION,
		];
	}

	// ── Business logic ───────────────────────────────────────────────────────

	/**
	 * Legal response deadline in days (14 days for all Polish-law bases).
	 */
	public function get_legal_deadline_days(): int {
		return 14;
	}

	/**
	 * Whether the merchant deadline has passed and the request is still open.
	 */
	public function is_overdue(): bool {
		if ( $this->deadline_at === null ) {
			return false;
		}

		if ( in_array( $this->status, self::get_terminal_statuses(), true ) ) {
			return false;
		}

		return $this->deadline_at < new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	// ── Static helpers ───────────────────────────────────────────────────────

	/** @return string[] */
	public static function get_all_statuses(): array {
		return [
			self::STATUS_PENDING,
			self::STATUS_IN_REVIEW,
			self::STATUS_ACCEPTED,
			self::STATUS_REJECTED,
			self::STATUS_CLOSED,
		];
	}

	/** @return string[] Statuses that mean the request is resolved and should not change. */
	public static function get_terminal_statuses(): array {
		return [ self::STATUS_ACCEPTED, self::STATUS_REJECTED, self::STATUS_CLOSED ];
	}

	/** @return string[] All valid legal_basis values. */
	public static function get_all_bases(): array {
		return [
			self::BASIS_WITHDRAWAL,
			self::BASIS_WARRANTY,
			self::BASIS_GUARANTEE,
			self::BASIS_TRANSPORT_DAMAGE,
			self::BASIS_OTHER,
		];
	}

	/**
	 * Map a wizard claim_type slug to (request_type, legal_basis).
	 *
	 * @return array{request_type: string, legal_basis: string}
	 */
	public static function claim_type_to_fields( string $claim_type ): array {
		return match ( $claim_type ) {
			'withdrawal'        => [ 'request_type' => self::TYPE_RETURN,    'legal_basis' => self::BASIS_WITHDRAWAL ],
			'quality_complaint' => [ 'request_type' => self::TYPE_COMPLAINT, 'legal_basis' => self::BASIS_WARRANTY ],
			'transport_damage'  => [ 'request_type' => self::TYPE_COMPLAINT, 'legal_basis' => self::BASIS_TRANSPORT_DAMAGE ],
			'other'             => [ 'request_type' => self::TYPE_COMPLAINT, 'legal_basis' => self::BASIS_OTHER ],
			default             => [ 'request_type' => self::TYPE_COMPLAINT, 'legal_basis' => self::BASIS_OTHER ],
		};
	}

	/**
	 * Map a per-product reason slug (chosen by the customer in the form) to a legal basis.
	 */
	public static function reason_to_basis( string $reason ): string {
		return match ( $reason ) {
			'mind_change'      => self::BASIS_WITHDRAWAL,
			'defect',
			'not_as_described',
			'missing_item'     => self::BASIS_WARRANTY,
			'damage'           => self::BASIS_TRANSPORT_DAMAGE,
			'wrong_item',
			'other'            => self::BASIS_OTHER,
			default            => self::BASIS_OTHER,
		};
	}

	/**
	 * Aggregate per-product reasons into request-level (request_type, legal_basis).
	 * If every product shares one legal basis, that basis is used; otherwise BASIS_MIXED.
	 *
	 * @param string[] $reasons List of per-product reason slugs.
	 * @return array{request_type: string, legal_basis: string}
	 */
	public static function reasons_to_fields( array $reasons ): array {
		$bases = array_values( array_unique( array_map(
			[ self::class, 'reason_to_basis' ],
			array_filter( $reasons, static fn( $r ) => $r !== '' )
		) ) );

		if ( count( $bases ) === 1 ) {
			$basis = $bases[0];
			$type  = $basis === self::BASIS_WITHDRAWAL ? self::TYPE_RETURN : self::TYPE_COMPLAINT;
			return [ 'request_type' => $type, 'legal_basis' => $basis ];
		}

		if ( count( $bases ) === 0 ) {
			return [ 'request_type' => self::TYPE_COMPLAINT, 'legal_basis' => self::BASIS_OTHER ];
		}

		return [ 'request_type' => self::TYPE_COMPLAINT, 'legal_basis' => self::BASIS_MIXED ];
	}

	// ── Private ──────────────────────────────────────────────────────────────

	private static function parse_datetime( ?string $value ): ?DateTimeImmutable {
		if ( empty( $value ) || $value === '0000-00-00 00:00:00' ) {
			return null;
		}

		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );

		return $dt !== false ? $dt : null;
	}
}

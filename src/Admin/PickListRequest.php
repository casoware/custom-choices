<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Fulfillment\OrderStatuses;

/** Which orders the screen of the pick lists shows, and how. All of it is in its address. */
final readonly class PickListRequest {
	/** Every status that the shop chose. */
	public const ANY = 'any';

	public const ALL    = 'all';
	public const PICK   = 'pick';
	public const BUILD  = 'build';
	public const TOTALS = 'totals';

	/**
	 * @param list<int> $orders    IDs that somebody chose. Without any, the status decides.
	 * @param string    $status    One of the shop's choice, or ANY.
	 * @param string    $show      ALL, PICK, BUILD or TOTALS.
	 * @param bool      $is_split  Whether each order and each build starts on a new sheet of paper.
	 * @param int       $page      From 1.
	 */
	public function __construct(
		public array $orders,
		public string $status,
		public string $show,
		public bool $is_split,
		public int $page,
	) {}

	/** Unknown values count as not given. */
	public static function current(): self {
		// phpcs:disable WordPress.Security.NonceVerification -- Only shows it.
		$text   = static fn( string $key ): string => is_string( $_GET[ $key ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		$orders = array_values( array_filter( wp_parse_id_list( $text( 'orders' ) ) ) );
		sort( $orders );
		$status = $text( 'status' );
		$show   = $text( 'show' );
		$chosen = OrderStatuses::chosen();

		return new self(
			$orders,
			in_array( $status, array( self::ANY, ...$chosen ), true ) ? $status : $chosen[0],
			in_array( $show, array( self::PICK, self::BUILD, self::TOTALS ), true ) ? $show : self::ALL,
			'' !== $text( 'split' ),
			max( 1, absint( $text( 'paged' ) ) )
		);
		// phpcs:enable
	}

	/**
	 * @return list<string> Without `wc-`.
	 */
	public function statuses(): array {
		return self::ANY === $this->status ? OrderStatuses::chosen() : array( $this->status );
	}

	/**
	 * What to add to an address to get the same again. The page is left out.
	 *
	 * @return array<string, string>
	 */
	public function query(): array {
		return array_filter(
			array(
				'orders' => implode( ',', $this->orders ),
				'status' => array() === $this->orders ? $this->status : '',
				'show'   => self::ALL === $this->show ? '' : $this->show,
				'split'  => $this->is_split ? '1' : '',
			),
			static fn( string $value ): bool => '' !== $value
		);
	}
}

<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Casoware\CustomChoices\Catalog\SalesModes;

/**
 * Who may see a product that is not sold on its own.
 *
 * Such a product is closed: nobody can buy it alone. It is hidden from the public, and only from the public. Staff who
 * can edit products, WP-CLI and scheduled work see the whole catalog, so that orders, stock and integrations keep
 * working. This is a sales rule and keeps nothing secret.
 */
final readonly class SalesPolicy {
	public function __construct( private SalesModes $modes ) {}

	/** Whether this request is made for a visitor of the shop. */
	public static function is_public(): bool {
		// Action Scheduler also works in requests of guests.
		return ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_cron() && ! doing_action( 'action_scheduler_run_queue' ) && ! current_user_can( 'edit_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}

	/** Whether a product or variation is not sold on its own. */
	public static function is_closed( int $id ): bool {
		return $id > 0 && ! SalesModes::sells_standalone( $id );
	}

	/** Whether this request must not learn that a product or variation exists. */
	public static function is_hidden( int $id ): bool {
		return self::is_closed( $id ) && self::is_public();
	}

	/**
	 * @param array<int|string, mixed> $ids Of products or variations.
	 * @return list<mixed> Without the hidden ones.
	 */
	public static function visible( array $ids ): array {
		if ( ! self::is_public() ) {
			return array_values( $ids );
		}

		// Otherwise each one is two statements, and there can be hundreds.
		_prime_post_caches( array_filter( array_map( intval( ... ), array_values( $ids ) ), static fn( int $id ): bool => $id > 0 ), false );

		return array_values( array_filter( $ids, static fn( mixed $id ): bool => ! self::is_closed( (int) $id ) ) );
	}

	/**
	 * A condition that leaves closed products out of a statement.
	 *
	 * @param literal-string $column With product IDs.
	 */
	public static function open_only_sql( string $column ): string {
		return " AND $column NOT IN ( " . SalesModes::closed_ids_sql() . ' )';
	}

	/**
	 * Every closed product and variation, for a query that takes no condition.
	 *
	 * @return list<int>
	 */
	public function closed_ids(): array {
		return $this->modes->closed_ids();
	}
}

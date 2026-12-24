<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Storage\Database;
use WC_Session;

/**
 * What WooCommerce answers for one product at a time, asked for many in one statement each.
 */
final readonly class ShopFacts {
	/** Orders whose stock hold counts. WooCommerce has the same list and removes a hold once the stock is reduced. */
	private const HOLDING = array( 'wc-checkout-draft', 'wc-pending', 'wc-failed', 'wc-processing', 'wc-on-hold', 'wc-completed' );

	public function __construct( private Database $database ) {}

	/**
	 * The enabled variations of variable products, in the order in which WooCommerce looks for the one that
	 * matches: by menu order, then by ID. Like there, a variation that stores no attribute at all is never found.
	 *
	 * @param array<int, list<string>> $axes By variable product.
	 * @return array<int, array<int, array<string, string|null>>> Attributes on every axis, null for "any", by variation ID by product.
	 */
	public function variations( array $axes ): array {
		$parents = array_keys( array_filter( $axes ) );
		$keys    = array_values( array_unique( array_merge( ...array_values( $axes ) ) ) );
		$found   = array();

		if ( array() === $parents ) {
			return array();
		}

		$rows = $this->database->rows(
			"SELECT p.post_parent AS parent, p.ID AS id, m.meta_key AS name, m.meta_value AS value FROM %i p JOIN %i m ON m.post_id = p.ID
			WHERE p.post_type = 'product_variation' AND p.post_status = 'publish'
			AND p.post_parent IN (%d" . str_repeat( ', %d', count( $parents ) - 1 ) . ') AND m.meta_key IN (%s' . str_repeat( ', %s', count( $keys ) - 1 ) . ')
			ORDER BY p.menu_order, p.ID, m.meta_id',
			Database::store_table( 'posts' ),
			Database::store_table( 'postmeta' ),
			...$parents,
			...array_map( static fn( string $axis ): string => "attribute_$axis", $keys )
		);

		foreach ( $rows as $row ) {
			$parent = (int) $row['parent'];
			$axis   = substr( (string) $row['name'], strlen( 'attribute_' ) );

			if ( in_array( $axis, $axes[ $parent ], true ) ) {
				$found[ $parent ][ (int) $row['id'] ]        ??= array_fill_keys( $axes[ $parent ], null );
				$found[ $parent ][ (int) $row['id'] ][ $axis ] = '' === (string) $row['value'] ? null : $row['value'];
			}
		}

		return $found;
	}

	/**
	 * Which of the products share their own SKU with another product or variation that is not in the trash.
	 *
	 * @param list<int> $ids
	 * @return array<int, true>
	 */
	public function with_shared_sku( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		$lookup = Database::store_table( 'wc_product_meta_lookup' );
		$rows   = $this->database->rows(
			"SELECT DISTINCT mine.product_id AS id FROM %i mine JOIN %i other ON other.sku = mine.sku AND other.product_id <> mine.product_id
			JOIN %i p ON p.ID = other.product_id AND p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash'
			WHERE mine.sku <> '' AND mine.product_id IN (%d" . str_repeat( ', %d', count( $ids ) - 1 ) . ')',
			$lookup,
			$lookup,
			Database::store_table( 'posts' ),
			...$ids
		);

		return array_fill_keys( array_map( intval( ... ), array_column( $rows, 'id' ) ), true );
	}

	/**
	 * Units that unpaid orders hold for a while. The hold of the shopper's own order does not count, because the
	 * order is made from the cart that is being evaluated.
	 *
	 * @param list<int> $owners Products that count stock.
	 * @return array<int, int> Units by stock owner.
	 */
	public function held_units( array $owners ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own switch for holding stock.
		if ( array() === $owners || ! apply_filters( 'woocommerce_hold_stock_for_checkout', 'yes' === get_option( 'woocommerce_manage_stock' ) ) ) {
			return array();
		}

		$statuses = self::holding_statuses();
		$hpos     = OrderUtil::custom_orders_table_usage_is_enabled();
		$rows     = $this->database->rows(
			'SELECT held.product_id AS id, SUM(held.stock_quantity) AS units FROM %i held JOIN %i o ON o.%i = held.order_id
			WHERE held.expires > FROM_UNIXTIME(%d) AND held.order_id <> %d
			AND o.%i IN (%s' . str_repeat( ', %s', count( $statuses ) - 1 ) . ') AND held.product_id IN (%d' . str_repeat( ', %d', count( $owners ) - 1 ) . ')
			GROUP BY held.product_id',
			Database::store_table( 'wc_reserved_stock' ),
			Database::store_table( $hpos ? 'wc_orders' : 'posts' ),
			$hpos ? 'id' : 'ID',
			Clock::now()->getTimestamp(),
			self::own_order(),
			$hpos ? 'status' : 'post_status',
			...$statuses,
			...$owners
		);

		return array_map( static fn( string $units ): int => (int) ceil( (float) $units ), array_column( $rows, 'units', 'id' ) );
	}

	/**
	 * @return non-empty-list<string>
	 */
	private static function holding_statuses(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own list. A custom status can be added there.
		$statuses = apply_filters( 'woocommerce_reserved_stock_order_statuses', self::HOLDING );
		$statuses = is_array( $statuses ) ? array_filter( $statuses, is_string( ... ) ) : array();

		return array() === $statuses ? self::HOLDING : array_values( array_map( static fn( string $status ): string => str_starts_with( $status, 'wc-' ) ? $status : "wc-$status", $statuses ) );
	}

	/**
	 * The order that this shopper has started: as in the cart of WooCommerce, the one of the classic checkout, or
	 * else the draft of the Store API. 0 when there is none.
	 */
	private static function own_order(): int {
		/** @var WC_Session|null $session Null on the command line and in the administration. */
		$session = WC()->session;
		$waiting = absint( $session?->get( 'order_awaiting_payment' ) );

		return 0 === $waiting ? absint( $session?->get( 'store_api_draft_order' ) ) : $waiting;
	}
}

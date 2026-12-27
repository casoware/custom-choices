<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\GroupGraph;
use WC_Order_Item;

/**
 * What a shopper sees as one row of a cart or an order, for other plugins. See cwchoice_shown_rows().
 */
final class ShownRows {
	/**
	 * @param array<string, mixed> $row Of the cart, with its key.
	 * @return list<array<string, mixed>>
	 */
	public static function of_cart( array $row ): array {
		$key  = $row['key'] ?? null;
		$rows = null === WC()->cart ? array() : WC()->cart->cart_contents;

		foreach ( is_string( $key ) && isset( $rows[ $key ]['cwchoice'] ) ? GroupGraph::read( $rows ) : array() as $group ) {
			if ( ! isset( $group->paths[ $key ] ) ) {
				continue;
			}

			$path  = $group->paths[ $key ];
			$parts = array_filter( $group->paths, static fn( string $other ): bool => $group->shown_in( $other ) === $path );

			return null === $group->shown_in( $path ) ? array( $row, ...array_map( static fn( string $part ): array => array( 'key' => $part ) + $rows[ $part ], array_map( strval( ... ), array_keys( $parts ) ) ) ) : array();
		}

		return array( $row );
	}

	/**
	 * @return list<WC_Order_Item>
	 */
	public static function of_order( WC_Order_Item $item, ShownItems $shown ): array {
		return null === $shown->shown_in( $item ) ? array( $item, ...array_values( $shown->choices( $item ) ) ) : array();
	}
}

<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

/**
 * Which rows of the WooCommerce cart belong to a group, and what the others take from the stock.
 */
final class CartRows {
	/** The key under which a row keeps its group. */
	public const KEY = 'cwchoice';

	/**
	 * What a row says about its group. A row that claims to belong to one and does not say which gets a group of
	 * its own, so that it is noticed instead of being sold.
	 *
	 * @param array<string, mixed> $row
	 * @return string|null Null for an ordinary row.
	 */
	public static function group_of( array $row ): ?string {
		if ( ! array_key_exists( self::KEY, $row ) ) {
			return null;
		}

		$group = is_array( $row[ self::KEY ] ) ? $row[ self::KEY ]['group'] ?? null : null;

		return is_string( $group ) && '' !== $group ? $group : 'unknown-' . ( $row['key'] ?? '' );
	}

	/**
	 * Units by product or variation in the rows that are not part of a group.
	 *
	 * A choice that was bought as an ordinary row beside the group can still be part of its selection. The
	 * evaluation counts it there, so its row does not count again.
	 *
	 * @param array<string, array<string, mixed>> $contents Of the cart.
	 * @param string|null                         $group_id Null when the group is not in the cart yet.
	 * @return array<int, int>
	 */
	public static function units_beside( array $contents, ?string $group_id ): array {
		$units = array();
		$own   = array();

		foreach ( $contents as $row ) {
			$group = self::group_of( $row );

			if ( null !== $group && $group === $group_id ) {
				$own += $row[ self::KEY ]['independent'] ?? array();
				continue;
			}

			$id           = (int) ( $row['variation_id'] ?? 0 ) ?: (int) ( $row['product_id'] ?? 0 ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			$units[ $id ] = ( $units[ $id ] ?? 0 ) + (int) ceil( (float) ( $row['quantity'] ?? 0 ) );
		}

		foreach ( $own as list( $id, $bought ) ) {
			$units[ $id ] = max( 0, ( $units[ $id ] ?? 0 ) - $bought );
		}

		return array_filter( $units );
	}
}

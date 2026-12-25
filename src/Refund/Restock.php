<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** Which returned units go back into stock. */
final class Restock {
	/** What WooCommerce took from stock for an item and has not put back. */
	private const TAKEN = '_reduced_stock';

	/**
	 * No more than WooCommerce took and did not put back, for example with a refund that was deleted later.
	 *
	 * @param array<string, Share> $shares By path.
	 * @return array<string, int> By path.
	 */
	public static function of( Account $account, array $shares ): array {
		$units = array();
		$taken = self::taken( $account, $shares );

		foreach ( $shares as $path => $share ) {
			$product        = isset( $account->items[ $path ] ) ? $account->items[ $path ]->get_product() : null;
			$units[ $path ] = $product && $product->managing_stock() ? min( $share->units, max( 0, $taken[ $path ] ?? 0 ) ) : 0;
		}

		return array_filter( $units );
	}

	/**
	 * What still goes back when an attempt is recorded. When its refund is there, some units can be in stock already:
	 * those that WooCommerce does not count as taken any more.
	 *
	 * @return array<string, int> By path.
	 */
	public static function of_attempt( Account $account, Attempt $attempt ): array {
		$allowed = self::of( $account, $attempt->shares );
		$taken   = self::taken( $account, $attempt->stocked );
		$units   = array();

		foreach ( $attempt->stocked as $path => $wanted ) {
			$back           = null === $attempt->refund_id ? 0 : max( 0, ( $attempt->taken[ $path ] ?? 0 ) - ( $taken[ $path ] ?? 0 ) );
			$units[ $path ] = max( 0, min( $wanted - $back, $allowed[ $path ] ?? 0 ) );
		}

		return array_filter( $units );
	}

	/**
	 * @param array<string, mixed> $lines By path.
	 * @return array<string, int> By path.
	 */
	public static function taken( Account $account, array $lines ): array {
		return array_map( static fn( object $item ): int => (int) $item->get_meta( self::TAKEN ), array_intersect_key( $account->items, $lines ) );
	}
}

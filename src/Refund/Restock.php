<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use WC_Order_Item_Product;
use WC_Product;

/**
 * Which returned units go back into stock. WooCommerce puts them back to the product that the item of the order names
 * now. That has to be the one that was sold, and its units have to be counted where they were taken from.
 */
final class Restock {
	/** What WooCommerce took from stock for an item and has not put back. */
	public const TAKEN = '_reduced_stock';

	/**
	 * Units of a refund that are in stock when it is complete, also those that went back earlier. No more go back than
	 * WooCommerce took and did not put back, for example with a refund that was deleted later.
	 *
	 * @param array<string, Share> $shares By path.
	 * @return array<string, int> By path.
	 */
	public static function of( Account $account, array $shares ): array {
		return self::total( $account, self::units( $shares ) );
	}

	/**
	 * Units that are in stock already: for a refund, or for one that is not there any more because it failed later.
	 *
	 * @param array<string, int> $units     Of a refund, by path.
	 * @param int|null           $refund_id When WooCommerce has the refund.
	 * @return array<string, int> By path.
	 */
	public static function back( Account $account, array $units, ?int $refund_id = null ): array {
		$back = array();

		foreach ( array_intersect_key( $account->items, $units ) as $path => $item ) {
			$back[ $path ] = min( $units[ $path ], null === $refund_id ? Restocked::free( $account->order, $item ) : Restocked::of( $item, $refund_id ) );
		}

		return array_filter( $back );
	}

	/**
	 * Units that still go back into stock.
	 *
	 * @param array<string, int> $units     Of a refund, by path.
	 * @param int|null           $refund_id See back().
	 * @return array<string, int> By path.
	 */
	public static function missing( Account $account, array $units, ?int $refund_id = null ): array {
		return array_filter( self::owed( $account, $units, $refund_id ), static fn( string $path ): bool => self::is_possible( $account, $path, $account->items[ $path ] ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Units of all items that are in stock and that no refund has returned.
	 *
	 * @return array<string, int> By path.
	 */
	public static function free( Account $account ): array {
		return self::back( $account, array_map( static fn(): int => PHP_INT_MAX, $account->items ) );
	}

	/**
	 * @param array<string, Share> $shares By path.
	 * @return array<string, int> By path.
	 */
	public static function units( array $shares ): array {
		return array_map( static fn( Share $share ): int => $share->units, $shares );
	}

	/** Whether units of a line can go back into stock: somebody counts them, and where they were taken from. */
	public static function is_possible( Account $account, string $path, WC_Order_Item_Product $item ): bool {
		return null !== self::owner( $item->get_product() ) && null === self::obstacle( $account, $path, $item );
	}

	/** Units that WooCommerce took from stock for an item and has not put back. */
	public static function taken_of( WC_Order_Item_Product $item ): int {
		return max( 0, (int) $item->get_meta( self::TAKEN ) );
	}

	/**
	 * Units that are in stock when an attempt is recorded, like of().
	 *
	 * @return array<string, int> By path.
	 */
	public static function of_attempt( Account $account, Attempt $attempt ): array {
		$units = array_intersect_key( $attempt->stocked, $account->lines_of( $attempt ) );

		// Another plugin can keep the stock in a way that leaves no room for Restocked, and the process can have died
		// then. As long as the refund is there, those are back that WooCommerce does not count as taken any more.
		foreach ( null === $attempt->refund_id ? array() : self::taken( $account, $units ) as $path => $taken ) {
			if ( 0 === Restocked::of( $account->items[ $path ], $attempt->refund_id ) ) {
				$units[ $path ] -= max( 0, ( $attempt->taken[ $path ] ?? 0 ) - $taken );
			}
		}

		return self::total( $account, array_filter( $units, static fn( int $count ): bool => $count > 0 ), $attempt->refund_id );
	}

	/**
	 * The lines whose units would go back, but to something else than what was sold.
	 *
	 * @param array<string, Share> $shares By path.
	 * @return array<string, Obstacle> By path.
	 */
	public static function obstacles( Account $account, array $shares ): array {
		$obstacles = array();

		foreach ( array_keys( self::owed( $account, self::units( $shares ) ) ) as $path ) {
			$obstacles[ $path ] = self::obstacle( $account, $path, $account->items[ $path ] );
		}

		return array_filter( $obstacles );
	}

	/**
	 * Where the units of an item would go now: product, variation, and who counts them.
	 *
	 * @return array{int, int, int|null}
	 */
	public static function target( WC_Order_Item_Product $item ): array {
		return array( $item->get_product_id(), $item->get_variation_id(), self::owner( $item->get_product() ) );
	}

	/**
	 * @param array<string, mixed> $lines By path.
	 * @return array<string, int> By path.
	 */
	public static function taken( Account $account, array $lines ): array {
		return array_map( self::taken_of( ... ), array_intersect_key( $account->items, $lines ) );
	}

	/**
	 * @param array<string, int> $units See missing().
	 * @return array<string, int> By path.
	 */
	private static function total( Account $account, array $units, ?int $refund_id = null ): array {
		$back    = self::back( $account, $units, $refund_id );
		$missing = self::missing( $account, $units, $refund_id );
		$total   = array();

		foreach ( array_keys( array_intersect_key( $account->items, $back + $missing ) ) as $path ) {
			$total[ $path ] = ( $back[ $path ] ?? 0 ) + ( $missing[ $path ] ?? 0 );
		}

		return $total;
	}

	/**
	 * Units that were taken from stock and are not back.
	 *
	 * @param array<string, int> $units See missing().
	 * @return array<string, int> By path.
	 */
	private static function owed( Account $account, array $units, ?int $refund_id = null ): array {
		$back = self::back( $account, $units, $refund_id );
		$owed = array();

		foreach ( self::taken( $account, $units ) as $path => $taken ) {
			$owed[ $path ] = min( $units[ $path ] - ( $back[ $path ] ?? 0 ), $taken );
		}

		return array_filter( $owed );
	}

	/** Null also when there is no stock to change, because the product was deleted or its units are not counted. */
	private static function obstacle( Account $account, string $path, WC_Order_Item_Product $item ): ?Obstacle {
		$sold = $account->sold[ $path ] ?? null;

		list( $product_id, $variation_id, $owner_id ) = self::target( $item );

		if ( null === $owner_id ) {
			return null;
		}

		// WooCommerce does not name a variation any more that was deleted. Its main product can have counted the units.
		$is_deleted = null !== $sold && 0 === $variation_id && 0 !== $sold->variation_id && false === wc_get_product( $sold->variation_id );

		if ( null === $sold || $product_id !== $sold->product_id || ( $variation_id !== $sold->variation_id && ! $is_deleted ) ) {
			return Obstacle::Product;
		}

		// Units are taken when the order is paid, and the snapshot is older. Without a recorded owner, only a product without variations leaves no doubt.
		$was = TakenFrom::owner( $item ) ?? $sold->owner_id ?? ( 0 === $sold->variation_id ? $sold->product_id : null );

		return $was === $owner_id ? null : Obstacle::Owner;
	}

	private static function owner( mixed $product ): ?int {
		return $product instanceof WC_Product && $product->managing_stock() ? $product->get_stock_managed_by_id() : null;
	}
}

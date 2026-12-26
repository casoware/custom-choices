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
	 * No more than WooCommerce took and did not put back, for example with a refund that was deleted later.
	 *
	 * @param array<string, Share> $shares By path.
	 * @return array<string, int> By path.
	 */
	public static function of( Account $account, array $shares ): array {
		$units = array();

		foreach ( self::owed( $account, $shares ) as $path => $owed ) {
			$product        = $account->items[ $path ]->get_product();
			$units[ $path ] = $product && $product->managing_stock() && null === self::obstacle( $account, $path ) ? $owed : 0;
		}

		return array_filter( $units );
	}

	/** Units that WooCommerce took from stock for an item and has not put back. */
	public static function taken_of( WC_Order_Item_Product $item ): int {
		return max( 0, (int) $item->get_meta( self::TAKEN ) );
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
	 * The lines whose units would go back, but to something else than what was sold.
	 *
	 * @param array<string, Share> $shares By path.
	 * @return array<string, Obstacle> By path.
	 */
	public static function obstacles( Account $account, array $shares ): array {
		$obstacles = array();

		foreach ( array_keys( self::owed( $account, $shares ) ) as $path ) {
			$obstacles[ $path ] = self::obstacle( $account, $path );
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
	 * Units that were taken from stock for some shares and are not back.
	 *
	 * @param array<string, Share> $shares By path.
	 * @return array<string, int> By path.
	 */
	private static function owed( Account $account, array $shares ): array {
		$owed = array();

		foreach ( self::taken( $account, $shares ) as $path => $taken ) {
			$owed[ $path ] = min( $shares[ $path ]->units, $taken );
		}

		return array_filter( $owed );
	}

	/** Null also when there is no stock to change, because the product was deleted or its units are not counted. */
	private static function obstacle( Account $account, string $path ): ?Obstacle {
		$sold = $account->sold[ $path ] ?? null;
		$item = $account->items[ $path ];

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

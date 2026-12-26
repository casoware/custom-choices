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
			$units[ $path ] = self::is_possible( $account, $path, $account->items[ $path ] ) ? $owed : 0;
		}

		return array_filter( $units );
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
	 * What still goes back when an attempt is recorded. When its refund is there, some units can be in stock already:
	 * those that WooCommerce does not count as taken any more. An attempt that was noted after its restock knows them itself.
	 *
	 * @return array<string, int> By path.
	 */
	public static function of_attempt( Account $account, Attempt $attempt ): array {
		$allowed = self::of( $account, $account->lines_of( $attempt ) );
		$back    = self::returned( $account, $attempt );
		$units   = array();

		foreach ( $attempt->stocked as $path => $wanted ) {
			$units[ $path ] = max( 0, min( $wanted - ( $back[ $path ] ?? 0 ), $allowed[ $path ] ?? 0 ) );
		}

		return array_filter( $units );
	}

	/**
	 * Units that the refund of an attempt has put back, beyond those that the attempt knows of. Its process can have died
	 * in between. Without the refund, somebody else can have put them back.
	 *
	 * @return array<string, int> By path.
	 */
	public static function returned( Account $account, Attempt $attempt ): array {
		$back = array();

		foreach ( null === $attempt->refund_id ? array() : self::taken( $account, $attempt->stocked ) as $path => $taken ) {
			$back[ $path ] = max( 0, ( $attempt->taken[ $path ] ?? 0 ) - $taken );
		}

		return $back;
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

<?php
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- It reads the add request the way such plugins do.

declare( strict_types=1 );

use Casoware\CustomChoices\Tests\Doubles\Log;

final class WC_Product_Addons {
	private const KEY = 'cwchoice_test_addons';

	public static function register(): void {
		add_filter( 'woocommerce_add_cart_item_data', array( self::class, 'choose' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item', array( self::class, 'charge' ) );
		add_filter( 'woocommerce_get_cart_item_from_session', array( self::class, 'charge' ) );
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function choose( array $data, int $product_id ): array {
		foreach ( (array) get_post_meta( $product_id, '_product_addons', true ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}

			$index  = $_REQUEST[ "addon-{$group['id']}" ] ?? $group['default'] ?? '';
			$option = '' === $index ? null : ( $group['options'][ (int) $index ] ?? null );

			if ( null !== $option ) {
				$data[ self::KEY ][] = array(
					'label'  => $option['label'],
					'amount' => (float) $option['price'],
				);
			}
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $item
	 * @return array<string, mixed>
	 */
	public static function charge( array $item ): array {
		$amount = array_sum( array_column( $item[ self::KEY ] ?? array(), 'amount' ) );

		if ( $amount > 0 ) {
			$item['data']->set_price( (float) $item['data']->get_price( 'edit' ) + $amount );
			Log::add(
				'price-owner',
				array(
					'productId' => $item['product_id'],
					'amount'    => $amount,
				)
			);
		}

		return $item;
	}
}

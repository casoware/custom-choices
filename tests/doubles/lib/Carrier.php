<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use WC_Shipping_Method;

final class Carrier extends WC_Shipping_Method {
	public const ID = 'cwchoice_test_carrier';

	/**
	 * @param int $instance_id
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id           = self::ID;
		$this->instance_id  = absint( $instance_id );
		$this->method_title = 'Test carrier';
		$this->title        = 'Test carrier';
		$this->tax_status   = 'none';
		$this->supports     = array( 'shipping-zones' );
	}

	/**
	 * @param array<string, mixed> $package
	 */
	public function is_available( $package ): bool {
		return '' !== option( 'carrier' );
	}

	/**
	 * 5.00, plus 0.01 for each gram, plus one percent of the value.
	 *
	 * @param array<string, mixed> $package
	 */
	public function calculate_shipping( $package = array() ): void {
		$items = array();
		$grams = 0.0;

		foreach ( $package['contents'] as $item ) {
			$weight  = (float) $item['data']->get_weight();
			$grams  += $weight * $item['quantity'];
			$items[] = array(
				'productId'   => $item['product_id'],
				'variationId' => $item['variation_id'],
				'quantity'    => $item['quantity'],
				'grams'       => $weight,
				'value'       => wc_format_decimal( $item['line_total'], wc_get_price_decimals() ),
			);
		}

		$value = (float) $package['contents_cost'];

		Log::add(
			'carrier',
			array(
				'items'   => $items,
				'grams'   => $grams,
				'value'   => wc_format_decimal( $value, wc_get_price_decimals() ),
				'country' => $package['destination']['country'],
			)
		);

		$this->add_rate(
			array(
				'id'      => $this->get_rate_id(),
				'label'   => $this->title,
				'cost'    => 5 + 0.01 * $grams + 0.01 * $value,
				'package' => $package,
			)
		);
	}
}

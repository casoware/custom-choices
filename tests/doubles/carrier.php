<?php
/**
 * Shipping method "cwchoice_test_carrier". Log channel "carrier": every package it was asked to quote.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

add_filter(
	'woocommerce_shipping_methods',
	static function ( array $methods ): array {
		require_once __DIR__ . '/lib/Carrier.php';
		$methods[ Carrier::ID ] = Carrier::class;
		return $methods;
	}
);

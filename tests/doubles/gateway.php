<?php
/**
 * Payment method "cwchoice_test". Log channel "gateway": one entry per request that reaches the payment provider.
 *
 * "paid" charges every order. "declined_once" refuses the first attempt of each order. "lost_response"
 * charges the first attempt, but the store gets a timeout instead of the answer; a retry finds the charge.
 * A refund is accepted, unless the option "refund" says "declined"; with "unsupported" the method offers none.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

add_filter(
	'woocommerce_payment_gateways',
	static function ( array $gateways ): array {
		require_once __DIR__ . '/lib/Gateway.php';
		$gateways[] = Gateway::class;
		return $gateways;
	}
);

add_action(
	'woocommerce_blocks_payment_method_type_registration',
	static function ( PaymentMethodRegistry $registry ): void {
		require_once __DIR__ . '/lib/Gateway.php';
		require_once __DIR__ . '/lib/GatewayBlock.php';
		$registry->register( new GatewayBlock() );
	}
);

<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** Offers the gateway in the Checkout block. */
final class GatewayBlock extends AbstractPaymentMethodType {
	/** @var string */
	protected $name = Gateway::ID;

	public function initialize(): void {}

	public function is_active(): bool {
		return '' !== option( 'gateway' );
	}

	/**
	 * @return list<string>
	 */
	public function get_payment_method_script_handles(): array {
		wp_register_script( 'cwchoice-test-gateway', content_url( 'mu-plugins/lib/gateway-block.js' ), array( 'wc-blocks-registry', 'wp-element' ), CWCHOICE_VERSION, true );

		return array( 'cwchoice-test-gateway' );
	}
}

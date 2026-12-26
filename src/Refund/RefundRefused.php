<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use RuntimeException;

/** Nothing was refunded. Units can be in stock again all the same when it failed late: see Restocked. */
final class RefundRefused extends RuntimeException {
	private function __construct(
		public readonly Problem $problem,
		public readonly string $detail,
	) {
		parent::__construct( $problem->value );
	}

	/**
	 * @param string $detail Path of a line, or the words of WooCommerce or the payment provider.
	 *
	 * @throws self Always.
	 */
	public static function because( Problem $problem, string $detail = '' ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		throw new self( $problem, $detail );
	}
}

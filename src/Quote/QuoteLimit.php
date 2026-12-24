<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Storage\RateLimits;
use WC_Session_Handler;

/**
 * How often one shopper may ask for prices.
 */
final readonly class QuoteLimit {
	private const PER_SESSION = 60;

	/** Shared by everyone without a session, because a shop behind a proxy sees few addresses. */
	private const PER_ADDRESS = 600;

	public function __construct( private RateLimits $limits ) {}

	/**
	 * Count one more request.
	 *
	 * @param string $kind `quote`, or `form` for the controls.
	 * @throws Rejection When the minute is used up.
	 */
	public function take( string $kind ): void {
		$session = WC()->session;

		// Headers that a proxy may have set can be set by anyone, so they do not count.
		$is_within = $session instanceof WC_Session_Handler && $session->has_session()
			? $this->limits->take( $kind, 'session ' . $session->get_customer_id(), self::PER_SESSION )
			: $this->limits->take( $kind, 'address ' . sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ), self::PER_ADDRESS );

		if ( ! $is_within ) {
			throw Rejection::because( 'rate_limited' );
		}
	}
}

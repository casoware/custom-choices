<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\Operations;

/**
 * "Accept new price" as a link, protected like the links with which WooCommerce removes an item and brings it back.
 *
 * It names the price that the shopper read. When the group or its price changed in the meantime, nothing is accepted.
 */
final readonly class AcceptLink {
	private const GROUP   = 'cwchoice_accept';
	private const VERSION = 'cwchoice_version';
	private const QUOTE   = 'cwchoice_quote';

	/** WooCommerce ties the nonce of a guest to the session when the action starts with its name. */
	private const ACTION = 'woocommerce-cwchoice-accept';

	public function __construct( private Operations $operations ) {}

	public function register(): void {
		add_action( 'wp_loaded', array( $this, 'handle' ), 15 );
	}

	public static function url( Group $group, string $quote_fingerprint ): string {
		return add_query_arg(
			array(
				self::GROUP   => $group->id,
				self::VERSION => $group->version,
				self::QUOTE   => $quote_fingerprint,
				'_wpnonce'    => wp_create_nonce( self::ACTION ),
			),
			wc_get_cart_url()
		);
	}

	public function handle(): void {
		if ( ! isset( $_GET[ self::GROUP ] ) || null === WC()->cart ) {
			return;
		}

		wc_nocache_headers();

		if ( false === wp_verify_nonce( self::parameter( '_wpnonce' ), self::ACTION ) ) {
			wc_add_notice( esc_html__( 'This page is out of date. Please try again.', 'casoware-custom-choices' ), 'error' );
		} else {
			$input = array(
				'op'               => 'accept',
				'groupId'          => self::parameter( self::GROUP ),
				'groupVersion'     => (int) self::parameter( self::VERSION ),
				'quoteFingerprint' => self::parameter( self::QUOTE ),
			);

			// Following the link twice is one request.
			$outcome = $this->operations->run( $input + array( 'requestId' => 'accept-' . md5( implode( ' ', $input ) ) ) );

			if ( $outcome->is_done() ) {
				wc_add_notice( esc_html__( 'Your cart was updated.', 'casoware-custom-choices' ) );
			} else {
				wc_add_notice( esc_html( implode( ' ', $outcome->rejection->messages() ) ), 'error' );
			}
		}

		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	private static function parameter( string $name ): string {
		return is_string( $_GET[ $name ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- handle() checks it first.
	}
}

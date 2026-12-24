<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Requests;
use Closure;
use RuntimeException;
use Throwable;
use WC_Cart;
use WC_Session;

/**
 * The cart as the session of WooCommerce stores it, for this and for other requests.
 *
 * WooCommerce reads a session once per request and writes it at the end; 11.3 then replaces the whole record, 11.4
 * the values that the request changed, of which the cart is one. A commit therefore writes under a lease, and only
 * when the stored cart is still the one that this request started from.
 */
final class StoredCart {
	/** Session value with the group state that an undo brings back. */
	public const REMOVED = 'cwchoice_removed';

	/** Seconds. */
	private const LEASE = 10;
	private const WAIT  = 5;

	/** Everything in a session that describes the cart. */
	private const PARTS = array( 'cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'removed_cart_contents', 'chosen_shipping_methods', 'previous_shipping_methods', 'shipping_method_counts', self::REMOVED );

	/** Added to a row by every calculation; two carts that differ only here are the same. */
	private const RESULTS = array( 'data', 'line_tax_data', 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' );

	private string $loaded = '';

	/** Whether this request wrote a cart, or took over one that another request wrote. */
	private bool $is_committed = false;

	public function __construct( private readonly Leases $leases ) {}

	public function register(): void {
		add_action( 'woocommerce_load_cart_from_session', array( $this, 'remember' ), 0 );

		// WooCommerce writes the session at 20.
		add_action( 'shutdown', array( $this, 'settle' ), 19 );
	}

	/** Keep what this request starts from. */
	public function remember(): void {
		$this->loaded = self::signature( WC()->session->get( 'cart' ), WC()->session->get( 'applied_coupons' ) );
	}

	/**
	 * Do something while no other request of the plugin changes the cart of this session.
	 *
	 * @template T
	 * @param Closure(string, Closure(): void): T $work Gets the hash of the session, and what it has to call before it
	 *                                                  writes: that throws when the lease was lost in the meantime.
	 * @return T
	 */
	public function alone( Closure $work ): mixed {
		$hash = Requests::session_hash( (string) WC()->session->get_customer_id() );

		return $this->leases->hold(
			Leases::session( $hash ),
			self::LEASE,
			self::WAIT,
			fn( $lease ): mixed => $work(
				$hash,
				function () use ( $lease ): void {
					if ( ! $this->leases->extend( $lease, self::LEASE ) ) {
						throw Rejection::because( 'lease_busy' );
					}
				}
			)
		);
	}

	/** Whether no other request has stored another cart since this one loaded it. */
	public function is_current(): bool {
		$stored = self::stored_signature();

		// Any code can store the session of this request before its end.
		return $stored === $this->loaded || self::signature( WC()->session->get( 'cart' ), WC()->session->get( 'applied_coupons' ) ) === $stored;
	}

	/** Load the cart that another request stored, in place of the one that this request started from. */
	public function reload(): void {
		self::adopt( self::read() );
		$this->is_committed = true;

		$cart = self::cart();
		$cart->set_cart_contents( array() );
		$cart->get_cart_from_session();
	}

	/**
	 * Store the cart now.
	 *
	 * @throws RuntimeException When it did not reach the database.
	 */
	public function write(): void {
		$session = WC()->session;
		$cart    = self::cart();

		// Without its cookie, the session of a new visitor is not stored.
		if ( method_exists( $session, 'has_session' ) && ! $session->has_session() ) {
			do_action( 'woocommerce_set_cart_cookies', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce listens.
		}

		if ( method_exists( $session, 'save_data' ) ) {
			$session->save_data();
		}

		$written = self::signature( $cart->get_cart_for_session(), $cart->get_applied_coupons() );

		// The session handler does not report a failure.
		if ( self::stored_signature() !== $written ) {
			throw new RuntimeException( 'The session was not stored.' );
		}

		$this->loaded       = $written;
		$this->is_committed = true;
		$cart->persistent_cart_update();
	}

	/**
	 * After an operation, write the rest of this request under the lease too. Another request can have committed
	 * since; its cart then stays.
	 */
	public function settle(): void {
		/** @var WC_Session|null $session The stubs leave out that it can be missing. */
		$session = WC()->session;

		if ( ! $this->is_committed || null === $session || ! method_exists( $session, 'save_data' ) ) {
			return;
		}

		$this->is_committed = false;

		try {
			$this->alone(
				function () use ( $session ): void {
					if ( ! $this->is_current() ) {
						self::adopt( self::read() );
					}

					$session->save_data();
				}
			);
		} catch ( Throwable ) {
			// WooCommerce writes the session itself in a moment, as in every other request.
		}
	}

	/**
	 * The values that this request will store, for GroupWriter to put back.
	 *
	 * @return array<string, mixed>
	 */
	public static function parts(): array {
		$parts = array();

		foreach ( self::PARTS as $part ) {
			$parts[ $part ] = WC()->session->get( $part );
		}

		return $parts;
	}

	/**
	 * @param array<string, mixed> $stored Serialized or not.
	 */
	public static function adopt( array $stored ): void {
		foreach ( self::PARTS as $part ) {
			WC()->session->set( $part, self::value( $stored, $part ) );
		}
	}

	/**
	 * @throws RuntimeException In a request for which WooCommerce loads none, such as a task in the background.
	 */
	public static function cart(): WC_Cart {
		/** @var WC_Cart|null $cart The stubs leave out that it can be missing. */
		$cart = WC()->cart;

		if ( null === $cart ) {
			throw new RuntimeException( 'There is no cart.' );
		}

		return $cart;
	}

	/**
	 * The stored session, past every cache.
	 *
	 * @return array<string, mixed>
	 */
	private static function read(): array {
		$session = WC()->session;

		// The handler for carts with a token never caches, and does not have the other method.
		return match ( true ) {
			method_exists( $session, 'get_session_data_from_storage' ) => $session->get_session_data_from_storage(),
			method_exists( $session, 'get_session_data' )              => (array) $session->get_session_data(),
			default                                                    => throw new RuntimeException( 'The session cannot be read.' ),
		};
	}

	/**
	 * @param array<string, mixed> $stored
	 */
	private static function value( array $stored, string $part ): mixed {
		return maybe_unserialize( $stored[ $part ] ?? null );
	}

	private static function stored_signature(): string {
		$stored = self::read();

		return self::signature( self::value( $stored, 'cart' ), self::value( $stored, 'applied_coupons' ) );
	}

	private static function signature( mixed $rows, mixed $coupons ): string {
		$results = array_flip( self::RESULTS );
		$rows    = array_map( static fn( mixed $row ): mixed => is_array( $row ) ? array_diff_key( $row, $results ) : $row, is_array( $rows ) ? $rows : array() );

		return serialize( array( $rows, is_array( $coupons ) ? array_values( $coupons ) : array() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Compared, never read back. Rows can hold objects of other extensions.
	}
}

<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Requests;
use Casoware\CustomChoices\Storage\StorageFailure;
use Closure;
use RuntimeException;
use Throwable;
use WC_Cache_Helper;
use WC_Cart;
use WC_Session;
use WP_Error;

/**
 * The cart as the session of WooCommerce stores it, for this and for other requests.
 *
 * WooCommerce reads a session once per request and writes it at the end; 11.3 then replaces the whole record, 11.4
 * the values that the request changed, of which the cart is one. A commit therefore writes under a lease, and only
 * when the stored cart is still the one that this request started from.
 *
 * WooCommerce itself knows no lease: a checkout in another tab empties the cart whenever it is done. So the last
 * comparison and the write are one transaction that has locked the stored session.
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

	/** Whether this request wrote a cart or tried to, or took over one that another request wrote. */
	private bool $is_committed = false;

	public function __construct(
		private readonly Leases $leases,
		private readonly Database $database,
	) {}

	public function register(): void {
		add_action( 'woocommerce_load_cart_from_session', array( $this, 'remember' ), 0 );

		// Right before each checkout makes an order. The Store API compares the sessions itself, but only at its start.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'check_classic' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'check_store_api' ), 0 );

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
	 * @param mixed    $data   Of the form.
	 * @param WP_Error $errors Shown instead of making an order.
	 */
	public function check_classic( mixed $data, WP_Error $errors ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$conflict = $this->conflict();

		if ( null !== $conflict ) {
			WC()->session->set( 'refresh_totals', true );
			$errors->add( 'cwchoice_cart_conflict', esc_html( $conflict ) );
		}
	}

	/**
	 * @throws RouteException When the order would be about another cart.
	 */
	public function check_store_api(): void {
		$conflict = $this->conflict();

		if ( null !== $conflict ) {
			throw new RouteException( 'cwchoice_cart_conflict', esc_html( $conflict ), 409 );
		}
	}

	/**
	 * The shopper has changed the cart in another tab while this checkout was checked. An order would sell what is no
	 * longer in the cart. This request goes on with the cart as it is now.
	 */
	private function conflict(): ?string {
		if ( array() === GroupGraph::read( self::cart()->cart_contents ) || $this->is_current() ) {
			return null;
		}

		$this->reload();

		return implode( ' ', Rejection::because( 'cart_conflict' )->messages() );
	}

	/**
	 * Store the cart now together with what belongs to it, or neither.
	 *
	 * @param Closure(): void $record Writes the rest, on the connection of the site.
	 * @throws Throwable When nothing was stored: a Rejection with cart_conflict when another request was first.
	 */
	public function write( Closure $record ): void {
		$session = WC()->session;
		$cart    = self::cart();

		// Without its cookie, the session of a new visitor is not stored.
		if ( method_exists( $session, 'has_session' ) && ! $session->has_session() ) {
			do_action( 'woocommerce_set_cart_cookies', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce listens.
		}

		// Also when it fails: the end of the request must not store a cart that has become old.
		$this->is_committed = true;

		$written = $this->locked(
			function () use ( $session, $cart, $record ): string {
				if ( ! $this->is_current() ) {
					throw Rejection::because( 'cart_conflict' );
				}

				if ( method_exists( $session, 'save_data' ) ) {
					$session->save_data();
				}

				$written = self::signature( $cart->get_cart_for_session(), $cart->get_applied_coupons() );

				// The session handler does not report a failure.
				if ( self::stored_signature() !== $written ) {
					throw new RuntimeException( 'The session was not stored.' );
				}

				$record();

				return $written;
			}
		);

		$this->loaded = $written;
		$cart->persistent_cart_update();
	}

	/**
	 * After an operation, write the rest of this request too. Another request can have committed since; its cart then
	 * stays.
	 */
	public function settle(): void {
		/** @var WC_Session|null $session The stubs leave out that it can be missing. */
		$session = WC()->session;

		if ( ! $this->is_committed || null === $session || ! method_exists( $session, 'save_data' ) ) {
			return;
		}

		$this->is_committed = false;

		try {
			$this->locked(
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
	 * Do something with the stored session while nobody can change it, WooCommerce included. All of it is stored, or
	 * nothing.
	 *
	 * @template T
	 * @param Closure(): T $work
	 * @return T
	 */
	private function locked( Closure $work ): mixed {
		// A lock on a row that is not there would stop other new visitors. This one has no second request yet.
		$is_stored = array() !== self::read();

		try {
			return $this->database->atomically(
				function () use ( $is_stored, $work ): mixed {
					if ( $is_stored ) {
						$this->database->value( 'SELECT session_id FROM %i WHERE session_key = %s FOR UPDATE', Database::store_table( 'woocommerce_sessions' ), (string) WC()->session->get_customer_id() );
					}

					return $work();
				}
			);
		} catch ( Throwable $error ) {
			// WooCommerce has put the session into the object cache as well, and the database has taken it back.
			self::drop_cached();
			throw $error;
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
		$reads   = $GLOBALS['wpdb']->num_queries;

		// The handler for carts with a token never caches, and does not have the other method.
		$stored = match ( true ) {
			method_exists( $session, 'get_session_data_from_storage' ) => $session->get_session_data_from_storage(),
			method_exists( $session, 'get_session_data' )              => (array) $session->get_session_data(),
			default                                                    => throw new RuntimeException( 'The session cannot be read.' ),
		};

		// WooCommerce takes a failure for an empty session, and caches that.
		if ( $GLOBALS['wpdb']->num_queries > $reads && '' !== $GLOBALS['wpdb']->last_error ) {
			self::drop_cached();
			throw new StorageFailure( $GLOBALS['wpdb']->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- For the log; whoever shows it escapes it.
		}

		return $stored;
	}

	/** The next request reads the session from the database. */
	private static function drop_cached(): void {
		$group = (string) constant( 'WC_SESSION_CACHE_GROUP' );
		wp_cache_delete( WC_Cache_Helper::get_cache_prefix( $group ) . WC()->session->get_customer_id(), $group );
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

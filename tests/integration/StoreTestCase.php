<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\StoreCatalog;
use Casoware\CustomChoices\Tests\Support\Transaction;
use Casoware\CustomChoices\Tests\Support\Visit;
use Closure;
use DateTimeImmutable;
use Fiber;
use PHPUnit\Framework\TestCase;
use WC_AJAX;
use WC_Order;
use WC_Session_Handler;
use WP_REST_Request;
use WP_REST_Response;

use function Casoware\CustomChoices\Tests\Doubles\placed_orders;
use function Casoware\CustomChoices\Tests\Doubles\run_actions;
use function Casoware\CustomChoices\Tests\Doubles\set_options;

/**
 * Base of the suite "integration": the real store in this process.
 *
 * Every test starts as a guest with an empty cart, in the seeded store. It runs in one database
 * transaction that is rolled back; hooks, request data, caches, clock and recorded files are put back too.
 * Transactions of the code under test become savepoints. A statement that would commit implicitly, such as
 * CREATE TABLE, fails the test: a class that needs one sets TRANSACTION to false, and the store is then
 * restored from the snapshot around the class.
 *
 * Not covered: a class or constant that a test declares, and static properties of WooCommerce. Use the
 * "http" suite for behavior that depends on a new process.
 */
abstract class StoreTestCase extends TestCase {
	protected const TRANSACTION = true;

	private const REQUEST_GLOBALS = array( '_GET', '_POST', '_REQUEST', '_COOKIE', '_FILES', '_SERVER' );

	/** The hooks of the loaded store before any test ran. */
	private static ?HookState $hooks = null;

	/** @var array<string, array<mixed>> */
	private static array $request_data = array();

	private ?Transaction $transaction = null;

	public static function setUpBeforeClass(): void {
		if ( null === self::$hooks ) {
			Visit::end();
			unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
			rest_get_server();
			self::$hooks = HookState::capture();

			foreach ( self::REQUEST_GLOBALS as $name ) {
				self::$request_data[ $name ] = $GLOBALS[ $name ];
			}
		}

		// Web requests, or a class without a transaction, may have changed the store.
		if ( ! static::TRANSACTION || is_file( Log::FOLDER . '/dirty' ) ) {
			self::restore_snapshot();
		}
	}

	public static function tearDownAfterClass(): void {
		if ( ! static::TRANSACTION ) {
			self::restore_snapshot();
		}
	}

	protected function setUp(): void {
		wp_cache_flush();
		Log::clear();

		if ( static::TRANSACTION ) {
			$this->transaction = Transaction::begin();
		}

		// WooCommerce hands over cookies here, because this process has no response to put them in.
		add_filter(
			'woocommerce_set_cookie_enabled',
			static function ( bool $enabled, string $name, string $value ): bool {
				$_COOKIE[ $name ] = $value;
				return false;
			},
			10,
			3
		);

		wp_set_current_user( 0 );
		wc_load_cart();
	}

	protected function tearDown(): void {
		$violations = Log::violations();
		$committed  = null === $this->transaction ? null : $this->transaction->roll_back();

		$this->transaction = null;
		self::$hooks->restore();

		foreach ( self::$request_data as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}

		Visit::end();
		WC()->shipping()->reset_shipping();
		Clock::fix( null );
		wp_set_current_user( 0 );
		wp_cache_flush();

		if ( null !== $committed ) {
			self::restore_snapshot();
		}

		$this->assertNull( $committed, (string) $committed );
		$this->assertSame( array(), $violations );
	}

	/** Somebody who writes for the site and has nothing to do with the shop. The store has no such user of its own. */
	protected function add_editor(): string {
		$this->assertIsInt(
			wp_insert_user(
				array(
					'user_login' => 'editor',
					'user_pass'  => 'editor',
					'user_email' => 'editor@shop.test',
					'role'       => 'editor',
				)
			)
		);

		return 'editor';
	}

	/** Continue as this user: "customer", "manager", "admin", or null for a guest. The cart starts over. */
	protected function act_as( ?string $login ): void {
		$this->next_request( $login );
	}

	/**
	 * End the request and start the next one of the same shopper: the session is stored and read again.
	 *
	 * @param string|null|false $login False keeps the current user.
	 */
	protected function next_request( string|null|false $login = false ): void {
		if ( WC()->session instanceof WC_Session_Handler ) {
			WC()->customer->save();
			WC()->session->save_data();
		}

		Visit::end();
		wp_cache_flush();

		// WooCommerce refuses to repeat a stock reservation within the same second. A shopper is never that fast.
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->wc_reserved_stock} SET expires = expires - INTERVAL 1 SECOND" );

		if ( false !== $login ) {
			wp_set_current_user( null === $login ? 0 : (int) username_exists( $login ) );

			if ( null === $login ) {
				$_COOKIE = array();
			}
		}

		wc_load_cart();
		WC()->cart->get_cart_from_session();
	}

	/**
	 * What the order screen of WooCommerce sends.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	protected function ajax( string $action, array $fields ): array {
		$_POST    = $fields + array( 'security' => wp_create_nonce( 'order-item' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification

		if ( false === has_action( "wp_ajax_woocommerce_$action" ) || ! has_action( "wp_ajax_woocommerce_$action", array( WC_AJAX::class, $action ) ) ) {
			add_action( "wp_ajax_woocommerce_$action", array( WC_AJAX::class, $action ) );
		}

		add_filter( 'wp_doing_ajax', '__return_true' );
		$answer = $this->capture( static fn() => do_action( "wp_ajax_woocommerce_$action" ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->next_request();

		return json_decode( $answer['output'], true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Run code that ends the request, such as a form handler that redirects or sends JSON.
	 *
	 * @return array{output: string, redirect: ?string}
	 */
	protected function capture( Closure $code ): array {
		$redirect = null;
		$stop     = static function (): void {
			Fiber::suspend();
		};
		$end      = static fn(): Closure => $stop;
		$watch    = static function ( string $location ) use ( &$redirect ): string {
			$redirect = $location;
			Fiber::suspend();
			return $location;
		};
		$handlers = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler' );

		array_walk( $handlers, static fn( string $hook ): bool => add_filter( $hook, $end, PHP_INT_MAX ) );
		add_filter( 'wp_redirect', $watch, PHP_INT_MAX );
		$level = ob_get_level();
		ob_start();

		try {
			// The fiber stops where the process would exit, so nothing after that point runs or catches it.
			$request = new Fiber( $code );
			$request->start();
		} finally {
			$output = '';

			while ( ob_get_level() > $level ) {
				$output = ob_get_clean() . $output;
			}

			array_walk( $handlers, static fn( string $hook ): bool => remove_filter( $hook, $end, PHP_INT_MAX ) );
			remove_filter( 'wp_redirect', $watch, PHP_INT_MAX );
		}

		return array(
			'output'   => $output,
			'redirect' => $redirect,
		);
	}

	/**
	 * Call a REST route in this process. A Store API call carries its nonce unless you pass a Nonce header.
	 *
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 */
	protected function rest( string $method, string $route, array $body = array(), array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, strtok( $route, '?' ) );
		wp_parse_str( (string) wp_parse_url( $route, PHP_URL_QUERY ), $query );
		$request->set_query_params( $query );

		if ( str_starts_with( $route, '/wc/store/' ) ) {
			$headers += array( 'Nonce' => wp_create_nonce( 'wc_store_api' ) );
		}

		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Submit the classic checkout form with the current cart.
	 *
	 * @param array<string, string> $fields Added to, or replacing, a complete address.
	 * @return array<string, mixed> The answer to the browser: "result", and "redirect" or "messages".
	 */
	protected function submit_classic_checkout( string $payment_method, array $fields = array() ): array {
		$_POST    = array_merge( // phpcs:ignore WordPress.Security.NonceVerification
			array(
				'billing_first_name'                 => 'Alex',
				'billing_last_name'                  => 'Example',
				'billing_country'                    => 'US',
				'billing_address_1'                  => '100 Example Street',
				'billing_city'                       => 'Springfield',
				'billing_state'                      => 'IL',
				'billing_postcode'                   => '62701',
				'billing_phone'                      => '2175550100',
				'billing_email'                      => 'alex@shop.test',
				'payment_method'                     => $payment_method,
				'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
			),
			$fields
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification

		add_filter( 'wp_doing_ajax', '__return_true' );
		$response = $this->capture( static fn() => WC()->checkout()->process_checkout() );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		return json_decode( $response['output'], true, 512, JSON_THROW_ON_ERROR );
	}

	/** Pay for the cart with the Checkout block, which is one request to the Store API. */
	protected function submit_block_checkout( string $payment_method = 'cod' ): WP_REST_Response {
		$address = array(
			'first_name' => 'Alex',
			'last_name'  => 'Example',
			'address_1'  => '100 Example Street',
			'city'       => 'Springfield',
			'state'      => 'IL',
			'postcode'   => '62701',
			'country'    => 'US',
			'phone'      => '2175550100',
		);

		return $this->rest(
			'POST',
			'/wc/store/v1/checkout',
			array(
				'billing_address'  => $address + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => $address,
				'payment_method'   => $payment_method,
			)
		);
	}

	/**
	 * Every order that a customer placed, oldest first.
	 *
	 * @return list<WC_Order>
	 */
	protected function placed_orders(): array {
		return placed_orders();
	}

	/**
	 * Change products like the `catalogPatch` of a vector.
	 *
	 * @param array<int, array<string, mixed>> $patches Product ID => changed keys.
	 */
	protected function patch_catalog( array $patches ): void {
		StoreCatalog::patch( $patches );
	}

	/** Switch a double on; tests/doubles/store.php lists them. */
	protected function use_double( string $name, string $value = '1' ): void {
		set_options( array( "cwchoice_test_$name" => $value ) );
	}

	/** Run the actions that are due in Action Scheduler and return how many ran. */
	protected function run_actions(): int {
		return run_actions();
	}

	protected function fix_clock( string $moment ): void {
		Clock::fix( new DateTimeImmutable( $moment ) );
	}

	private static function restore_snapshot(): void {
		require dirname( __DIR__ ) . '/env/reset.php';
		wp_cache_flush();

		// Orders get their numbers again, and WooCommerce takes a number that this process has locked before for one of another request.
		( new \ReflectionProperty( \Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'order_locks' ) )->setValue( null, array() );
	}
}

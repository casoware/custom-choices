<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Cart;
use WC_Order_Item;
use WC_Product;

/**
 * An extension that makes WooCommerce calculate another amount than the plan of a group has closes the checkout for it.
 * The shopper is told what to do, and staff read once which line it is and what it should cost. Whatever WooCommerce or
 * an extension does by its own rules, such as a coupon or a fee, closes nothing.
 *
 * The cable of C01 costs 121.20, its sleeve 6.00 for two.
 */
#[Group( 'Q03' )]
final class ReconciliationTest extends StoreTestCase {
	use PlacesOrders;

	private const MESSAGE = 'The price of this product cannot be confirmed at the moment, so it cannot be ordered.';

	/** @var array<class-string, list<string>> By handler: WooCommerce hands each entry to all of them. */
	private array $logged = array();

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
		add_filter(
			'woocommerce_logger_log_message',
			function ( mixed $message, string $level, array $context, object $handler ): mixed {
				if ( 'casoware-custom-choices' === ( $context['source'] ?? '' ) ) {
					$this->logged[ $handler::class ][] = "$level: $message";
				}

				return $message;
			},
			10,
			4
		);
	}

	/**
	 * @return list<string>
	 */
	private function log(): array {
		return array_values( $this->logged )[0] ?? array();
	}

	#[DataProvider( 'changes' )]
	public function test_a_line_with_another_amount_closes_the_checkout( string $channel, string $includes_tax, string $change, string $expected, string $found ): void {
		update_option( 'woocommerce_prices_include_tax', $includes_tax );
		$other = LiveCart::add( Selections::cable( 1, array( 'sleeve' => false ), false ) )->id;
		$group = LiveCart::add( Selections::cable() )->id;
		WC()->cart->add_to_cart( 850 );
		$this->next_request();
		$this->change_sleeve( $change );
		$this->next_request();
		WC()->cart->calculate_totals();

		$states = array_map( static fn( mixed $one ): GroupState => $one->state(), LiveCart::groups()->groups() );
		$this->assertSame(
			array(
				$other => GroupState::Ok,
				$group => GroupState::Blocked,
			),
			$states
		);

		$message = $this->submit( $channel, 'cod' );
		$this->assertSame( array(), $this->placed_orders() );

		// The Store API refuses a cart with errors, and the errors are in the cart.
		if ( 'Store API' === $channel ) {
			$errors = $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['errors'];
			$this->assertCount( 1, $errors );
			$message = $errors[0]['message'];
		}

		$this->assertStringContainsString( 'Cab', $message );
		$this->assertStringContainsString( self::MESSAGE, $message );
		$this->assertStringNotContainsString( 'accept', $message );

		// However often the shopper looks.
		$this->next_request();
		$this->submit( $channel, 'cod' );
		$this->assertSame( array( "error: The cart calculates another amount for the group $group than its plan. It cannot be ordered like this. Another extension changes the rows. Without coupons, line \"sleeve\" (product 601): expected $expected, found $found." ), $this->log() );
		$this->assertStringNotContainsString( 'BENCH', $this->log()[0] );
	}

	/**
	 * @return array<string, array{string, string, string, string, string}>
	 */
	public static function changes(): array {
		$rows = array(
			'the amount before coupons'    => array( 'no', 'subtotal', '6', '6.01' ),
			'the amount, tax in the price' => array( 'yes', 'subtotal', '5.454545', '5.464545' ),
			'the price of its product'     => array( 'no', 'price', '6', '8' ),
			'the product of the row'       => array( 'no', 'product', '6', '10' ),
			'the price without tax'        => array( 'yes', 'tax', '5.454545', '6' ),
		);
		$sets = array();

		foreach ( $rows as $name => $row ) {
			foreach ( self::CHANNELS as $channel ) {
				$sets[ "$name, $channel" ] = array( $channel, ...$row );
			}
		}

		return $sets;
	}

	/** What is right again can be bought, without a word about it. */
	public function test_the_checkout_opens_when_the_amounts_are_right_again(): void {
		$group = LiveCart::add( Selections::cable() )->id;
		$undo  = $this->change_sleeve( 'subtotal' );
		$this->next_request();
		WC()->cart->calculate_totals();
		$this->assertSame( GroupState::Blocked, LiveCart::groups()->groups()[ $group ]->state() );

		$undo();
		$this->next_request();
		WC()->cart->calculate_totals();
		$this->assertSame( GroupState::Ok, LiveCart::groups()->groups()[ $group ]->state() );
		$this->assertSame( '145.32', $this->place( 'classic checkout' )->get_total() );
	}

	/** Nothing is added, and one entry says why. */
	public function test_a_product_that_cannot_be_right_is_not_added(): void {
		$this->change_sleeve( 'price' );
		$outcome = LiveCart::groups()->add( wp_generate_uuid4(), Selections::cable(), LiveCart::fingerprint( Selections::cable() ) );

		$this->assertSame( 'commit_failed', $outcome->rejection?->code() );
		$this->assertSame( array(), WC()->cart->get_cart() );
		$this->assertCount( 1, $this->log() );
		$this->assertStringContainsString( 'line "sleeve" (product 601): expected 6, found 8', $this->log()[0] );
	}

	/**
	 * Another extension may still charge for options of the same product. The plan is written after it in every place,
	 * so the shopper pays the plan, and pays it once.
	 *
	 * @param callable( callable( WC_Product ): WC_Product ): mixed $charge
	 */
	#[DataProvider( 'surcharges' )]
	public function test_the_plan_is_written_last( string $channel, callable $charge ): void {
		$raised = 0;
		LiveCart::add( Selections::cable() );
		$charge(
			static function ( WC_Product $product ) use ( &$raised ): WC_Product {
				++$raised;
				// A product of its own, so that nothing but the order of the two counts.
				$raised_product = clone $product;
				$raised_product->set_price( (string) ( (float) $product->get_price( 'edit' ) + 5 ) );

				return $raised_product;
			}
		);
		$this->next_request();
		WC()->cart->calculate_totals();
		$this->assertSame( array( GroupState::Ok ), array_values( array_map( static fn( mixed $one ): GroupState => $one->state(), LiveCart::groups()->groups() ) ) );

		$order = $this->place( $channel );
		$this->assertGreaterThan( 0, $raised );
		$this->assertSame( 12120, LiveCart::minor( $order->get_subtotal() ) );
		$this->assertSame( 14532, LiveCart::minor( $order->get_total() ) );
		$this->assertSame( array(), $this->log() );
	}

	/**
	 * @return array<string, array{string, callable( callable( WC_Product ): WC_Product ): mixed}>
	 */
	public static function surcharges(): array {
		$late = PHP_INT_MAX - 1;
		$ways = array(
			'when the cart is loaded'     => static fn( callable $raise ) => add_filter( 'woocommerce_get_cart_item_from_session', static fn( array $row ): array => array( 'data' => $raise( $row['data'] ) ) + $row, $late ),
			'before totals are made'      => static fn( callable $raise ) => add_action(
				'woocommerce_before_calculate_totals',
				static function ( WC_Cart $cart ) use ( $raise ): void {
					foreach ( $cart->cart_contents as $key => $row ) {
						$cart->cart_contents[ $key ]['data'] = $raise( $row['data'] );
					}
				},
				$late
			),
			'whenever the price is asked' => static fn( callable $raise ) => add_filter( 'woocommerce_product_get_price', static fn( mixed $price, WC_Product $product ): mixed => array() === $product->get_changes() ? $price : (float) $raise( $product )->get_price( 'edit' ), $late, 2 ),
		);
		$sets = array();

		foreach ( $ways as $name => $way ) {
			foreach ( self::CHANNELS as $channel ) {
				$sets[ "$name, $channel" ] = array( $channel, $way );
			}
		}

		return $sets;
	}

	/** A price filter is not counted twice, and what is taken off or added to the cart is a matter of the shop. */
	#[DataProvider( 'channels' )]
	public function test_the_rules_of_a_shop_close_nothing( string $channel ): void {
		LiveCart::add( Selections::cable() );
		WC()->cart->add_to_cart( 850 );

		// A discount by row, as some extensions give it, also on ordinary rows; one on the cart; and a price in another place.
		add_filter( 'woocommerce_get_discounted_price', static fn( float $price ): float => $price / 2 );
		add_action( 'woocommerce_cart_calculate_fees', static fn( WC_Cart $cart ) => $cart->add_fee( 'Friday', -5 ) );
		add_action(
			'woocommerce_before_calculate_totals',
			static function ( WC_Cart $cart ): void {
				foreach ( $cart->get_cart() as $row ) {
					if ( ! isset( $row['cwchoice'] ) ) {
						$row['data']->set_price( 4 );
					}
				}
			}
		);
		$this->next_request();
		WC()->cart->calculate_totals();

		$order = $this->place( $channel );

		// ( 121.20 + 4.00 ) / 2 is 62.60.
		$this->assertSame( array( '125.2', '62.6' ), array( wc_format_decimal( $order->get_subtotal(), 2, true ), wc_format_decimal( array_sum( array_map( static fn( WC_Order_Item $item ): float => (float) $order->get_line_total( $item ), $order->get_items() ) ), 2, true ) ) );
		$this->assertSame( array(), $this->log() );
	}

	/**
	 * An extension that does something to the sleeve, 0.01 or 1.00 for each.
	 *
	 * @return callable(): bool Undoes it.
	 */
	private function change_sleeve( string $change ): callable {
		$is_sleeve = static fn( array $row ): bool => 601 === $row['product_id'];
		$each      = static function ( WC_Cart $cart, callable $work ) use ( $is_sleeve ): void {
			foreach ( array_filter( $cart->cart_contents, $is_sleeve ) as $key => $row ) {
				$cart->cart_contents[ $key ] = $work( $row );
			}
		};

		list( $hook, $callback, $priority ) = match ( $change ) {
			'subtotal' => array( 'woocommerce_after_calculate_totals', static fn( WC_Cart $cart ) => $each( $cart, static fn( array $row ): array => array( 'line_subtotal' => $row['line_subtotal'] + 0.01 ) + $row ), 0 ),
			// The last one to say what a product costs, for products that are in a cart.
			'price'    => array( 'woocommerce_product_get_price', static fn( mixed $price, WC_Product $product ): mixed => 601 === $product->get_id() && array() !== $product->get_changes() ? 4.0 : $price, PHP_INT_MAX ),
			'product'  => array(
				'woocommerce_before_calculate_totals',
				static fn( WC_Cart $cart ) => $each(
					$cart,
					static function ( array $row ): array {
						$product = wc_get_product( 601 );
						$product->set_price( '5' );
						return array( 'data' => $product ) + $row;
					}
				),
				PHP_INT_MAX,
			),
			default    => array( 'woocommerce_after_calculate_totals', static fn( WC_Cart $cart ) => $each( $cart, static fn( array $row ): array => array( 'line_subtotal' => 6.0 ) + $row ), 0 ),
		};
		add_filter( $hook, $callback, $priority, 2 );

		return static fn() => remove_filter( $hook, $callback, $priority );
	}
}

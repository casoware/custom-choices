<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\Group;
use WC_Order;

/** The refund panel of the order screen, and two of them for one order at the same moment. */
#[Group( 'Q04' )]
#[Group( 'Q05' )]
final class RefundTest extends HttpTestCase {
	private const CHOICE = array(
		'way'     => 'units',
		'units'   => '{"host":1,"length":1,"sleeve":1}',
		'restock' => '1',
	);

	/** @var array<string, string> Of the order screen, by user. */
	private array $nonces = array();

	private WC_Order $order;

	private string $group;

	/** @var list<int|null> Units of the cable, the adapter and the sleeve after the purchase. */
	private array $sold;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		DefinitionStore::publish( 'cable@7' );
	}

	protected function setUp(): void {
		$this->use_double( 'gateway', 'paid' );
		$this->patch_catalog(
			array(
				100 => array( 'stock' => 100 ),
				300 => array( 'stock' => 100 ),
				601 => array( 'stock' => 100 ),
			)
		);
		$this->order = $this->buy();
		$this->group = array_key_first( json_decode( $this->order->get_meta( '_cwchoice_refunds' ), true )['groups'] );
		$this->sold  = $this->units();
	}

	protected function tearDown(): void {
		$this->use_double( 'refund_race', null );
		parent::tearDown();
	}

	/** A double click, or a browser that repeats a request on its own. */
	public function test_the_same_confirmation_at_the_same_moment_is_one_refund(): void {
		$manager = $this->staff( 'manager' );
		$this->use_double( 'refund_race' );
		$confirm = $this->confirmation( $manager, 'manager' );
		$answers = Shopper::parallel( array( $this->request( $manager, $confirm ), $this->request( $manager, $confirm ) ) );

		$this->assertCount( 1, $this->refunds() );
		$this->assertSame( $answers[0]->json(), $answers[1]->json() );
		$this->assertStringContainsString( '$55.00', $answers[0]->json()['html'] );
		$this->assert_refunded_once();
	}

	/** Both saw the same preview. The second one learns that the order has changed, and what is left now. */
	public function test_two_members_of_staff_at_the_same_moment_make_one_refund(): void {
		$manager = $this->staff( 'manager' );
		$admin   = $this->staff( 'admin' );
		$this->use_double( 'refund_race' );
		$answers = Shopper::parallel(
			array(
				$this->request( $manager, $this->confirmation( $manager, 'manager' ) ),
				$this->request( $admin, $this->confirmation( $admin, 'admin' ) ),
			)
		);
		$bodies  = array_map( static fn( Response $answer ): array => $answer->json(), $answers );
		$refused = array_values( array_filter( $bodies, static fn( array $body ): bool => isset( $body['error'] ) ) );

		$this->assertCount( 1, $this->refunds() );
		$this->assertCount( 1, $refused );
		$this->assertStringContainsString( 'The order has changed since the preview', $refused[0]['error'] );
		// One cable, its adapter and the label are left, with tax.
		$this->assertStringContainsString( '$78.32', html_entity_decode( $refused[0]['html'] ) );
		$this->assert_refunded_once();
	}

	/** The provider has the money back, and the process dies. The same confirmation does not ask it again. */
	public function test_a_refund_that_was_interrupted_is_not_made_again(): void {
		$manager = $this->staff( 'manager' );
		$confirm = $this->confirmation( $manager, 'manager' );
		$this->use_double( 'kill_on', 'woocommerce_order_partially_refunded' );
		$this->assertSame( 0, Shopper::parallel( array( $this->request( $manager, $confirm ) ) )[0]->status );
		$this->use_double( 'kill_on', null );

		// The process could not release the order. Other staff wait until that ends by itself.
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}cwchoice_locks SET expires_at = '2000-01-01 00:00:00'" );
		$answer = Shopper::parallel( array( $this->request( $manager, $confirm ) ) )[0]->json();
		$this->assertStringContainsString( 'was interrupted', $answer['html'] );
		$this->assertStringContainsString( 'was interrupted', $this->ask( $manager, 'manager', array( 'do' => 'form' ) )->json()['html'] );
		$this->assertCount( 1, $this->refunds() );
		$this->assertCount( 1, $this->paid_back() );
	}

	/** Neither the button nor any amount for somebody who may not edit orders. */
	public function test_only_staff_can_ask(): void {
		$manager = $this->staff( 'manager' );
		$shopper = $this->shopper();
		$shopper->log_in( 'customer' );
		$fields = array( 'action' => 'cwchoice_refund', 'do' => 'form', 'order' => $this->order->get_id(), '_ajax_nonce' => $this->nonces['manager'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One request.

		foreach ( array( $this->shopper(), $shopper ) as $stranger ) {
			$answer = $stranger->post( '/wp-admin/admin-ajax.php', $fields );
			$this->assertNotSame( 200, $answer->status );
			$this->assertStringNotContainsString( '$', $answer->body );
		}

		$this->assertSame( 403, $manager->post( '/wp-admin/admin-ajax.php', array( '_ajax_nonce' => 'wrong' ) + $fields )->status );
		$this->assertSame( 403, $manager->post( '/wp-admin/admin-ajax.php', array( 'order' => $this->order->get_id() + 1 ) + $fields )->status );
		$this->assertSame( 200, $manager->post( '/wp-admin/admin-ajax.php', $fields )->status );
	}

	/** Fifty dollars for the cable, its length and its sleeve, and five of tax: once, whoever asked. */
	private function assert_refunded_once(): void {
		$this->assertSame( array( '55.00' ), $this->paid_back() );
		$this->assertSame( array( $this->sold[0] + 1, $this->sold[1], $this->sold[2] + 1 ), $this->units() );
		$this->assertSame( array( true ), array_values( array_unique( array_column( Log::read( 'race' ), 'met' ) ) ), 'Both were there at the same time' );
	}

	/** Staff with the order screen open. */
	private function staff( string $login ): Shopper {
		$staff = $this->shopper();
		$staff->log_in( $login );
		$page = $staff->get( (string) wp_parse_url( $this->order->get_edit_order_url(), PHP_URL_PATH ) . '?' . wp_parse_url( $this->order->get_edit_order_url(), PHP_URL_QUERY ) );
		$this->assertSame( 1, preg_match( '/class="button cwchoice-refund-open" data-order="(\d+)" data-nonce="(\w+)"/', $page->body, $found ) );
		$this->assertSame( (string) $this->order->get_id(), $found[1] );
		$this->nonces[ $login ] = $found[2];

		return $staff;
	}

	/**
	 * Look at the preview, and prepare its confirmation at the payment provider.
	 *
	 * @return array<string, string>
	 */
	private function confirmation( Shopper $staff, string $login ): array {
		$preview = $this->ask( $staff, $login, array( 'do' => 'preview' ) + self::CHOICE )->json();
		$this->assertSame( 1, preg_match( '/data-cwchoice-version="(\w+)"/', $preview['html'] ?? '', $found ), $preview['error'] ?? '' );

		return $this->fields(
			$login,
			array(
				'do'      => 'confirm',
				'version' => $found[1],
				'request' => bin2hex( random_bytes( 16 ) ),
				'gateway' => '1',
			) + self::CHOICE
		);
	}

	/**
	 * @param array<string, string> $fields
	 */
	private function ask( Shopper $staff, string $login, array $fields ): Response {
		return Shopper::parallel( array( $this->request( $staff, $this->fields( $login, $fields ) ) ) )[0];
	}

	/**
	 * @param array<string, string> $fields
	 * @return array<string, string>
	 */
	private function fields( string $login, array $fields ): array {
		return $fields + array(
			'action'      => 'cwchoice_refund',
			'order'       => (string) $this->order->get_id(),
			'group'       => $this->group,
			'_ajax_nonce' => $this->nonces[ $login ],
		);
	}

	/**
	 * @param array<string, string> $fields
	 * @return array{Shopper, \CurlHandle}
	 */
	private function request( Shopper $staff, array $fields ): array {
		return $staff->request( 'POST', '/wp-admin/admin-ajax.php', http_build_query( $fields ) );
	}

	private function buy(): WC_Order {
		$shopper   = $this->shopper();
		$selection = Selections::cable();
		$quote     = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $selection . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0];
		$shopper->store(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'               => 'add',
					'requestId'        => 'request-first',
					'selection'        => $selection,
					'quoteFingerprint' => $quote->json()['quoteFingerprint'],
				),
			)
		);
		$address = array(
			'first_name' => 'Alex',
			'last_name'  => 'Example',
			'address_1'  => '100 Example Street',
			'city'       => 'Springfield',
			'state'      => 'IL',
			'postcode'   => '62701',
			'country'    => 'US',
		);
		$placed  = $shopper->store(
			'POST',
			'checkout',
			array(
				'billing_address'  => $address + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => $address,
				'payment_method'   => 'cwchoice_test',
			)
		);
		$this->assertSame( 200, $placed->status, $placed->body );
		$orders = $this->placed_orders();

		return end( $orders );
	}

	/**
	 * @return list<int|null>
	 */
	private function units(): array {
		return array_map( $this->stock( ... ), array( 100, 300, 601 ) );
	}

	/**
	 * @return list<object>
	 */
	private function refunds(): array {
		wp_cache_flush();

		return array_values( wc_get_order( $this->order->get_id() )->get_refunds() );
	}

	/**
	 * @return list<string> What the provider returned.
	 */
	private function paid_back(): array {
		return array_column( array_filter( Log::read( 'gateway' ), static fn( array $entry ): bool => 'refund' === $entry['event'] ), 'amount' );
	}
}

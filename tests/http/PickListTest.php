<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Selections;

/** Who gets to see what customers wrote, and whether every order that was asked for is on the page. */
final class PickListTest extends HttpTestCase {
	private const PAGE = '/wp-admin/admin.php?page=casoware-custom-choices-pick-list';

	/** What only staff may read. */
	private const SECRET = 'Collect on Friday';

	private static int $order_id;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$nodes = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;

		$nodes[0]->privacy     = 'private';
		$nodes[0]->label       = self::SECRET;
		$nodes[2]->constraints = (object) array( 'maxGraphemes' => 40 );
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );

		// Somebody who packs, and may do nothing else in the shop.
		add_role(
			'packer',
			'Packer',
			array(
				'read'                 => true,
				'view_admin_dashboard' => true,
				'cwchoice_fulfill'     => true,
			)
		);
		wp_insert_user(
			array(
				'user_login' => 'packer',
				'user_pass'  => 'packer',
				'user_email' => 'packer@shop.test',
				'role'       => 'packer',
			)
		);
		self::$order_id = self::buy( new Shopper() );
	}

	public function test_only_who_packs_gets_the_lists(): void {
		$page = self::PAGE . '&orders=' . self::$order_id;
		$this->assertSame( 302, $this->shopper()->get( $page )->status );

		$customer = $this->shopper();
		$customer->log_in( 'customer' );
		$this->assertStringNotContainsString( 'CAB-BLK', $customer->get( $page )->body );

		foreach ( array( 'packer', 'manager' ) as $login ) {
			$staff = $this->shopper();
			$staff->log_in( $login );
			$answer = $staff->get( $page );

			$this->assertSame( 200, $answer->status, $login );
			$this->assertStringContainsString( 'no-store', $answer->headers['cache-control'] );
			$this->assertStringContainsString( 'CAB-BLK', $answer->body );
			$this->assertStringContainsString( self::SECRET, $answer->body );
			// What a customer typed is text, whatever it looks like.
			$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $answer->body );
			$this->assertStringNotContainsString( '<script>alert(1)', $answer->body );
			$this->assertStringNotContainsString( '121.20', $answer->body, 'No price' );
			$this->assertStringNotContainsString( 'Example Street', $answer->body, 'Nothing about the customer' );
		}

		$packer = $this->shopper();
		$packer->log_in( 'packer' );
		$this->assertSame( 403, $packer->get( '/wp-admin/admin.php?page=casoware-custom-choices' )->status );

		// The permission counts, not the role.
		wp_cache_flush();
		get_role( 'shop_manager' )->remove_cap( 'cwchoice_fulfill' );
		$manager = $this->shopper();
		$manager->log_in( 'manager' );
		$this->assertSame( 403, $manager->get( $page )->status );
		$order = wc_get_order( self::$order_id );
		$this->assertStringNotContainsString( 'casoware-custom-choices-pick-list', $manager->get( (string) wp_parse_url( $order->get_edit_order_url(), PHP_URL_PATH ) . '?' . wp_parse_url( $order->get_edit_order_url(), PHP_URL_QUERY ) )->body );
		get_role( 'shop_manager' )->add_cap( 'cwchoice_fulfill' );
	}

	public function test_no_order_is_left_out_of_many(): void {
		$ids = array( self::$order_id );

		foreach ( range( 1, 104 ) as $units ) {
			$order = wc_create_order( array( 'status' => 'processing' ) );
			$order->add_product( wc_get_product( 850 ), $units );
			$order->save();
			$ids[] = $order->get_id();
		}

		$packer = $this->shopper();
		$packer->log_in( 'packer' );

		foreach ( array( '', '&orders=' . implode( ',', array_reverse( $ids ) ) ) as $query ) {
			$first  = $packer->get( self::PAGE . $query )->body;
			$second = $packer->get( self::PAGE . "$query&paged=2" )->body;
			$this->assertStringContainsString( 'Orders 1 to 100 of 105', $first );
			$this->assertStringContainsString( 'Orders 101 to 105 of 105', $second );
			$this->assertSame( array( array_slice( $ids, 0, 100 ), array_slice( $ids, 100 ) ), array( self::listed( $first ), self::listed( $second ) ) );
			$this->assertStringContainsString( 'Total of 100 orders', $first );
			$this->assertStringContainsString( 'Total of 5 orders', $second );
		}
	}

	/**
	 * @return list<int> Numbers of the orders in the headings.
	 */
	private static function listed( string $page ): array {
		preg_match_all( '/<h2>Order #(\d+)<\/h2>/', $page, $found );

		return array_map( intval( ... ), $found[1] );
	}

	/** Two cables, with something in their label that a browser would run. */
	private static function buy( Shopper $shopper ): int {
		$selection = Selections::cable( 2, array( 'label' => '<script>alert(1)</script>' ) );
		$quote     = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $selection . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0];
		$added     = $shopper->store(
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
		self::assertSame( 200, $added->status, $added->body );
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
				'payment_method'   => 'cod',
			)
		);
		self::assertSame( 200, $placed->status, $placed->body );

		return (int) $placed->json()['order_id'];
	}
}

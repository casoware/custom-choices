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

	public function test_the_file_needs_the_permission_and_a_link_from_the_page(): void {
		$packer = $this->shopper();
		$packer->log_in( 'packer' );
		$link   = self::file( $packer->get( self::PAGE . '&orders=' . self::$order_id )->body );
		$answer = $packer->get( $link );

		$this->assertSame( array( 200, 'text/csv; charset=utf-8', 'nosniff' ), array( $answer->status, strtolower( $answer->headers['content-type'] ), $answer->headers['x-content-type-options'] ) );
		$this->assertStringContainsString( 'no-store', $answer->headers['cache-control'] );
		$this->assertMatchesRegularExpression( '/^attachment; filename="pick-list-[\d-]+\.csv"$/', $answer->headers['content-disposition'] );
		$this->assertSame( array( array( '2', 'CAB-BLK' ), array( '2', 'SLEEVE-BLK' ), array( '1', 'ADAPTER' ) ), array_map( static fn( array $row ): array => array_slice( $row, 2, 2 ), self::rows( $answer ) ) );
		$this->assertStringNotContainsString( self::SECRET, $answer->body, 'Answers are on the build sheet only' );

		$customer = $this->shopper();
		$customer->log_in( 'customer' );
		$strangers = array(
			'without a nonce'     => array( $packer, (string) remove_query_arg( '_wpnonce', $link ) ),
			'with a wrong nonce'  => array( $packer, add_query_arg( '_wpnonce', 'wrong', $link ) ),
			'a customer'          => array( $customer, $link ),
			'somebody without it' => array( $this->shopper(), $link ),
		);

		foreach ( $strangers as $who => list( $browser, $address ) ) {
			$answer = $browser->get( $address );
			$this->assertStringNotContainsString( 'CAB-BLK', $answer->body, $who );
			$this->assertNotSame( 'text/csv; charset=utf-8', strtolower( $answer->headers['content-type'] ?? '' ), $who );
		}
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

			// The file has all pages.
			$rows = self::rows( $packer->get( self::file( $second ) ) );
			$this->assertSame( $ids, array_values( array_unique( array_map( intval( ... ), array_column( $rows, 0 ) ) ) ) );
			$this->assertSame( 2 + 2 + 1 + array_sum( range( 1, 104 ) ), array_sum( array_column( $rows, 2 ) ) );
		}
	}

	/**
	 * @return list<int> Numbers of the orders in the headings.
	 */
	private static function listed( string $page ): array {
		preg_match_all( '/<h2>Order #(\d+)<\/h2>/', $page, $found );

		return array_map( intval( ... ), $found[1] );
	}

	/** Address of the CSV file on the page. */
	private static function file( string $page ): string {
		self::assertSame( 1, preg_match( '/href="([^"]*admin-post\.php\?[^"]*)"/', $page, $found ) );
		$parts = wp_parse_url( html_entity_decode( $found[1] ) );

		return "$parts[path]?$parts[query]";
	}

	/**
	 * Of the file, without its head.
	 *
	 * @return list<list<string>>
	 */
	private static function rows( Response $answer ): array {
		self::assertSame( 200, $answer->status );

		// No cell of these orders has a line break.
		return array_map( static fn( string $row ): array => str_getcsv( $row, ',', '"', '' ), array_slice( explode( "\r\n", trim( $answer->body ) ), 1 ) );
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

<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the Store API says about groups, and which operations it refuses. */
final class StoreApiTest extends StoreTestCase {
	private const KEY = 'casoware-custom-choices';

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
	}

	public function test_the_cart_describes_its_groups(): void {
		WC()->cart->add_to_cart( 300, 3 );
		$group = LiveCart::add( Selections::cable() );
		$cart  = $this->cart();

		$this->assertSame( array( 300, 101, 600, 601, 602, 300 ), array_column( $cart['items'], 'id' ), 'Rows in the order of the cart' );
		$this->assertCount( 1, $cart['extensions'][ self::KEY ]['groups'] );
		$described = $cart['extensions'][ self::KEY ]['groups'][0];
		$this->assertSame(
			array(
				'id'         => $group->id,
				'version'    => 1,
				'requestId'  => $group->request,
				'hostKey'    => $cart['items'][1]['key'],
				'keys'       => array_column( array_slice( $cart['items'], 1 ), 'key' ),
				'state'      => 'ok',
				'issues'     => array(),
				'subtotal'   => 12120,
				'operations' => array( 'replace', 'quantity', 'remove' ),
				'offer'      => null,
			),
			array_diff_key( $described, array( 'title' => true ) )
		);

		$this->assertSame( array( null, null, ...array_fill( 0, 4, $described['hostKey'] ) ), array_map( static fn( array $item ): mixed => $item['parent_item_key'] ?? null, $cart['items'] ) );
		$this->assertSame( array( true, true, false, false, false, false ), array_map( static fn( array $item ): bool => $item['quantity_limits']['editable'], $cart['items'] ) );
	}

	public function test_a_row_says_what_it_is_in_its_group(): void {
		WC()->cart->add_to_cart( 300, 3 );
		$group = LiveCart::add( Selections::cable() );
		$items = array_map( static fn( array $item ): array => (array) ( $item['extensions'][ self::KEY ] ?? array() ), $this->cart()['items'] );

		$this->assertSame( array(), $items[0], 'Nothing about an ordinary row' );
		$this->assertSame( array( 'host', 'length', 'sleeve', 'setup', 'offer' ), array_column( $items, 'path' ) );
		$this->assertSame( array_fill( 0, 5, $group->id ), array_column( $items, 'groupId' ) );
		$this->assertSame( 'host', $items[1]['role'] );
		$this->assertSame( 'BENCH', array_column( $items[1]['answers'], 'value', 'path' )['label'] );
		$this->assertSame( array(), $items[5]['answers'] );
	}

	/** What a shopper has to agree to is in the cart, and can be agreed to. */
	public function test_a_dearer_group_can_be_accepted(): void {
		LiveCart::add( Selections::cable() );
		$this->patch_catalog( array( 300 => array( 'active' => 2000 ) ) );
		$this->next_request();
		$group = $this->cart()['extensions'][ self::KEY ]['groups'][0];

		$this->assertContains( 'accept', $group['operations'] );
		$this->assertSame( 12300, $group['offer']['subtotal'] );

		$response = $this->operate(
			array(
				'op'               => 'accept',
				'requestId'        => 'request-accept',
				'groupId'          => $group['id'],
				'groupVersion'     => $group['version'],
				'quoteFingerprint' => $group['offer']['quoteFingerprint'],
			)
		);
		$this->assertSame( 200, $response['status'] );
		$this->assertSame( array( 'ok', 12300, null ), array_values( array_intersect_key( $this->cart()['extensions'][ self::KEY ]['groups'][0], array_flip( array( 'state', 'subtotal', 'offer' ) ) ) ) );
	}

	/**
	 * @param array<string, mixed> $changes Null removes a field.
	 */
	#[DataProvider( 'wrong_input' )]
	public function test_input_that_is_not_an_operation_is_refused( array $changes, string $code, string $path ): void {
		$data = array_filter(
			array_replace(
				array(
					'op'               => 'add',
					'requestId'        => 'request-strict',
					'selection'        => Selections::cable(),
					'quoteFingerprint' => LiveCart::fingerprint( Selections::cable() ),
				),
				$changes
			),
			static fn( mixed $value ): bool => null !== $value
		);

		$response = $this->operate( $data );
		$this->assertSame( array( 400, "cwchoice_$code", $code, $path ), array( $response['status'], $response['code'], $response['data']['issues'][0]['error'], $response['data']['issues'][0]['path'] ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	/**
	 * @return array<string, array{array<string, mixed>, string, string}>
	 */
	public static function wrong_input(): array {
		$priced = array( 'unitPrice' => 20 ) + json_decode( Selections::cable(), true );

		return array(
			'a price in the selection' => array( array( 'selection' => (string) wp_json_encode( $priced ) ), 'unexpected_property', 'unitPrice' ),
			'a price next to it'       => array( array( 'price' => 1 ), 'unexpected_property', 'price' ),
			'an unknown operation'     => array( array( 'op' => 'reprice' ), 'malformed_input', 'op' ),
			'no operation'             => array( array( 'op' => null ), 'malformed_input', 'op' ),
			'no price agreed'          => array( array( 'quoteFingerprint' => null ), 'malformed_input', 'quoteFingerprint' ),
			'decoded selection'        => array( array( 'selection' => json_decode( Selections::cable(), true ) ), 'malformed_input', 'selection' ),
			'a field of another one'   => array( array( 'groupVersion' => 1 ), 'unexpected_property', 'groupVersion' ),
		);
	}

	public function test_a_wrong_nonce_changes_nothing(): void {
		$response = $this->rest(
			'POST',
			'/wc/store/v1/cart/extensions',
			array(
				'namespace' => self::KEY,
				'data'      => array( 'op' => 'add' ),
			),
			array( 'Nonce' => 'wrong' )
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_nonce', $response->get_data()['code'] );
	}

	/** An operation belongs to the cart of its session. */
	public function test_a_group_of_somebody_else_is_out_of_reach(): void {
		$this->act_as( 'customer' );
		$group = LiveCart::add( Selections::cable() );
		$this->act_as( 'manager' );

		$this->assertSame( 'cwchoice_group_gone', $this->remove( $group )['code'] );
		$this->act_as( 'customer' );
		$this->assertCount( 1, LiveCart::groups()->groups() );
	}

	public function test_changes_are_limited_per_minute(): void {
		$this->fix_clock( '2026-01-01 12:00:10' );
		$this->act_as( 'customer' );

		for ( $count = 1; $count <= 30; $count++ ) {
			$this->assertSame( 'cwchoice_malformed_input', $this->operate( array( 'op' => 'none' ) )['code'] );
		}

		$response = $this->operate( array( 'op' => 'none' ) );
		$this->assertSame( array( 429, 'cwchoice_rate_limited' ), array( $response['status'], $response['code'] ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function remove( Group $group ): array {
		return $this->operate(
			array(
				'op'           => 'remove',
				'requestId'    => 'request-remove',
				'groupId'      => $group->id,
				'groupVersion' => $group->version,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function cart(): array {
		return json_decode( (string) wp_json_encode( $this->rest( 'GET', '/wc/store/v1/cart' )->get_data() ), true );
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function operate( array $data ): array {
		$response = $this->rest(
			'POST',
			'/wc/store/v1/cart/extensions',
			array(
				'namespace' => self::KEY,
				'data'      => $data,
			)
		);

		return json_decode( (string) wp_json_encode( $response->get_data() ), true ) + array( 'status' => $response->get_status() );
	}
}
